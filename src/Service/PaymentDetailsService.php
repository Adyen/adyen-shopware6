<?php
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
 * Copyright (c) 2020 Adyen B.V.
 * This file is open source and available under the MIT license.
 * See the LICENSE file for more info.
 *
 */

namespace Adyen\Shopware\Service;

use Adyen\AdyenException;
use Adyen\Model\Checkout\PaymentDetailsRequest;
use Adyen\Model\Checkout\PaymentDetailsResponse;
use Adyen\Service\Checkout\PaymentsApi;
use Adyen\Shopware\Exception\PaymentDetailsCallFailedException;
use Adyen\Shopware\Exception\PaymentFailedException;
use Adyen\Shopware\Handlers\PaymentResponseHandler;
use Adyen\Shopware\Handlers\PaymentResponseHandlerResult;
use Psr\Log\LoggerInterface;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionEntity;

class PaymentDetailsService
{
    /**
     * @var ClientService
     */
    private ClientService $clientService;

    /**
     * @var LoggerInterface
     */
    private LoggerInterface $logger;

    /**
     * @var PaymentResponseHandler
     */
    private PaymentResponseHandler $paymentResponseHandler;

    /**
     * @var PaymentResponseService
     */
    private PaymentResponseService $paymentResponseService;

    /**
     * PaymentDetailsService constructor.
     *
     * @param LoggerInterface $logger
     * @param ClientService $clientService
     * @param PaymentResponseHandler $paymentResponseHandler
     * @param PaymentResponseService $paymentResponseService
     */
    public function __construct(
        LoggerInterface $logger,
        ClientService $clientService,
        PaymentResponseHandler $paymentResponseHandler,
        PaymentResponseService $paymentResponseService
    ) {
        $this->logger = $logger;
        $this->clientService = $clientService;
        $this->paymentResponseHandler = $paymentResponseHandler;
        $this->paymentResponseService = $paymentResponseService;
    }

    /**
     * @param PaymentDetailsRequest $requestData
     * @param OrderTransactionEntity $orderTransaction
     *
     * @return PaymentResponseHandlerResult
     *
     * @throws PaymentFailedException
     * @throws PaymentDetailsCallFailedException
     */
    public function getPaymentDetails(
        PaymentDetailsRequest $requestData,
        OrderTransactionEntity $orderTransaction
    ): PaymentResponseHandlerResult {

        try {
            $paymentsApi = new PaymentsApi(
                $this->clientService->getClient($orderTransaction->getOrder()->getSalesChannelId())
            );

            $paymentDetailsResponse = $paymentsApi->paymentsDetails($requestData);
            $this->assertResponseBelongsToTransaction($paymentDetailsResponse, $orderTransaction);

            return $this->paymentResponseHandler->handlePaymentResponse($paymentDetailsResponse, $orderTransaction);
        } catch (AdyenException $exception) {
            $this->logger->error($exception->getMessage());
            throw new PaymentDetailsCallFailedException($exception->getMessage());
        }
    }

    /**
     * The details payload comes from the shopper, so it can carry the result of another payment.
     * A response of another order or payment must not change the state of this transaction.
     *
     * @param PaymentDetailsResponse $response
     * @param OrderTransactionEntity $orderTransaction
     *
     * @return void
     *
     * @throws PaymentFailedException
     */
    private function assertResponseBelongsToTransaction(
        PaymentDetailsResponse $response,
        OrderTransactionEntity $orderTransaction
    ): void {
        $orderNumber = $orderTransaction->getOrder()->getOrderNumber();
        $merchantReference = $response->getMerchantReference();
        $pspReference = $response->getPspReference();
        $storedPspReference = $this->paymentResponseService
            ->getWithOrderTransaction($orderTransaction)
            ?->getPspreference();

        $isAnotherOrder = !empty($merchantReference) && $merchantReference !== $orderNumber;
        $isAnotherPayment = !empty($storedPspReference) && !empty($pspReference)
            && $pspReference !== $storedPspReference;

        if (!$isAnotherOrder && !$isAnotherPayment) {
            return;
        }

        $message = 'The /payments/details response does not belong to the order transaction.';
        $this->logger->error($message, [
            'orderTransactionId' => $orderTransaction->getId(),
            'orderNumber' => $orderNumber,
            'merchantReference' => $merchantReference,
            'storedPspReference' => $storedPspReference,
            'pspReference' => $pspReference,
        ]);

        throw new PaymentFailedException($message);
    }
}
