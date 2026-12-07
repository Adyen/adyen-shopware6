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
 * Copyright (c) 2021 Adyen B.V.
 * This file is open source and available under the MIT license.
 * See the LICENSE file for more info.
 *
 * Author: Adyen <shopware@adyen.com>
 */

namespace Adyen\Shopware\Test\Unit;

use Adyen\Client;
use Adyen\Environment;
use Adyen\HttpClient\ClientInterface;
use Adyen\Model\Checkout\PaymentDetailsRequest;
use Adyen\Shopware\Entity\PaymentResponse\PaymentResponseEntity;
use Adyen\Shopware\Exception\PaymentFailedException;
use Adyen\Shopware\Handlers\PaymentResponseHandler;
use Adyen\Shopware\Handlers\PaymentResponseHandlerResult;
use Adyen\Shopware\Service\ClientService;
use Adyen\Shopware\Service\PaymentDetailsService;
use Adyen\Shopware\Service\PaymentResponseService;
use Adyen\Shopware\Test\Common\AdyenTestCase;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Log\LoggerInterface;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionEntity;
use Shopware\Core\Checkout\Order\OrderEntity;

class PaymentDetailsServiceTest extends AdyenTestCase
{
    private const ORDER_NUMBER = '10001';
    private const PSP_REFERENCE = 'PSP-OF-THIS-ORDER';

    private MockObject $httpClient;
    private MockObject $paymentResponseHandler;
    private MockObject $paymentResponseService;
    private PaymentDetailsService $paymentDetailsService;

    protected function setUp(): void
    {
        parent::setUp();

        $this->httpClient = $this->createMock(ClientInterface::class);

        $client = new Client();
        $client->setEnvironment(Environment::TEST);
        $client->setHttpClient($this->httpClient);

        $clientService = $this->getSimpleMock(ClientService::class);
        $clientService->method('getClient')->willReturn($client);

        $this->paymentResponseHandler = $this->getSimpleMock(PaymentResponseHandler::class);
        $this->paymentResponseService = $this->getSimpleMock(PaymentResponseService::class);

        $this->paymentDetailsService = new PaymentDetailsService(
            $this->createMock(LoggerInterface::class),
            $clientService,
            $this->paymentResponseHandler,
            $this->paymentResponseService
        );
    }

    public function testResponseOfAnotherOrderIsRejectedAndNotApplied(): void
    {
        $this->givenStoredPspReference(self::PSP_REFERENCE);
        $this->givenPaymentDetailsResponse('ANOTHER-ORDER', self::PSP_REFERENCE);

        $this->paymentResponseHandler->expects($this->never())->method('handlePaymentResponse');
        $this->expectException(PaymentFailedException::class);

        $this->getPaymentDetails();
    }

    public function testResponseWithAnotherPspReferenceIsRejectedAndNotApplied(): void
    {
        $this->givenStoredPspReference(self::PSP_REFERENCE);
        $this->givenPaymentDetailsResponse(self::ORDER_NUMBER, 'PSP-OF-ANOTHER-PAYMENT');

        $this->paymentResponseHandler->expects($this->never())->method('handlePaymentResponse');
        $this->expectException(PaymentFailedException::class);

        $this->getPaymentDetails();
    }

    public function testResponseOfThisOrderIsApplied(): void
    {
        $this->givenStoredPspReference(self::PSP_REFERENCE);
        $this->givenPaymentDetailsResponse(self::ORDER_NUMBER, self::PSP_REFERENCE);
        $expectedResult = new PaymentResponseHandlerResult();

        $this->paymentResponseHandler->expects($this->once())
            ->method('handlePaymentResponse')
            ->willReturn($expectedResult);

        $this->assertSame($expectedResult, $this->getPaymentDetails());
    }

    public function testResponseIsAppliedWhenNoPspReferenceWasStoredBefore(): void
    {
        $this->givenStoredPspReference(null);
        $this->givenPaymentDetailsResponse(self::ORDER_NUMBER, 'PSP-FROM-DETAILS');

        $this->paymentResponseHandler->expects($this->once())
            ->method('handlePaymentResponse')
            ->willReturn(new PaymentResponseHandlerResult());

        $this->getPaymentDetails();
    }

    private function givenStoredPspReference(?string $pspReference): void
    {
        $storedResponse = new PaymentResponseEntity();
        $storedResponse->setPspreference($pspReference);

        $this->paymentResponseService->method('getWithOrderTransaction')->willReturn($storedResponse);
    }

    private function givenPaymentDetailsResponse(string $merchantReference, string $pspReference): void
    {
        $this->httpClient->method('requestHttp')->willReturn([
            'resultCode' => 'Authorised',
            'merchantReference' => $merchantReference,
            'pspReference' => $pspReference,
        ]);
    }

    private function getPaymentDetails(): PaymentResponseHandlerResult
    {
        $order = new OrderEntity();
        $order->setId('order-1');
        $order->setOrderNumber(self::ORDER_NUMBER);
        $order->setSalesChannelId('sales-channel-1');

        $orderTransaction = new OrderTransactionEntity();
        $orderTransaction->setId('order-transaction-1');
        $orderTransaction->setOrder($order);

        return $this->paymentDetailsService->getPaymentDetails(
            new PaymentDetailsRequest(['details' => ['redirectResult' => 'redirect-result']]),
            $orderTransaction
        );
    }
}
