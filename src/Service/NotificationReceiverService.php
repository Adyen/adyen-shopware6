<?php declare(strict_types=1);
/**
 *                       ######
 *                       ######
 * ############    ####( ######  #####. ######  ############   ############
 * #############  #####( ######  #####. ######  #############  #############
 *        ######  #####( ######  #####. ######  #####  ######  #####  ######
 * ###### ######  #####( ######  #####. ######  #####  #####   #####  ######
 * ###### ######  #####( ######  #####. ######  #####          #####  ######
 * #############  #############  #############  #############  #####  ######
 *  ############   ############  #############   ############  #####  ######
 *                                      ######
 *                               #############
 *                               ############
 *
 * Adyen Payment Module
 *
 * Copyright (c) 2020 Adyen B.V.
 * This file is open source and available under the MIT license.
 * See the LICENSE file for more info.
 *
 * Author: Adyen <shopware@adyen.com>
 */

namespace Adyen\Shopware\Service;

use Adyen\Webhook\Exception\AuthenticationException;
use Adyen\Webhook\Exception\MerchantAccountCodeException;
use Adyen\Webhook\Receiver\NotificationReceiver;
use Adyen\Shopware\Exception\ValidationException;
use Adyen\Shopware\Util\LogDataFilter;
use Psr\Log\LoggerInterface;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
use Shopware\Core\System\SalesChannel\SalesChannelEntity;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;

class NotificationReceiverService
{
    /**
     * @var ConfigurationService
     */
    private ConfigurationService $configurationService;

    /**
     * @var NotificationService
     */
    private NotificationService $notificationService;

    /**
     * @var NotificationReceiver
     */
    private NotificationReceiver $notificationReceiver;

    /**
     * @var EntityRepository
     */
    private EntityRepository $salesChannelRepository;

    /**
     * @var WebhookHmacSignatureValidator
     */
    private WebhookHmacSignatureValidator $hmacSignatureValidator;

    /**
     * @var WebhookSourceValidator
     */
    private WebhookSourceValidator $sourceValidator;

    /**
     * @var LoggerInterface
     */
    private LoggerInterface $logger;

    /**
     * NotificationReceiverService constructor.
     *
     * @param ConfigurationService $configurationService
     * @param NotificationService $notificationService
     * @param NotificationReceiver $notificationReceiver
     * @param EntityRepository $salesChannelRepository
     * @param WebhookHmacSignatureValidator $hmacSignatureValidator
     * @param WebhookSourceValidator $sourceValidator
     * @param LoggerInterface $logger
     */
    public function __construct(
        ConfigurationService $configurationService,
        NotificationService $notificationService,
        NotificationReceiver $notificationReceiver,
        EntityRepository $salesChannelRepository,
        WebhookHmacSignatureValidator $hmacSignatureValidator,
        WebhookSourceValidator $sourceValidator,
        LoggerInterface $logger
    ) {
        $this->configurationService = $configurationService;
        $this->notificationService = $notificationService;
        $this->notificationReceiver = $notificationReceiver;
        $this->salesChannelRepository = $salesChannelRepository;
        $this->hmacSignatureValidator = $hmacSignatureValidator;
        $this->sourceValidator = $sourceValidator;
        $this->logger = $logger;
    }

    /**
     * @param Request $requestObject
     * @param string $salesChannelId
     *
     * @return JsonResponse
     * @throws ValidationException
     */
    public function process(Request $requestObject, string $salesChannelId): JsonResponse
    {
        $request = $requestObject->request->all();
        $notificationUsername = $this->configurationService->getNotificationUsername($salesChannelId);
        $notificationPassword = $this->configurationService->getNotificationPassword($salesChannelId);

        if (!$notificationUsername || !$notificationPassword) {
            $message = 'Unable to process payment notifications. Notification credentials are not set in config.';
            $this->logger->critical($message);
            return new JsonResponse(['success' => false, 'message' => $message]);
        }

        // Checks if notification is empty
        if (empty($request) || !is_array($request['notificationItems'] ?? null)
            || empty($request['notificationItems'][0])) {
            $message = 'Notification is empty';
            $this->logger->critical($message);
            return new JsonResponse(['success' => false, 'message' => $message]);
        }

        // A webhook changes the payment state of orders, so it is processed only when it comes from Adyen.
        $clientIp = $requestObject->getClientIp();
        if ($this->configurationService->isWebhookSourceValidationEnabled($salesChannelId)
            && !$this->sourceValidator->isAdyenAddress($clientIp)) {
            return $this->rejectWebhook('The webhook does not come from an address of Adyen.', $clientIp);
        }

        // First item in the notification
        $firstNotificationItem = $request['notificationItems'][0]['NotificationRequestItem'] ?? null;
        if (!is_array($firstNotificationItem) || !$this->isAuthenticated(
            $firstNotificationItem,
            $salesChannelId,
            (string)$notificationUsername,
            (string)$notificationPassword
        )) {
            return $this->rejectWebhook('The basic authentication of the webhook failed.', $clientIp);
        }

        // Without an HMAC key a guessed password would be enough to forge a payment, so every webhook is rejected.
        $hmacKey = $this->configurationService->getHmacKey($salesChannelId);
        if (!$this->hmacSignatureValidator->isValidKey($hmacKey)) {
            return $this->rejectWebhook('The HMAC key for webhooks is not configured.', $clientIp);
        }

        // Every item is verified before any of them is saved.
        foreach ($request['notificationItems'] as $notificationItem) {
            $item = $notificationItem['NotificationRequestItem'] ?? null;
            if (!is_array($item) || !$this->hmacSignatureValidator->isValid($item, $hmacKey)) {
                return $this->rejectWebhook('The HMAC signature of the webhook is not valid.', $clientIp);
            }
        }

        $acceptedMessage = '[accepted]';
        $isLive = isset($request['live']) && $request['live'] === 'true';

        // Process each notification item
        foreach ($request['notificationItems'] as $notificationItem) {
            $notificationItem['NotificationRequestItem']['live'] = $isLive;
            if (!$this->processNotificationItem($notificationItem['NotificationRequestItem'], $salesChannelId)) {
                throw new ValidationException();
            }
        }

        // Run the query for checking unprocessed notifications, do this only for test notifications coming from
        // the Adyen Customer Area
        if ($this->notificationReceiver->isTestNotification($firstNotificationItem['pspReference'])) {
            $unprocessedNotifications = $this->notificationService->getNumberOfUnprocessedNotifications();
            if ($unprocessedNotifications > 0) {
                $acceptedMessage .= "\nYou have $unprocessedNotifications unprocessed notifications.";
            }
        }

        $this->logger->info('The result is accepted');

        return new JsonResponse($acceptedMessage);
    }

    /**
     * @param array $notificationItem
     * @param string $salesChannelId
     * @param string $username
     * @param string $password
     *
     * @return bool
     */
    private function isAuthenticated(
        array $notificationItem,
        string $salesChannelId,
        string $username,
        string $password
    ): bool {
        try {
            return $this->notificationReceiver->isAuthenticated(
                $notificationItem,
                $this->configurationService->getMerchantAccount($salesChannelId),
                $username,
                $password
            );
        } catch (AuthenticationException|MerchantAccountCodeException $exception) {
            // Thrown for a test webhook of the Customer Area instead of returning false.
            return false;
        }
    }

    /**
     * Adyen keeps a webhook that is not accepted in its retry queue, so it is delivered again once the
     * configuration is fixed.
     *
     * @param string $reason
     * @param string|null $clientIp
     *
     * @return JsonResponse
     */
    private function rejectWebhook(string $reason, ?string $clientIp): JsonResponse
    {
        $this->logger->warning($reason, ['clientIp' => $clientIp]);

        return new JsonResponse(['success' => false, 'message' => 'Unauthorized'], 401);
    }

    /**
     * Returns sales channel by id if it is active
     *
     * @param string $salesChannelId
     *
     * @return SalesChannelEntity|null
     */
    public function getActiveSalesChannelById(string $salesChannelId): ?SalesChannelEntity
    {
        $criteria = new Criteria();
        $criteria->addFilter(new EqualsFilter('id', $salesChannelId));
        $criteria->addFilter(new EqualsFilter('active', 1));
        return  $this->salesChannelRepository->search($criteria, Context::createDefaultContext())->first();
    }

    /**
     * Save notification into the database for cron job to execute notification
     *
     * @param $notificationItem
     * @param $salesChannelId
     *
     * @return bool
     */
    private function processNotificationItem($notificationItem, $salesChannelId): bool
    {
        $this->logger->info('Notification item received.', LogDataFilter::filterPayload($notificationItem));

        if (empty($notificationItem['merchantReference'])) {
            // missing merchantReference, so do nothing but return accepted to Adyen
            $this->logger->info('Merchant reference is missing, so the notification is skipped.');

            return true;
        }

        // check if notification already exists
        if (!$this->notificationService->isDuplicateNotification($notificationItem)) {
            try {
                $this->notificationService->insertNotification($notificationItem);
                return true;
            } catch (\Exception $exception) {
                $this->logger->error(
                    'Error occurred while saving notification to database',
                    [
                        'pspReference' => $notificationItem['pspReference'],
                        'merchantReference' => $notificationItem['merchantReference']
                    ]
                );
                return false;
            }
        } else {
            // duplicated so do nothing but return accepted to Adyen
            $this->logger->info('Duplicated notification received, skipped.');

            return true;
        }
    }
}
