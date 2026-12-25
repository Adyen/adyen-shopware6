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

use Adyen\Shopware\Models\Capture\CaptureConfiguration;
use Adyen\Shopware\Models\Capture\CaptureMode;
use Adyen\Shopware\Models\PaymentRequest as IntegrationPaymentRequest;
use Adyen\Shopware\Service\CaptureConfigurationResolver;
use Adyen\Shopware\Service\ClientService;
use Adyen\Shopware\Service\ConfigurationService;
use Adyen\Shopware\Service\PaymentRequest\PaymentRequestService;
use Adyen\Shopware\Service\Repository\OrderTransactionRepository;
use Adyen\Shopware\Service\Repository\SalesChannelRepository;
use Adyen\Shopware\Test\Common\AdyenTestCase;
use Adyen\Shopware\Util\CheckoutStateDataValidator;
use Adyen\Shopware\Util\Currency;
use Adyen\Shopware\Util\RatePayDeviceFingerprintParamsProvider;
use Psr\Log\LoggerInterface;
use Shopware\Core\Checkout\Cart\Cart;
use Shopware\Core\Checkout\Cart\Price\Struct\CartPrice;
use Shopware\Core\Checkout\Cart\Tax\Struct\CalculatedTaxCollection;
use Shopware\Core\Checkout\Cart\Tax\Struct\TaxRuleCollection;
use Shopware\Core\Checkout\Order\OrderEntity;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\System\Currency\CurrencyEntity;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Shopware\Core\System\SalesChannel\SalesChannelEntity;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * The state data comes from the storefront, so only the keys that the Adyen web components send may reach the
 * /payments request. Fields that the merchant owns, such as fraudOffset, must never be set by the shopper.
 */
class PaymentRequestStateDataTest extends AdyenTestCase
{
    private const STATE_DATA = [
        'paymentMethod' => ['type' => 'scheme', 'encryptedCardNumber' => 'encrypted'],
        'riskData' => [
            'clientData' => 'client-data',
            'fraudOffset' => -1000,
            'profileReference' => 'other-risk-profile',
        ],
        'installments' => ['value' => 3],
        'bankAccount' => [
            'iban' => 'DE87123456781234567890',
            'ownerName' => 'A. Schneider',
            'countryCode' => 'DE',
            'bankName' => 'injected bank',
        ],
        'socialSecurityNumber' => '0123456789',
        'conversionId' => 'conversion-id',
        'fraudOffset' => -1000,
        'splits' => [['type' => 'MarketPlace', 'account' => 'attacker', 'amount' => ['value' => 1000]]],
        'mpiData' => ['authenticationResponse' => 'Y', 'eci' => '05'],
        'shopperStatement' => 'injected statement',
        'enableRecurring' => true,
        'trustedShopper' => true,
        'shopperReference' => 'another-shopper',
    ];

    public function testShopperCannotSetMerchantFieldsOfTheOrderRequest(): void
    {
        $this->assertNoMerchantFieldsFromStateData($this->buildOrderRequest());
    }

    public function testShopperCannotSetMerchantFieldsOfTheCartRequest(): void
    {
        $request = $this->buildCartRequest();

        $this->assertNoMerchantFieldsFromStateData($request);
        // Without a customer, the shopper data is not set, so the shopper reference must not come from the state data.
        $this->assertNull($request->getShopperReference());
    }

    public function testRiskDataKeepsOnlyTheClientData(): void
    {
        $this->assertSame(['clientData' => 'client-data'], $this->buildOrderRequest()->getRiskData());
        $this->assertSame(['clientData' => 'client-data'], $this->buildCartRequest()->getRiskData());
    }

    public function testValidatedStateDataStillPopulatesTheRequest(): void
    {
        $request = $this->buildOrderRequest();

        $this->assertSame('scheme', $request->getPaymentMethod()->getType());
        $this->assertSame(['value' => 3], $request->getInstallments());
        $this->assertSame('0123456789', $request->getSocialSecurityNumber());
        $this->assertSame('conversion-id', $request->getConversionId());
    }

    public function testBankAccountOfRatepayDirectDebitReachesTheRequest(): void
    {
        $expected = ['iban' => 'DE87123456781234567890', 'ownerName' => 'A. Schneider', 'countryCode' => 'DE'];

        foreach ([$this->buildOrderRequest(), $this->buildCartRequest()] as $request) {
            $body = json_decode(json_encode($request), true);
            $this->assertEquals($expected, $body['bankAccount']);
        }
    }

    private function assertNoMerchantFieldsFromStateData(IntegrationPaymentRequest $request): void
    {
        $this->assertNull($request->getFraudOffset());
        $this->assertNull($request->getSplits());
        $this->assertNull($request->getMpiData());
        $this->assertNull($request->getShopperStatement());
        $this->assertNull($request->getEnableRecurring());
        $this->assertNull($request->getTrustedShopper());
    }

    private function buildOrderRequest(): IntegrationPaymentRequest
    {
        $order = new OrderEntity();
        $order->setOrderNumber('10001');

        return $this->createService()->buildPaymentRequestFromOrder(
            $this->createContext(),
            $order,
            'https://shop.test/return',
            'scheme',
            self::STATE_DATA,
            1000
        );
    }

    private function buildCartRequest(): IntegrationPaymentRequest
    {
        // The cart name is a constructor argument up to Shopware 6.4
        $cart = (new \ReflectionMethod(Cart::class, '__construct'))->getNumberOfParameters() > 1 ?
            new Cart('adyen', 'cart-token') :
            new Cart('cart-token');
        $cart->setPrice(new CartPrice(
            10.0,
            10.0,
            10.0,
            new CalculatedTaxCollection(),
            new TaxRuleCollection(),
            CartPrice::TAX_STATE_GROSS
        ));

        return $this->createService()->buildPaymentRequestFromCart(
            $this->createContext(),
            $cart,
            'https://shop.test/return',
            '10001',
            'paypal',
            self::STATE_DATA
        );
    }

    private function createContext(): SalesChannelContext
    {
        $currency = new CurrencyEntity();
        $currency->setIsoCode('EUR');
        $salesChannel = new SalesChannelEntity();
        $salesChannel->setId('sales-channel-1');

        $context = $this->getSimpleMock(SalesChannelContext::class);
        $context->method('getCurrency')->willReturn($currency);
        $context->method('getSalesChannel')->willReturn($salesChannel);

        return $context;
    }

    private function createService(): PaymentRequestService
    {
        $salesChannelRepository = $this->getSimpleMock(SalesChannelRepository::class);
        $salesChannelRepository->method('getCurrentDomainUrl')->willReturn('https://shop.test');

        $configurationService = $this->getSimpleMock(ConfigurationService::class);
        $configurationService->method('getMerchantAccount')->willReturn('MerchantAccount');

        $captureConfigurationResolver = $this->getSimpleMock(CaptureConfigurationResolver::class);
        $captureConfigurationResolver->method('resolveByHandler')
            ->willReturn(new CaptureConfiguration(CaptureMode::IMMEDIATE));

        // The real validator is used: the test checks what it lets through. Addresses, shopper data and browser
        // info are not part of this test.
        return $this->getMockBuilder(PaymentRequestService::class)
            ->setConstructorArgs([
                $this->getSimpleMock(ClientService::class),
                $configurationService,
                $captureConfigurationResolver,
                $this->getSimpleMock(Currency::class),
                new CheckoutStateDataValidator(),
                $this->getSimpleMock(RatePayDeviceFingerprintParamsProvider::class),
                $salesChannelRepository,
                $this->getSimpleMock(EntityRepository::class),
                $this->getSimpleMock(RequestStack::class),
                $this->getSimpleMock(OrderTransactionRepository::class),
                $this->createMock(LoggerInterface::class),
            ])
            ->onlyMethods(['setBrowserInfo', 'setDeliveryAddress', 'setBillingAddress', 'setShopperData'])
            ->getMock();
    }
}
