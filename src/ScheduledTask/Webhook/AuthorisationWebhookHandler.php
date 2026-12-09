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

use Adyen\AdyenException;
use Adyen\Shopware\Entity\Notification\NotificationEntity;
use Adyen\Shopware\Exception\CaptureException;
use Adyen\Shopware\Models\Capture\CaptureConfiguration;
use Adyen\Shopware\Service\CaptureService;
use Adyen\Shopware\Service\AdyenPaymentService;
use Adyen\Shopware\Service\ConfigurationService;
use Adyen\Shopware\Service\PluginPaymentMethodsService;
use Adyen\Shopware\Util\Currency;
use Adyen\Shopware\Util\LogDataFilter;
use Psr\Log\LoggerInterface;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionEntity;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionStateHandler;
use Shopware\Core\Framework\Context;

class AuthorisationWebhookHandler implements WebhookHandlerInterface
{
    use AuthorizableWebhookHandlerTrait;

    /** @var LoggerInterface */
    private LoggerInterface $logger;

    /** @var CaptureService */
    private CaptureService $captureService;

    /** @var AdyenPaymentService */
    private AdyenPaymentService $adyenPaymentService;

    /** @var OrderTransactionStateHandler */
    private OrderTransactionStateHandler $orderTransactionStateHandler;

    /** @var PluginPaymentMethodsService */
    private PluginPaymentMethodsService $pluginPaymentMethodsService;

    /** @var ConfigurationService */
    private ConfigurationService $configurationService;

    /**
     * @param CaptureService $captureService
     * @param AdyenPaymentService $adyenPaymentService
     * @param OrderTransactionStateHandler $orderTransactionStateHandler
     * @param PluginPaymentMethodsService $pluginPaymentMethodsService
     * @param ConfigurationService $configurationService
     * @param LoggerInterface $logger
     */
    public function __construct(
        CaptureService $captureService,
        AdyenPaymentService $adyenPaymentService,
        OrderTransactionStateHandler $orderTransactionStateHandler,
        PluginPaymentMethodsService $pluginPaymentMethodsService,
        ConfigurationService $configurationService,
        LoggerInterface $logger
    ) {
        $this->captureService = $captureService;
        $this->adyenPaymentService = $adyenPaymentService;
        $this->orderTransactionStateHandler = $orderTransactionStateHandler;
        $this->pluginPaymentMethodsService = $pluginPaymentMethodsService;
        $this->configurationService = $configurationService;
        $this->logger = $logger;
    }

    /**
     * @param OrderTransactionEntity $orderTransactionEntity
     * @param NotificationEntity $notificationEntity
     * @param string $state
     * @param string $currentTransactionState
     * @param Context $context
     *
     * @return void
     *
     * @throws CaptureException|AdyenException
     */
    public function handleWebhook(
        OrderTransactionEntity $orderTransactionEntity,
        NotificationEntity $notificationEntity,
        string $state,
        string $currentTransactionState,
        Context $context
    ): void {
        if ($state !== $currentTransactionState) {
            if ($notificationEntity->isSuccess()) {
                $this->handleSuccessfulNotification($orderTransactionEntity, $notificationEntity, $context);
            } else {
                $this->handleFailedNotification($orderTransactionEntity, $context);
            }
        }
    }

    /**
     * @param OrderTransactionEntity $orderTransaction
     * @param NotificationEntity $notification
     * @param Context $context
     *
     * @return void
     *
     * @throws CaptureException
     */
    private function handleSuccessfulNotification(
        OrderTransactionEntity $orderTransaction,
        NotificationEntity $notification,
        Context $context
    ): void {
        $giftcardHandler = $this->pluginPaymentMethodsService->getGiftcardHandlerIdentifierFromTxVariant(
            $notification->getPaymentMethod()
        );

        // A gift card of a partial payment is always captured automatically and stored as auto capture, as before.
        // Every other notification uses the capture configuration of the payment (spec §2, §5).
        $captureConfiguration = is_null($giftcardHandler)
            ? $this->captureService->getCaptureConfiguration(
                $orderTransaction,
                $orderTransaction->getOrder()->getSalesChannelId()
            )
            : CaptureConfiguration::automatic();
        $isDeferredCapture = $captureConfiguration->isDeferredCapture();
        $currencyUtil = new Currency();
        $totalPrice = $orderTransaction->getAmount()->getTotalPrice();
        $isoCode = $orderTransaction->getOrder()->getCurrency()->getIsoCode();
        $transactionAmount = $currencyUtil->sanitize($totalPrice, $isoCode);

        $adyenPayment = $this->adyenPaymentService->getAdyenPayment($notification->getPspreference());
        if (is_null($adyenPayment)) {
            $this->adyenPaymentService->insertAdyenPayment($notification, $orderTransaction, $isDeferredCapture);
        }

        if (self::isPartialPayment($notification)) {
            return;
        }

        if ($transactionAmount === intval($notification->getAmountValue())) {
            if ($isDeferredCapture) {
                if (!$this->authorizeForCapture(
                    $orderTransaction,
                    $this->orderTransactionStateHandler,
                    $this->logger,
                    $context
                )) {
                    return;
                }

                if ($captureConfiguration->isCaptureOnShipment()) {
                    $this->logger->info(
                        'Attempting capture on shipment.',
                        LogDataFilter::fromNotification($notification)
                    );
                    $this->captureService->doCapture(
                        $notification->getMerchantReference(),
                        $notification->getAmountValue(),
                        $context,
                        orderId: $orderTransaction->getOrder()->getId()
                    );
                }
            } else {
                $this->orderTransactionStateHandler->paid($orderTransaction->getId(), $context);
            }
        }
    }

    /**
     * A payment is only part of an Adyen order if the merchant order reference differs from the
     * merchant reference of the payment.
     *
     * @param NotificationEntity $notification
     *
     * @return bool
     */
    public static function isPartialPayment(NotificationEntity $notification): bool
    {
        $additionalData = json_decode($notification->getAdditionalData() ?? '');
        $merchantOrderReference = $additionalData->merchantOrderReference ?? null;

        if (is_null($merchantOrderReference)) {
            return false;
        }

        return $merchantOrderReference !== $notification->getMerchantReference();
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
