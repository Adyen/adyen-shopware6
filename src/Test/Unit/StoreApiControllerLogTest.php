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
 * Adyen Payment Module
 *
 * Copyright (c) 2021 Adyen B.V.
 * This file is open source and available under the MIT license.
 * See the LICENSE file for more info.
 *
 * Author: Adyen <shopware@adyen.com>
 */

namespace Adyen\Shopware\Test\Unit;

use Adyen\Shopware\Controller\StoreApi\Donate\DonateController;
use Adyen\Shopware\Controller\StoreApi\Payment\PaymentController;
use Adyen\Shopware\Entity\PaymentResponse\PaymentResponseEntity;
use Adyen\Shopware\Exception\PaymentFailedException;
use Adyen\Shopware\Exception\ResolveCountryException;
use Adyen\Shopware\Handlers\PaymentResponseHandler;
use Adyen\Shopware\Service\ConfigurationService;
use Adyen\Shopware\Service\DonationService;
use Adyen\Shopware\Service\ExpressCheckoutService;
use Adyen\Shopware\Service\OrderAccessService;
use Adyen\Shopware\Service\PaymentDetailsService;
use Adyen\Shopware\Service\PaymentMethodsService;
use Adyen\Shopware\Service\PaymentResponseService;
use Adyen\Shopware\Service\PaymentStatusService;
use Adyen\Shopware\Service\Repository\OrderTransactionRepository;
use Adyen\Shopware\Test\Common\AdyenTestCase;
use Adyen\Shopware\Test\Common\PersonalDataTestTrait;
use Adyen\Shopware\Test\Common\RecordingLogger;
use Adyen\Shopware\Util\CheckoutStateDataValidator;
use Adyen\Shopware\Util\Currency;
use PHPUnit\Framework\MockObject\MockObject;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionEntity;
use Shopware\Core\Checkout\Order\OrderEntity;
use Shopware\Core\Checkout\Order\SalesChannel\AbstractSetPaymentOrderRoute;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\System\Currency\CurrencyEntity;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Shopware\Core\System\StateMachine\StateMachineRegistry;
use Symfony\Component\HttpFoundation\Request;

class StoreApiControllerLogTest extends AdyenTestCase
{
    use PersonalDataTestTrait;

    private RecordingLogger $logger;
    private PaymentDetailsService&MockObject $paymentDetailsService;
    private ExpressCheckoutService&MockObject $expressCheckoutService;

    protected function setUp(): void
    {
        parent::setUp();
        $this->logger = new RecordingLogger();
        $this->paymentDetailsService = $this->getSimpleMock(PaymentDetailsService::class);
        $this->expressCheckoutService = $this->getSimpleMock(ExpressCheckoutService::class);
    }

    public function testPaymentDetailsWithoutDetailsAreLoggedWithoutPersonalData(): void
    {
        $stateData = self::stateDataWithPersonalData();
        unset($stateData['details']);

        $this->createPaymentController()->postPaymentDetails(
            $this->createPaymentDetailsRequest($stateData),
            $this->getSimpleMock(SalesChannelContext::class)
        );

        $this->assertNoPersonalDataLogged($this->logger);
        $this->assertStringContainsString('"orderId":"order-1"', $this->logger->dump());
    }

    public function testFailedPaymentDetailsAreLoggedWithoutPersonalData(): void
    {
        $this->paymentDetailsService->method('getPaymentDetails')
            ->willThrowException(new PaymentFailedException('Payment failed'));

        $this->createPaymentController()->postPaymentDetails(
            $this->createPaymentDetailsRequest(self::stateDataWithPersonalData()),
            $this->getSimpleMock(SalesChannelContext::class)
        );

        $this->assertNoPersonalDataLogged($this->logger);
        $this->assertStringContainsString('"orderId":"order-1"', $this->logger->dump());
    }

    public function testFailedExpressCheckoutUpdateIsLoggedWithoutPersonalData(): void
    {
        $this->expressCheckoutService->method('updateShopOrder')
            ->willThrowException(new ResolveCountryException('Country with ISO code "XX" not found.'));

        $request = $this->createPaymentDetailsRequest(self::stateDataWithPersonalData());
        $request->request->set('newAddress', ['street' => 'Hauptstrasse 17', 'countryCode' => 'XX']);

        $this->createPaymentController()->postPaymentDetails(
            $request,
            $this->getSimpleMock(SalesChannelContext::class)
        );

        $this->assertNoPersonalDataLogged($this->logger);
        $this->assertStringContainsString('"orderId":"order-1"', $this->logger->dump());
    }

    public function testInvalidDonationAmountIsLoggedWithoutPersonalData(): void
    {
        $currency = new CurrencyEntity();
        $currency->setIsoCode('EUR');
        $order = new OrderEntity();
        $order->setId('order-1');
        $order->setCurrency($currency);
        $transaction = new OrderTransactionEntity();
        $transaction->setId('transaction-1');
        $transaction->setOrder($order);

        $orderTransactionRepository = $this->getSimpleMock(OrderTransactionRepository::class);
        $orderTransactionRepository->method('getFirstAdyenOrderTransactionByStates')->willReturn($transaction);
        $configurationService = $this->getSimpleMock(ConfigurationService::class);
        $configurationService->method('getAdyenGivingDonationAmounts')->willReturn('1,5');
        $currencyUtil = $this->getSimpleMock(Currency::class);
        $currencyUtil->method('sanitize')->willReturnOnConsecutiveCalls(100, 500);

        $controller = new DonateController(
            $this->getSimpleMock(DonationService::class),
            $orderTransactionRepository,
            $this->getSimpleMock(EntityRepository::class),
            $configurationService,
            $currencyUtil,
            $this->createOrderAccessService(),
            $this->logger
        );

        $controller->donate(
            new Request([], [
                'orderId' => 'order-1',
                'returnUrl' => 'https://shop.example.com',
                'stateData' => json_encode([
                    'amount' => ['currency' => 'EUR', 'value' => 999],
                    'shopperEmail' => 'shopper@example.com',
                ]),
            ]),
            $this->getSimpleMock(SalesChannelContext::class)
        );

        $this->assertNoPersonalDataLogged($this->logger);
        $this->assertStringContainsString('"orderId":"order-1"', $this->logger->dump());
    }

    /**
     * State data of a payment, with the fields that CheckoutStateDataValidator lets through.
     *
     * @return array
     */
    private static function stateDataWithPersonalData(): array
    {
        return [
            'paymentMethod' => ['type' => 'paypal', 'subtype' => 'express'],
            'billingAddress' => ['street' => 'Hauptstrasse 17', 'city' => 'Berlin'],
            'deliveryAddress' => ['street' => 'Hauptstrasse 17', 'city' => 'Berlin'],
            'shopperName' => ['firstName' => 'Janet', 'lastName' => 'Doerfler'],
            'shopperEmail' => 'shopper@example.com',
            'telephoneNumber' => '+4915112345678',
            'dateOfBirth' => '1990-01-01',
            'socialSecurityNumber' => '19900101-1234',
            'details' => ['orderID' => 'PAYPAL-ORDER-1', 'payerID' => 'PAYER-1'],
        ];
    }

    private function createPaymentDetailsRequest(array $stateData): Request
    {
        return new Request([], ['orderId' => 'order-1', 'stateData' => json_encode($stateData)]);
    }

    private function createPaymentController(): PaymentController
    {
        $orderTransaction = new OrderTransactionEntity();
        $orderTransaction->setId('transaction-1');
        $paymentResponse = new PaymentResponseEntity();
        $paymentResponse->setOrderTransaction($orderTransaction);

        $paymentResponseService = $this->getSimpleMock(PaymentResponseService::class);
        $paymentResponseService->method('getWithOrder')->willReturn($paymentResponse);

        return new PaymentController(
            $this->getSimpleMock(PaymentMethodsService::class),
            $this->paymentDetailsService,
            new CheckoutStateDataValidator(),
            $this->getSimpleMock(PaymentStatusService::class),
            $this->getSimpleMock(PaymentResponseHandler::class),
            $paymentResponseService,
            $this->getSimpleMock(StateMachineRegistry::class),
            $this->getSimpleMock(EntityRepository::class),
            $this->getSimpleMock(ConfigurationService::class),
            $this->expressCheckoutService,
            $this->createOrderAccessService(),
            $this->getSimpleMock(AbstractSetPaymentOrderRoute::class),
            $this->logger
        );
    }

    private function createOrderAccessService(): OrderAccessService
    {
        $orderAccessService = $this->getSimpleMock(OrderAccessService::class);
        $orderAccessService->method('findOrder')->willReturn(new OrderEntity());

        return $orderAccessService;
    }
}
