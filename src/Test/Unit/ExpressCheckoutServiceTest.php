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

use Adyen\Shopware\Service\ClientService;
use Adyen\Shopware\Service\ExpressCheckoutService;
use Adyen\Shopware\Service\PaymentMethodsFilterService;
use Adyen\Shopware\Service\Repository\ExpressCheckoutRepository;
use Adyen\Shopware\Test\Common\AdyenTestCase;
use Adyen\Shopware\Util\Currency;
use PHPUnit\Framework\MockObject\MockObject;
use RuntimeException;
use Shopware\Core\Checkout\Cart\Delivery\Struct\ShippingLocation;
use Shopware\Core\Checkout\Cart\Order\OrderConverter;
use Shopware\Core\Checkout\Cart\SalesChannel\CartService;
use Shopware\Core\Checkout\Customer\Aggregate\CustomerAddress\CustomerAddressEntity;
use Shopware\Core\Checkout\Customer\Aggregate\CustomerGroup\CustomerGroupEntity;
use Shopware\Core\Checkout\Customer\CustomerEntity;
use Shopware\Core\Checkout\Payment\PaymentMethodEntity;
use Shopware\Core\Checkout\Shipping\ShippingMethodEntity;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\System\Country\Aggregate\CountryState\CountryStateEntity;
use Shopware\Core\System\Country\CountryEntity;
use Shopware\Core\System\Currency\CurrencyEntity;
use Shopware\Core\System\SalesChannel\Context\AbstractSalesChannelContextFactory;
use Shopware\Core\System\SalesChannel\Context\SalesChannelContextPersister;
use Shopware\Core\System\SalesChannel\Context\SalesChannelContextService;
use Shopware\Core\System\SalesChannel\Context\SalesChannelContextServiceInterface;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Shopware\Core\System\SalesChannel\SalesChannelEntity;

class ExpressCheckoutServiceTest extends AdyenTestCase
{
    private MockObject $contextPersister;
    private MockObject $expressCheckoutRepository;
    private MockObject $salesChannelContextService;
    private MockObject $salesChannelContextFactory;
    private ExpressCheckoutService $expressCheckoutService;

    protected function setUp(): void
    {
        parent::setUp();

        $this->contextPersister = $this->getSimpleMock(SalesChannelContextPersister::class);
        $this->expressCheckoutRepository = $this->getSimpleMock(ExpressCheckoutRepository::class);
        $this->salesChannelContextService = $this->createMock(SalesChannelContextServiceInterface::class);
        $this->salesChannelContextFactory = $this->createMock(AbstractSalesChannelContextFactory::class);

        $this->expressCheckoutService = new ExpressCheckoutService(
            $this->getSimpleMock(CartService::class),
            $this->expressCheckoutRepository,
            $this->getSimpleMock(PaymentMethodsFilterService::class),
            $this->getSimpleMock(ClientService::class),
            $this->getSimpleMock(Currency::class),
            $this->contextPersister,
            $this->getSimpleMock(EntityRepository::class),
            $this->getSimpleMock(OrderConverter::class),
            $this->salesChannelContextService,
            $this->salesChannelContextFactory
        );
    }

    public function testShippingMethodIsPersistedWithTheContextToken(): void
    {
        // A context rebuilt from the token (PayPal express finalize) must carry the shipping method the shopper was
        // charged for instead of the sales channel default, which may be blocked for the delivery country.
        $context = $this->createSalesChannelContext();
        $this->salesChannelContextFactory->method('create')->willReturn($this->createSalesChannelContext());

        $this->contextPersister->expects($this->once())
            ->method('save')
            ->with(
                'cart-token',
                [
                    SalesChannelContextService::PAYMENT_METHOD_ID => 'paypal',
                    SalesChannelContextService::SHIPPING_METHOD_ID => 'express',
                ],
                'sales-channel-1',
                null
            );

        $this->expressCheckoutService->changeContext(null, $context);
    }

    public function testContextPersistedWithTheTokenIsReturned(): void
    {
        $persistedContext = $this->createSalesChannelContext();
        $this->salesChannelContextService->method('get')->willReturn($persistedContext);

        $this->assertSame(
            $persistedContext,
            $this->expressCheckoutService->getSalesChannelContext('cart-token', 'sales-channel-1')
        );
    }

    public function testExpiredContextIsRejected(): void
    {
        // Once the persisted row has expired Shopware builds a context with the sales channel defaults under a
        // fresh token. Nothing may be persisted or ordered with it in place of the express checkout context.
        $expiredContext = $this->getSimpleMock(SalesChannelContext::class);
        $expiredContext->method('getToken')->willReturn('fresh-token');
        $this->salesChannelContextService->method('get')->willReturn($expiredContext);

        $this->expectException(RuntimeException::class);

        $this->expressCheckoutService->getSalesChannelContext('cart-token', 'sales-channel-1');
    }

    public function testExpiredContextErrorDoesNotContainTheToken(): void
    {
        // The message reaches the plugin log through the express checkout controllers.
        $expiredContext = $this->getSimpleMock(SalesChannelContext::class);
        $expiredContext->method('getToken')->willReturn('fresh-token');
        $this->salesChannelContextService->method('get')->willReturn($expiredContext);

        try {
            $this->expressCheckoutService->getSalesChannelContext('cart-token', 'sales-channel-1');
            $this->fail('The expired context was not rejected.');
        } catch (RuntimeException $exception) {
            $this->assertStringNotContainsString('cart-token', $exception->getMessage());
        }
    }

    public function testCustomerIsPersistedWithTheShippingMethod(): void
    {
        $context = $this->createSalesChannelContext();
        $address = new CustomerAddressEntity();
        $address->setId('address-1');
        $address->setCountry(new CountryEntity());
        $customer = new CustomerEntity();
        $customer->setId('customer-1');
        $customer->setDefaultBillingAddress($address);
        $this->expressCheckoutRepository->method('findCustomerById')
            ->with('customer-1', $context)
            ->willReturn($customer);
        $this->salesChannelContextFactory->method('create')->willReturn($this->createSalesChannelContext($customer));

        // The customer id goes into the payload and, for the shopper's own session row, into the customer_id column
        $this->contextPersister->expects($this->once())
            ->method('save')
            ->with(
                'cart-token',
                [
                    SalesChannelContextService::PAYMENT_METHOD_ID => 'paypal',
                    SalesChannelContextService::SHIPPING_METHOD_ID => 'express',
                    SalesChannelContextService::CUSTOMER_ID => 'customer-1',
                ],
                'sales-channel-1',
                'customer-1'
            );

        $this->expressCheckoutService->changeContext('customer-1', $context);
    }

    public function testExpressCartTokenDoesNotTakeOverTheCustomerBinding(): void
    {
        $context = $this->createSalesChannelContext();
        $address = new CustomerAddressEntity();
        $address->setId('address-1');
        $address->setCountry(new CountryEntity());
        $customer = new CustomerEntity();
        $customer->setId('customer-1');
        $customer->setDefaultBillingAddress($address);
        $this->expressCheckoutRepository->method('findCustomerById')->willReturn($customer);
        $this->salesChannelContextFactory->method('create')->willReturn($this->createSalesChannelContext($customer));

        // The customer_id column is unique per sales channel and resolves the customer's own session, so the row of
        // the temporary express cart token carries the customer in its payload only
        $this->contextPersister->expects($this->once())
            ->method('save')
            ->with(
                'cart-token',
                [
                    SalesChannelContextService::PAYMENT_METHOD_ID => 'paypal',
                    SalesChannelContextService::SHIPPING_METHOD_ID => 'express',
                    SalesChannelContextService::CUSTOMER_ID => 'customer-1',
                ],
                'sales-channel-1',
                null
            );

        $this->expressCheckoutService->changeContext('customer-1', $context, false);
    }

    public function testGuestContextIsBuiltForTheDeliveryCountry(): void
    {
        // A guest without an address has a context resolved for the default country of the sales channel. The
        // context for the delivery country must be built by Shopware, which resolves the tax rules of that country.
        $country = new CountryEntity();
        $country->setId('country-at');
        $state = new CountryStateEntity();
        $state->setId('state-vienna');
        $shippingLocation = new ShippingLocation($country, $state, null);
        $builtContext = $this->createSalesChannelContext();

        $this->salesChannelContextFactory->expects($this->once())
            ->method('create')
            ->with('express-token', 'sales-channel-1', [
                SalesChannelContextService::CURRENCY_ID => 'currency-eur',
                SalesChannelContextService::LANGUAGE_ID => Context::createDefaultContext()->getLanguageId(),
                SalesChannelContextService::DOMAIN_ID => 'domain-1',
                SalesChannelContextService::PAYMENT_METHOD_ID => 'paypal',
                SalesChannelContextService::SHIPPING_METHOD_ID => 'express',
                SalesChannelContextService::COUNTRY_ID => 'country-at',
                SalesChannelContextService::COUNTRY_STATE_ID => 'state-vienna',
            ])
            ->willReturn($builtContext);

        $context = $this->createSalesChannelContext();

        $this->assertSame(
            $builtContext,
            $this->expressCheckoutService->createContext(
                $context,
                'express-token',
                $shippingLocation,
                $context->getPaymentMethod()
            )
        );
    }

    public function testCustomerContextIsBuiltForTheDeliveryAddress(): void
    {
        $billingAddress = $this->createAddress('billing-address');
        $shippingAddress = $this->createAddress('shipping-address');
        $customer = new CustomerEntity();
        $customer->setId('customer-1');
        $customer->setActiveBillingAddress($billingAddress);
        $shippingMethod = new ShippingMethodEntity();
        $shippingMethod->setId('dpd');
        $builtContext = $this->createSalesChannelContext($customer);

        $this->salesChannelContextFactory->expects($this->once())
            ->method('create')
            ->with('express-token', 'sales-channel-1', $this->callback(
                fn (array $options): bool => $options[SalesChannelContextService::CUSTOMER_ID] === 'customer-1'
                    && $options[SalesChannelContextService::SHIPPING_ADDRESS_ID] === 'shipping-address'
                    && $options[SalesChannelContextService::BILLING_ADDRESS_ID] === 'billing-address'
                    && $options[SalesChannelContextService::SHIPPING_METHOD_ID] === 'dpd'
                    && !isset($options[SalesChannelContextService::COUNTRY_ID])
            ))
            ->willReturn($builtContext);

        $context = $this->createSalesChannelContext();

        $this->assertSame(
            $builtContext,
            $this->expressCheckoutService->createContext(
                $context,
                'express-token',
                ShippingLocation::createFromAddress($shippingAddress),
                $context->getPaymentMethod(),
                $customer,
                $shippingMethod
            )
        );
    }

    public function testContextOfAGuestCreatedFromThePayPalAddressIsBuiltForThatAddress(): void
    {
        // PayPal express finalize: the context rebuilt from the cart token has no address yet, the order is placed
        // with the context of the guest created from the delivery address selected in PayPal
        $customer = new CustomerEntity();
        $customer->setId('guest-1');
        $guestAddress = $this->createAddress('guest-address');
        $this->expressCheckoutRepository->method('createGuestCustomer')->willReturn($customer);
        $this->expressCheckoutRepository->method('createAddress')->willReturn($guestAddress);
        $builtContext = $this->createSalesChannelContext($customer);

        $this->salesChannelContextFactory->expects($this->once())
            ->method('create')
            ->with('express-token', 'sales-channel-1', $this->callback(
                fn (array $options): bool => $options[SalesChannelContextService::CUSTOMER_ID] === 'guest-1'
                    && $options[SalesChannelContextService::SHIPPING_ADDRESS_ID] === 'guest-address'
                    && $options[SalesChannelContextService::BILLING_ADDRESS_ID] === 'guest-address'
            ))
            ->willReturn($builtContext);

        $this->assertSame(
            $builtContext,
            $this->expressCheckoutService->createCustomerAndUpdateContext(
                $this->createSalesChannelContext(),
                'express-token',
                ['email' => 'guest@example.com', 'countryCode' => 'AT']
            )
        );
    }

    public function testContextOfAGuestInTheSessionIsBuiltForTheCountrySelectedInThePaymentSheet(): void
    {
        // The country a guest already in the session selects in PayPal or Google Pay is not stored as an address of
        // the guest. Shopware would build the context for the stored address of the guest instead.
        $customer = new CustomerEntity();
        $customer->setId('guest-1');
        $customer->setGuest(true);
        $country = new CountryEntity();
        $country->setId('country-at');
        $builtContext = $this->createSalesChannelContext($customer);

        $this->salesChannelContextFactory->expects($this->once())
            ->method('create')
            ->with('express-token', 'sales-channel-1', $this->callback(
                fn (array $options): bool => $options[SalesChannelContextService::COUNTRY_ID] === 'country-at'
                    && !isset($options[SalesChannelContextService::CUSTOMER_ID])
            ))
            ->willReturn($builtContext);
        $builtContext->expects($this->once())->method('assign')->with(['customer' => $customer]);

        $context = $this->createSalesChannelContext();

        $this->assertSame(
            $builtContext,
            $this->expressCheckoutService->createContext(
                $context,
                'express-token',
                ShippingLocation::createFromCountry($country),
                $context->getPaymentMethod(),
                $customer
            )
        );
    }

    public function testContextWithoutTheGivenCustomerIsRejected(): void
    {
        // Shopware does not load a customer that is inactive or bound to another sales channel
        $customer = new CustomerEntity();
        $customer->setId('customer-1');
        $this->salesChannelContextFactory->method('create')->willReturn($this->createSalesChannelContext());

        $this->expectException(RuntimeException::class);

        $context = $this->createSalesChannelContext();
        $this->expressCheckoutService->createContext(
            $context,
            'express-token',
            ShippingLocation::createFromAddress($this->createAddress('address-1')),
            $context->getPaymentMethod(),
            $customer
        );
    }

    private function createAddress(string $id): CustomerAddressEntity
    {
        $country = new CountryEntity();
        $country->setId('country-at');
        $address = new CustomerAddressEntity();
        $address->setId($id);
        $address->setCountry($country);

        return $address;
    }

    private function createSalesChannelContext(?CustomerEntity $customer = null): MockObject
    {
        $paymentMethod = new PaymentMethodEntity();
        $paymentMethod->setId('paypal');
        $shippingMethod = new ShippingMethodEntity();
        $shippingMethod->setId('express');
        $salesChannel = new SalesChannelEntity();
        $salesChannel->setId('sales-channel-1');

        $currency = new CurrencyEntity();
        $currency->setId('currency-eur');
        $customerGroup = new CustomerGroupEntity();
        $customerGroup->setId('customer-group-1');

        $context = $this->getSimpleMock(SalesChannelContext::class);
        $context->method('getContext')->willReturn(Context::createDefaultContext());
        $context->method('getToken')->willReturn('cart-token');
        $context->method('getSalesChannel')->willReturn($salesChannel);
        $context->method('getSalesChannelId')->willReturn('sales-channel-1');
        $context->method('getDomainId')->willReturn('domain-1');
        $context->method('getCurrency')->willReturn($currency);
        $context->method('getCurrentCustomerGroup')->willReturn($customerGroup);
        $context->method('getPaymentMethod')->willReturn($paymentMethod);
        $context->method('getShippingMethod')->willReturn($shippingMethod);
        $context->method('getCustomer')->willReturn($customer);

        return $context;
    }
}
