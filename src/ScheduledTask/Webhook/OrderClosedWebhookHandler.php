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
 * Copyright (c) 2022 Adyen N.V.
 * This file is open source and available under the MIT license.
 * See the LICENSE file for more info.
 *
 * Author: Adyen <shopware@adyen.com>
 */

namespace Adyen\Shopware\ScheduledTask\Webhook;

use Adyen\Shopware\Entity\Notification\NotificationEntity;
use Adyen\Shopware\Exception\CaptureException;
use Adyen\Shopware\Service\AdyenPaymentService;
use Adyen\Shopware\Service\CaptureService;
use Adyen\Shopware\Service\ConfigurationService;
use Adyen\Shopware\Util\LogDataFilter;
use Psr\Log\LoggerInterface;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionEntity;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionStateHandler;
use Shopware\Core\Framework\Context;

class OrderClosedWebhookHandler implements WebhookHandlerInterface
{
    use AuthorizableWebhookHandlerTrait;

    /**
     * @var AdyenPaymentService
     */
    private AdyenPaymentService $adyenPaymentService;

    /**
     * @var CaptureService
     */
    private CaptureService $captureService;

    /**
     * @var OrderTransactionStateHandler
     */
    private OrderTransactionStateHandler $orderTransactionStateHandler;

    /** @var ConfigurationService $configurationService */
    private ConfigurationService $configurationService;

    /** @var LoggerInterface */
    private LoggerInterface $logger;

    /**
     * @param AdyenPaymentService $adyenPaymentService
     * @param CaptureService $captureService
     * @param OrderTransactionStateHandler $orderTransactionStateHandler
     * @param ConfigurationService $configurationService
     * @param LoggerInterface $logger
     */
    public function __construct(
        AdyenPaymentService $adyenPaymentService,
        CaptureService $captureService,
        OrderTransactionStateHandler $orderTransactionStateHandler,
        ConfigurationService $configurationService,
        LoggerInterface $logger
    ) {
        $this->adyenPaymentService = $adyenPaymentService;
        $this->captureService = $captureService;
        $this->orderTransactionStateHandler = $orderTransactionStateHandler;
        $this->configurationService = $configurationService;
        $this->logger = $logger;
    }

    /**
     * @param OrderTransactionEntity $orderTransactionEntity
     * @param NotificationEntity $notificationEntity
     * @param string $state
     * @param string $currentTransactionState
     * @param Context $context
     * @return void
     * @throws CaptureException
     */
    public function handleWebhook(
        OrderTransactionEntity $orderTransactionEntity,
        NotificationEntity $notificationEntity,
        string $state,
        string $currentTransactionState,
        Context $context
    ): void {
        if ($notificationEntity->isSuccess()) {
            $this->handleSuccessfulNotification($orderTransactionEntity, $notificationEntity, $context);
        } else {
            $this->handleFailedNotification($orderTransactionEntity, $context);
        }
    }

    /**
     * @throws CaptureException
     */
    private function handleSuccessfulNotification(
        OrderTransactionEntity $orderTransactionEntity,
        NotificationEntity $notificationEntity,
        Context $context
    ): void {
        $captureConfiguration = $this->captureService->getCaptureConfiguration(
            $orderTransactionEntity,
            $orderTransactionEntity->getOrder()->getSalesChannelId()
        );

        if ($captureConfiguration->isDeferredCapture()) {
            if (!$this->authorizeForCapture(
                $orderTransactionEntity,
                $this->orderTransactionStateHandler,
                $this->logger,
                $context
            )) {
                return;
            }

            if ($captureConfiguration->isCaptureOnShipment()) {
                if ($this->adyenPaymentService->isFullAmountAuthorized($orderTransactionEntity)) {
                    $merchantReference = $this->adyenPaymentService->getMerchantReferenceFromOrderReference(
                        $notificationEntity->getMerchantReference()
                    );

                    $requiredCaptureAmount = $this->captureService->getRequiredCaptureAmount(
                        $orderTransactionEntity->getOrderId()
                    );

                    $this->logger->info(
                        'Attempting capture on shipment.',
                        LogDataFilter::fromNotification($notificationEntity)
                    );

                    $this->captureService->doCapture(
                        $merchantReference,
                        $requiredCaptureAmount,
                        $context,
                        orderId: $orderTransactionEntity->getOrderId()
                    );
                } else {
                    $exception = new CaptureException(
                        'Full amount has not been authorised yet.'
                    );
                    $exception->reason = CaptureService::REASON_WAITING_AUTH_WEBHOOK;
                    throw $exception;
                }
            }
        } else {
            $this->orderTransactionStateHandler->paid($orderTransactionEntity->getId(), $context);
        }
    }

    /**
     * @param OrderTransactionEntity $orderTransactionEntity
     * @param Context $context
     *
     * @return void
     */
    private function handleFailedNotification(OrderTransactionEntity $orderTransactionEntity, Context $context): void
    {
        $this->orderTransactionStateHandler->fail($orderTransactionEntity->getId(), $context);
    }
}
