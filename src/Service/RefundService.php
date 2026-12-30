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
 * Adyen plugin for Shopware 6
 *
 * Copyright (c) 2021 Adyen B.V.
 * This file is open source and available under the MIT license.
 * See the LICENSE file for more info.
 *
 */

namespace Adyen\Shopware\Service;

use Adyen\AdyenException;
use Adyen\Client;
use Adyen\Shopware\Entity\AdyenPayment\AdyenPaymentEntity;
use Adyen\Model\Checkout\Amount;
use Adyen\Model\Checkout\PaymentRefundRequest;
use Adyen\Model\Checkout\PaymentRefundResponse;
use Adyen\Service\Checkout\ModificationsApi;
use Adyen\Shopware\Entity\Notification\NotificationEntity;
use Adyen\Shopware\Entity\Refund\RefundEntity;
use Adyen\Shopware\Handlers\PaymentResponseHandler;
use Adyen\Shopware\Service\Repository\AdyenRefundRepository;
use Adyen\Shopware\Service\Repository\OrderTransactionRepository;
use Adyen\Shopware\Util\Currency;
use Adyen\Shopware\Util\Idempotency;
use Adyen\Shopware\Util\LogDataFilter;
use Psr\Log\LoggerInterface;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionEntity;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionStateHandler;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionStates;
use Shopware\Core\Checkout\Order\OrderEntity;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Sorting\FieldSorting;
use Shopware\Core\System\StateMachine\Exception\IllegalTransitionException;

class RefundService
{
    const REFUND_STRATEGY_FIRST_PAYMENT_FIRST = 'fifo';
    const REFUND_STRATEGY_LAST_PAYMENT_FIRST = 'filo';
    const REFUND_STRATEGY_RATIO = 'ratio';
    const DEFAULT_REFUND_STRATEGY = self::REFUND_STRATEGY_FIRST_PAYMENT_FIRST;

    const VALID_REFUND_STRATEGIES = [
        self::REFUND_STRATEGY_RATIO,
        self::REFUND_STRATEGY_FIRST_PAYMENT_FIRST,
        self::REFUND_STRATEGY_LAST_PAYMENT_FIRST
    ];

    const REFUNDABLE_STATES = [
        OrderTransactionStates::STATE_PARTIALLY_REFUNDED,
        OrderTransactionStates::STATE_PAID,
        OrderTransactionStates::STATE_PARTIALLY_PAID,
    ];

    /**
     * States of an order transaction a refund is stored for. Refunded is included, because the transaction state
     * can be changed outside the plugin (e.g. manually or by an ERP) before Adyen reports the refund.
     */
    const REFUND_TRANSACTION_STATES = [
        OrderTransactionStates::STATE_PARTIALLY_REFUNDED,
        OrderTransactionStates::STATE_PAID,
        OrderTransactionStates::STATE_PARTIALLY_PAID,
        OrderTransactionStates::STATE_REFUNDED,
    ];

    /**
     * @var LoggerInterface
     */
    private LoggerInterface $logger;

    /**
     * @var ConfigurationService
     */
    private ConfigurationService $configurationService;

    /**
     * @var ClientService
     */
    private ClientService $clientService;

    /**
     * @var AdyenRefundRepository
     */
    private AdyenRefundRepository $adyenRefundRepository;

    /**
     * @var Currency
     */
    private Currency $currency;

    /**
     * @var OrderTransactionRepository
     */
    private OrderTransactionRepository $transactionRepository;

    /**
     * @var OrderTransactionStateHandler
     */
    private OrderTransactionStateHandler $transactionStateHandler;

    /**
     * @var AdyenPaymentService
     */
    private AdyenPaymentService $adyenPaymentService;

    /**
     * @var Idempotency
     */
    private Idempotency $idempotencyHelper;

    /**
     * RefundService constructor.
     *
     * @param LoggerInterface $logger
     * @param ConfigurationService $configurationService
     * @param ClientService $clientService
     * @param AdyenRefundRepository $adyenRefundRepository
     * @param Currency $currency
     * @param OrderTransactionRepository $transactionRepository
     * @param OrderTransactionStateHandler $transactionStateHandler
     * @param AdyenPaymentService $adyenPaymentService
     * @param Idempotency $idempotency
     */
    public function __construct(
        LoggerInterface $logger,
        ConfigurationService $configurationService,
        ClientService $clientService,
        AdyenRefundRepository $adyenRefundRepository,
        Currency $currency,
        OrderTransactionRepository $transactionRepository,
        OrderTransactionStateHandler $transactionStateHandler,
        AdyenPaymentService $adyenPaymentService,
        Idempotency $idempotency
    ) {
        $this->logger = $logger;
        $this->configurationService = $configurationService;
        $this->clientService = $clientService;
        $this->adyenRefundRepository = $adyenRefundRepository;
        $this->currency = $currency;
        $this->transactionRepository = $transactionRepository;
        $this->transactionStateHandler = $transactionStateHandler;
        $this->adyenPaymentService = $adyenPaymentService;
        $this->idempotencyHelper = $idempotency;
    }

    /**
     * Process a refund on the Adyen platform
     *
     * @param OrderEntity $order
     * @param float $refundAmount
     *
     * @return void
     * @throws AdyenException
     */
    public function refund(OrderEntity $order, float $refundAmount): void
    {
        $merchantAccount = $this->configurationService->getMerchantAccount($order->getSalesChannelId());
        if (!$merchantAccount) {
            $message = 'No Merchant Account set. ' .
                'Go to the Adyen plugin configuration panel and finish the required setup.';
            $this->logger->error($message);
            throw new AdyenException($message);
        }

        $refundStrategy = $this->configurationService->getRefundStrategyForGiftcards($order->getSalesChannelId());

        // Validate the refund strategy or use default value
        if (is_null($refundStrategy)) {
            $refundStrategy = self::DEFAULT_REFUND_STRATEGY;
        } elseif (!in_array($refundStrategy, self::VALID_REFUND_STRATEGIES)) {
            $message = 'Refund strategy does not have a valid value!';
            $this->logger->error($message);
            throw new AdyenException($message);
        }

        $sortAdyenPayments = ($refundStrategy === self::REFUND_STRATEGY_FIRST_PAYMENT_FIRST) ?
            FieldSorting::ASCENDING :
            FieldSorting::DESCENDING;

        $adyenPayments = $this->adyenPaymentService->getAdyenPayments($order->getId(), $sortAdyenPayments);

        // Validate Adyen payments
        if (empty($adyenPayments)) {
            $message = 'There is no authorised Adyen payments for this order!';
            $this->logger->error($message);
            throw new AdyenException($message);
        }

        $refundRequests = [];

        $currency = $order->getCurrency()->getIsoCode();
        $refundAmountInMinorUnit = $this->currency->sanitize($refundAmount, $currency);

        /** @var AdyenPaymentEntity $adyenPayment */
        foreach ($adyenPayments as $adyenPayment) {
            // Adyen payments are already sorted according to strategy above.
            if (in_array($refundStrategy, [
                self::REFUND_STRATEGY_FIRST_PAYMENT_FIRST,
                self::REFUND_STRATEGY_LAST_PAYMENT_FIRST
            ])) {
                $refundableAmount = $adyenPayment->getAmountValue() - $adyenPayment->getTotalRefunded();
                $requestRefundAmount = min([$refundableAmount, $refundAmountInMinorUnit]);

                if ($requestRefundAmount <= 0) {
                    continue;
                }

                $refundRequests[] = $this->getRefundRequest(
                    $requestRefundAmount,
                    $currency,
                    $merchantAccount,
                    $adyenPayment->getPspreference(),
                    $adyenPayment->getMerchantReference(),
                    [
                        'totalRefunded' => $adyenPayment->getTotalRefunded(),
                        'originalPspReference' => $adyenPayment->getPspreference()
                    ]
                );

                $refundAmountInMinorUnit = $refundAmountInMinorUnit - $requestRefundAmount;
                if ($refundAmountInMinorUnit === 0) {
                    break;
                }
            } elseif ($refundStrategy === self::REFUND_STRATEGY_RATIO) {
                $orderAmountInMinorUnits = $this->currency->sanitize(
                    $order->getAmountTotal(),
                    $currency
                );

                $ratio = $adyenPayment->getAmountValue() / $orderAmountInMinorUnits;
                $requestRefundAmount = $refundAmount * $ratio;
                $requestRefundAmountMinorUnits = $this->currency->sanitize($requestRefundAmount, $currency);

                $refundRequests[] = $this->getRefundRequest(
                    $requestRefundAmountMinorUnits,
                    $order->getCurrency()->getIsoCode(),
                    $merchantAccount,
                    $adyenPayment->getPspreference(),
                    $adyenPayment->getMerchantReference(),
                    [
                        'totalRefunded' => $adyenPayment->getTotalRefunded(),
                        'originalPspReference' => $adyenPayment->getPspreference()
                    ]
                );
            }
        }

        if (!empty($refundRequests)) {
            foreach ($refundRequests as $refundRequest) {
                try {
                    /** @var PaymentRefundRequest $request */
                    $request = $refundRequest['requestObject'];
                    $response = $this->sendRefundRequest($order, $refundRequest);

                    $orderTransaction = $this->getAdyenOrderTransactionForRefund(
                        $order,
                        RefundService::REFUND_TRANSACTION_STATES
                    );
                    $adyenRefund = $this->adyenRefundRepository->getRefundForOrderByPspReference(
                        $orderTransaction->getId(),
                        $response->getPspReference()
                    );

                    // Adyen answers a known idempotency key with its first response. If that refund has failed, request
                    // it again with a key derived from it, so that repeating the retry does not refund twice.
                    $isSplit = count($refundRequests) > 1;
                    $failedPspReference = null;
                    while (!$isSplit && $this->isRetryAllowed($order, $adyenRefund, $failedPspReference)) {
                        $failedPspReference = $adyenRefund->getPspReference();
                        $refundRequest['requestOptions']['idempotencyKey'] = $this->idempotencyHelper
                            ->createKeyFromRequest(
                                $refundRequest['requestOptions'],
                                ['failedPspReference' => $failedPspReference]
                            );

                        $response = $this->sendRefundRequest($order, $refundRequest);
                        $adyenRefund = $this->adyenRefundRepository->getRefundForOrderByPspReference(
                            $orderTransaction->getId(),
                            $response->getPspReference()
                        );
                    }

                    if (is_null($adyenRefund)) {
                        $this->insertAdyenRefund(
                            $order,
                            $response->getPspReference(),
                            RefundEntity::SOURCE_SHOPWARE,
                            RefundEntity::STATUS_PENDING_WEBHOOK,
                            $request->getAmount()->getValue(),
                            RefundService::REFUND_TRANSACTION_STATES
                        );
                    }
                } catch (AdyenException $e) {
                    $this->logger->error($e->getMessage());
                    throw $e;
                }
            }
        } else {
            $message = 'There is refundable payment for this order!';
            $this->logger->error($message);
            throw new AdyenException($message);
        }
    }

    /**
     * @param OrderEntity $order
     * @param array $refundRequest Refund request created by getRefundRequest()
     *
     * @return PaymentRefundResponse
     *
     * @throws AdyenException
     */
    private function sendRefundRequest(OrderEntity $order, array $refundRequest): PaymentRefundResponse
    {
        $salesChannelId = $order->getSalesChannelId();

        $this->clientService->logRequest(
            $refundRequest['requestObject']->toArray(),
            Client::API_CHECKOUT_VERSION,
            sprintf("/payments/%s/refunds", $refundRequest['pspReference']),
            $salesChannelId
        );

        $modification = new ModificationsApi($this->clientService->getClient($salesChannelId));
        $response = $modification->refundCapturedPayment(
            $refundRequest['pspReference'],
            $refundRequest['requestObject'],
            $refundRequest['requestOptions']
        );

        $this->clientService->logResponse($response->toArray(), $salesChannelId);

        // If response does not contain pspReference
        if (is_null($response->getPspReference())) {
            $message = sprintf('Invalid response for refund on order %s', $order->getOrderNumber());
            throw new AdyenException($message);
        }

        return $response;
    }

    /**
     * A failed refund stays as it is while the result of another refund of the same amount is not known yet
     *
     * @param OrderEntity $order
     * @param RefundEntity|null $refund Refund returned by Adyen
     * @param string|null $failedPspReference Failed refund that was requested again last
     *
     * @return bool
     */
    private function isRetryAllowed(OrderEntity $order, ?RefundEntity $refund, ?string $failedPspReference): bool
    {
        if ($refund?->getStatus() !== RefundEntity::STATUS_FAILED
            || $refund->getPspReference() === $failedPspReference
        ) {
            return false;
        }

        /** @var RefundEntity $orderRefund */
        foreach ($this->adyenRefundRepository->getRefundsByOrderId($order->getId()) as $orderRefund) {
            if ($orderRefund->getStatus() === RefundEntity::STATUS_PENDING_WEBHOOK
                && $orderRefund->getAmount() === $refund->getAmount()
            ) {
                return false;
            }
        }

        return true;
    }

    /**
     * Handle refund notification, by either creating a new adyen_refund entry OR
     * updating the status of an existing adyen_refund which was initiated on shopware
     *
     * @param OrderEntity $order
     * @param NotificationEntity $notification
     * @param string $newStatus
     *
     * @return bool True if the refund was not stored with the new status before
     *
     * @throws AdyenException
     */
    public function handleRefundNotification(
        OrderEntity $order,
        NotificationEntity $notification,
        string $newStatus
    ): bool {
        $orderTransaction = $this->getAdyenOrderTransactionForRefund($order, self::REFUND_TRANSACTION_STATES);

        $adyenRefund = $this->adyenRefundRepository
            ->getRefundForOrderByPspReference($orderTransaction->getId(), $notification->getPspreference());

        if (is_null($adyenRefund)) {
            $this->insertAdyenRefund(
                $order,
                $notification->getPspreference(),
                RefundEntity::SOURCE_ADYEN,
                $newStatus,
                intval($notification->getAmountValue()),
                self::REFUND_TRANSACTION_STATES
            );

            return true;
        }

        if ($adyenRefund->getStatus() === $newStatus) {
            return false;
        }

        $this->updateAdyenRefundStatus($adyenRefund, $newStatus);

        return true;
    }

    /**
     * Stores the refund of a successful refund notification and adds its amount to the total refunded amount.
     * The amount is added only once, also when the same notification is processed again.
     *
     * @param OrderEntity $order
     * @param NotificationEntity $notification
     *
     * @return bool False if the Adyen payment of the notification was not found
     *
     * @throws AdyenException
     */
    public function handleSuccessfulRefundNotification(OrderEntity $order, NotificationEntity $notification): bool
    {
        $isRefundStored = $this->handleRefundNotification($order, $notification, RefundEntity::STATUS_SUCCESS);

        // A refund that was already stored as successful is already included in the total refunded amount
        if (!$isRefundStored) {
            return true;
        }

        return $this->updateTotalRefundedAmount($notification);
    }

    /**
     * @param OrderEntity $order
     * @param string $pspReference
     * @param string $source
     * @param string $status
     * @param int $refundAmount
     * @param array $states States of the order transaction the refund is stored for
     *
     * @throws AdyenException
     */
    public function insertAdyenRefund(
        OrderEntity $order,
        string $pspReference,
        string $source,
        string $status,
        int $refundAmount,
        array $states = self::REFUNDABLE_STATES
    ): void {
        $orderTransaction = $this->getAdyenOrderTransactionForRefund($order, $states);

        $this->adyenRefundRepository->getRepository()->create([
            [
                'orderTransactionId' => $orderTransaction->getId(),
                'pspReference' => $pspReference,
                'source' => $source,
                'status' => $status,
                'amount' => $refundAmount
            ]
        ], Context::createDefaultContext());
    }

    /**
     * Adds the refunded amount of a successful refund notification to the total refunded amount of its Adyen payment
     *
     * @param NotificationEntity $notification
     *
     * @return bool False if the Adyen payment of the notification was not found
     */
    public function updateTotalRefundedAmount(NotificationEntity $notification): bool
    {
        try {
            $adyenPayment = $this->adyenPaymentService->getAdyenPayment($notification->getOriginalReference());

            if ($adyenPayment === null) {
                $this->logger->warning(
                    'Adyen payment entity not found for the given notification.',
                    LogDataFilter::fromNotification($notification)
                );

                return false;
            }

            $this->adyenPaymentService->updateTotalRefundedAmount(
                $adyenPayment,
                (int) $notification->getAmountValue()
            );
        } catch (\Exception $e) {
            $this->logger->error(
                'Adyen payment entity could not be updated for the given notification!',
                LogDataFilter::fromNotification($notification) + ['errorMessage' => $e->getMessage()]
            );
        }

        return true;
    }

    /**
     * Update the status of an already existing adyen_refund entry
     *
     * @param RefundEntity $refund
     * @param $status
     *
     * @throws AdyenException
     */
    public function updateAdyenRefundStatus(RefundEntity $refund, $status): void
    {
        if (!in_array($status, RefundEntity::getStatuses())) {
            $message = sprintf('Adyen refund to be updated to invalid status %s', $status);
            $this->logger->error($message);
            throw new AdyenException($message);
        }

        $this->adyenRefundRepository->getRepository()->update([
            [
                'id' => $refund->getId(),
                'status' => $status
            ]
        ], Context::createDefaultContext());
    }

    /**
     * Check if amount is refundable
     *
     * @param OrderEntity $order
     * @param int $amount
     *
     * @return bool
     */
    public function isAmountRefundable(OrderEntity $order, int $amount): bool
    {
        $refundedAmount = 0;
        $refunds = $this->adyenRefundRepository->getRefundsByOrderId($order->getId());
        /** @var RefundEntity $refund */
        foreach ($refunds->getElements() as $refund) {
            if ($refund->getStatus() !== RefundEntity::STATUS_FAILED) {
                $refundedAmount += $refund->getAmount();
            }
        }

        // Pass null to sanitize since 2 decimal places will always be used
        if ($refundedAmount + $amount > $this->currency->sanitize($order->getAmountTotal(), null)) {
            return false;
        }

        return true;
    }

    /**
     * @param OrderTransactionEntity $orderTransaction
     * @param string $transitionState
     * @param Context $context
     *
     * @return void
     */
    public function doRefund(OrderTransactionEntity $orderTransaction, string $transitionState, Context $context): void
    {
        try {
            if (OrderTransactionStates::STATE_PARTIALLY_REFUNDED === $transitionState) {
                $this->transactionStateHandler->refundPartially($orderTransaction->getId(), $context);
            } else {
                $this->transactionStateHandler->refund($orderTransaction->getId(), $context);
            }
        } catch (IllegalTransitionException $exception) {
            // set to paid, and then try again
            $this->logger->info(
                'Transaction ' . $orderTransaction->getId() . ' is '
                . $orderTransaction->getStateMachineState()->getTechnicalName() . ' and could not be set to '
                . $transitionState . ', setting to paid and then retrying.'
            );
            $this->transactionStateHandler->paid($orderTransaction->getId(), $context);
            $this->doRefund($orderTransaction, $transitionState, $context);
        }
    }

    /**
     * Get the first adyen refundable orderTransaction based on the states and check that it has a PSP reference
     *
     * @param OrderEntity $order
     * @param array $states
     *
     * @return OrderTransactionEntity
     *
     * @throws AdyenException
     */
    public function getAdyenOrderTransactionForRefund(OrderEntity $order, array $states): OrderTransactionEntity
    {
        $orderTransaction = $this->transactionRepository->getFirstAdyenOrderTransactionByStates(
            $order->getId(),
            $states
        );

        if (is_null($orderTransaction)) {
            $message = sprintf(
                'Order %s has no linked transactions with states: %s',
                $order->getOrderNumber(),
                implode(', ', $states)
            );
            $this->logger->error($message);
            throw new AdyenException($message);
        } elseif (is_null($orderTransaction->getCustomFields()) ||
            !array_key_exists(PaymentResponseHandler::ORIGINAL_PSP_REFERENCE, $orderTransaction->getCustomFields())
        ) {
            $message = sprintf('Order %s has no linked psp reference', $order->getOrderNumber());
            $this->logger->error($message);
            throw new AdyenException($message);
        }

        return $orderTransaction;
    }

    /**
     * @param mixed $requestRefundAmount
     * @param string $currencyCode
     * @param mixed $merchantAccount
     * @param string $pspReference
     * @param string $merchantReference
     * @param array|null $idempotencyExtraData
     *
     * @return array
     */
    public function getRefundRequest(
        mixed $requestRefundAmount,
        string $currencyCode,
        mixed $merchantAccount,
        string $pspReference,
        string $merchantReference,
        ?array $idempotencyExtraData = null
    ): array {
        $amountObject = new Amount();
        $amountObject->setValue($requestRefundAmount);
        $amountObject->setCurrency($currencyCode);

        $refundRequestObject = new PaymentRefundRequest();
        $refundRequestObject->setMerchantAccount($merchantAccount);
        $refundRequestObject->setAmount($amountObject);
        $refundRequestObject->setReference($merchantReference);

        $idempotencyKey = $this->idempotencyHelper->createKeyFromRequest(
            $refundRequestObject->toArray(),
            $idempotencyExtraData
        );
        $refundRequestObject->setApplicationInfo($this->clientService->getApplicationInfo());

        return [
            'pspReference' => $pspReference,
            'requestObject' => $refundRequestObject,
            'requestOptions' => [
                'idempotencyKey' => $idempotencyKey
            ]
        ];
    }
}
