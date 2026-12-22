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

namespace Adyen\Shopware\Service;

use Adyen\AdyenException;
use Adyen\Model\Checkout\Amount;
use Adyen\Model\Checkout\DeliveryMethod;
use Adyen\Model\Checkout\PaypalUpdateOrderRequest;
use Adyen\Model\Checkout\PaypalUpdateOrderResponse;
use Adyen\Service\Checkout\UtilityApi;
use Adyen\Shopware\Exception\ResolveCountryException;
use Adyen\Shopware\Service\Repository\ExpressCheckoutRepository;
use Adyen\Shopware\Exception\ResolveShippingMethodException;
use Adyen\Shopware\Util\Currency;
use Exception;
use JsonException;
use RuntimeException;
use Shopware\Core\Checkout\Cart\AbstractCartPersister;
use Shopware\Core\Checkout\Cart\Cart;
use Shopware\Core\Checkout\Cart\Delivery\Struct\ShippingLocation;
use Shopware\Core\Checkout\Cart\LineItem\LineItem;
use Shopware\Core\Checkout\Cart\Order\OrderConversionContext;
use Shopware\Core\Checkout\Cart\Order\OrderConverter;
use Shopware\Core\Checkout\Cart\SalesChannel\CartService;
use Shopware\Core\Checkout\Customer\CustomerEntity;
use Shopware\Core\Checkout\Order\OrderEntity;
use Shopware\Core\Checkout\Payment\PaymentMethodEntity;
use Shopware\Core\Checkout\Shipping\ShippingMethodCollection;
use Shopware\Core\Checkout\Shipping\ShippingMethodEntity;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\SalesChannel\Context\AbstractSalesChannelContextFactory;
use Shopware\Core\System\SalesChannel\Context\SalesChannelContextPersister;
use Shopware\Core\System\SalesChannel\Context\SalesChannelContextService;
use Shopware\Core\System\SalesChannel\Context\SalesChannelContextServiceInterface;
use Shopware\Core\System\SalesChannel\Context\SalesChannelContextServiceParameters;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

class ExpressCheckoutService
{
    /** @var CartService */
    private CartService $cartService;

    /**
     * @var ExpressCheckoutRepository
     */
    private ExpressCheckoutRepository $expressCheckoutRepository;

    /**
     * @var PaymentMethodsFilterService
     */
    private PaymentMethodsFilterService $paymentMethodsFilterService;

    /**
     * @var Currency
     */
    private Currency $currencyUtil;

    /**
     * @var ClientService
     */
    protected ClientService $clientService;

    /**
     * @var SalesChannelContextPersister
     */
    private SalesChannelContextPersister $contextPersister;

    /**
     * @var EntityRepository
     */
    private EntityRepository $orderRepository;

    /** @var OrderConverter */
    private OrderConverter $orderConverter;

    /** @var SalesChannelContextServiceInterface $salesChannelContextService */
    private SalesChannelContextServiceInterface $salesChannelContextService;

    /** @var AbstractCartPersister */
    private AbstractCartPersister $cartPersister;

    /** @var AbstractSalesChannelContextFactory */
    private AbstractSalesChannelContextFactory $salesChannelContextFactory;

    /**
     * @param CartService $cartService
     * @param ExpressCheckoutRepository $expressCheckoutRepository
     * @param PaymentMethodsFilterService $paymentMethodsFilterService
     * @param ClientService $clientService
     * @param Currency $currencyUtil
     * @param SalesChannelContextPersister $contextPersister
     * @param EntityRepository $orderRepository
     * @param OrderConverter $orderConverter
     * @param SalesChannelContextServiceInterface $salesChannelContextService
     * @param AbstractCartPersister $cartPersister
     * @param AbstractSalesChannelContextFactory $salesChannelContextFactory
     */
    public function __construct(
        CartService $cartService,
        ExpressCheckoutRepository $expressCheckoutRepository,
        PaymentMethodsFilterService $paymentMethodsFilterService,
        ClientService $clientService,
        Currency $currencyUtil,
        SalesChannelContextPersister $contextPersister,
        EntityRepository $orderRepository,
        OrderConverter $orderConverter,
        SalesChannelContextServiceInterface $salesChannelContextService,
        AbstractCartPersister $cartPersister,
        AbstractSalesChannelContextFactory $salesChannelContextFactory
    ) {
        $this->cartService = $cartService;
        $this->expressCheckoutRepository = $expressCheckoutRepository;
        $this->paymentMethodsFilterService = $paymentMethodsFilterService;
        $this->clientService = $clientService;
        $this->currencyUtil = $currencyUtil;
        $this->contextPersister = $contextPersister;
        $this->orderRepository = $orderRepository;
        $this->orderConverter = $orderConverter;
        $this->salesChannelContextService = $salesChannelContextService;
        $this->cartPersister = $cartPersister;
        $this->salesChannelContextFactory = $salesChannelContextFactory;
    }

    /**
     * @param string $token
     * @param string $salesChannelId
     * @param SalesChannelContext|null $requestContext When given, its language and domain are applied to the rebuilt
     *                                                 context and its currency is used when none is persisted with
     *                                                 the token.
     *
     * @return SalesChannelContext
     *
     * @throws RuntimeException When the context persisted with the token has expired
     */
    public function getSalesChannelContext(
        string $token,
        string $salesChannelId,
        ?SalesChannelContext $requestContext = null
    ): SalesChannelContext {
        $context = $this->salesChannelContextService->get(
            new SalesChannelContextServiceParameters(
                $salesChannelId,
                $token,
                $requestContext ? $requestContext->getContext()->getLanguageId() : null,
                $requestContext ? $requestContext->getCurrency()->getId() : null,
                $requestContext ? $requestContext->getDomainId() : null
            )
        );

        // Once the row persisted with the token has expired, Shopware drops its payload and builds a context with
        // the sales channel defaults under a fresh token. Nothing may be persisted or ordered with that context.
        if ($context->getToken() !== $token) {
            throw new RuntimeException('The sales channel context persisted with the cart token has expired.');
        }

        return $context;
    }

    /**
     * Retrieves the express checkout configuration on the product page.
     *
     * @param string $productId The ID of the product.
     * @param int $quantity The quantity of the product.
     * @param SalesChannelContext $salesChannelContext The current sales channel context.
     * @param array $newAddress Optional new address details.
     * @param array $newShipping Optional new shipping method details.
     * @param string $formattedHandlerIdentifier
     * @param string|null $page Storefront page (product, cart or offcanvas) the configuration is requested for.
     *
     * @return array The configuration for express checkout.
     *
     * @throws Exception
     */
    public function getExpressCheckoutConfig(
        string $productId,
        int $quantity,
        SalesChannelContext $salesChannelContext,
        array $newAddress = [],
        array $newShipping = [],
        string $formattedHandlerIdentifier = '',
        ?string $page = null
    ): array {
        try {
            $cartData = $this->createCart(
                $productId,
                $quantity,
                $salesChannelContext,
                $newAddress,
                $newShipping,
                $formattedHandlerIdentifier
            );

            /** @var Cart $cart */
            $cart = $cartData['cart'];

            $currency = $salesChannelContext->getCurrency()->getIsoCode();
            $amountInMinorUnits = $this->currencyUtil->sanitize($cart->getPrice()->getTotalPrice(), $currency);

            // Available shipping methods for the given address
            $shippingMethods = $this->getFormatedShippingMethods($cartData, $currency);

            if (empty($shippingMethods)) {
                throw new ResolveShippingMethodException('No shipping method found!');
            }

            // Available payment methods
            $paymentMethods = $cartData['paymentMethods'];
            if ($page !== null) {
                $paymentMethods = $this->paymentMethodsFilterService->filterExpressCheckoutPaymentMethodsByPage(
                    $paymentMethods,
                    $page,
                    $salesChannelContext->getSalesChannelId()
                );
            }

            // Delete temporary cart for product
            if ($productId !== '-1') {
                $this->deleteTemporaryCart($cartData);
            }

            return [
                'currency' => $currency,
                'amount' => $amountInMinorUnits,
                'countryCode' => $this->getCountryCode(
                    $salesChannelContext->getCustomer(),
                    $salesChannelContext
                ),
                'paymentMethodsResponse' => json_encode($paymentMethods),
                'shippingMethodsResponse' => array_values($shippingMethods),
            ];
        } catch (ResolveCountryException $exception) {
            return [
                'error' => 'ResolveCountryException',
                'message' => $exception->getMessage()
            ];
        } catch (ResolveShippingMethodException $exception) {
            return [
                'error' => 'ResolveShippingMethodException',
                'message' => $exception->getMessage()
            ];
        }
    }

    /**
     *
     * Retrieves the customer's active address if the customer exists,
     * otherwise, returns the default country of the sales channel.
     *
     * @param CustomerEntity|null $customer
     * @param SalesChannelContext $salesChannelContext
     *
     * @return string
     */
    public function getCountryCode(?CustomerEntity $customer, SalesChannelContext $salesChannelContext): string
    {
        return $this->expressCheckoutRepository->getCountryCode($customer, $salesChannelContext);
    }

    /**
     * Creates a cart for PayPal Express Checkout with the provided product.
     *
     * @param string $productId The ID of the product.
     * @param int $quantity The quantity of the product.
     * @param SalesChannelContext $salesChannelContext The current sales channel context.
     * @param string $formattedHandlerIdentifier
     *
     * @return array The cart, shipping methods, selected shipping method, and payment methods.
     *
     * @throws ResolveCountryException
     * @throws ResolveShippingMethodException
     */
    public function createCartForPayPalGuestExpressCheckout(
        string $productId,
        int $quantity,
        SalesChannelContext $salesChannelContext,
        string $formattedHandlerIdentifier = '',
    ): array {
        $customer = $salesChannelContext->getCustomer();
        $token = $salesChannelContext->getToken();
        $cart = $this->cartService->getCart($token, $salesChannelContext);

        if ($productId !== "-1") {
            $lineItem = new LineItem($productId, 'product', $productId, $quantity);
            $cart = $this->cartService->createNew($tokenNew = Uuid::randomHex());
            $cart->add($lineItem);
            $token = $tokenNew;
        }
        $country = $this->expressCheckoutRepository->resolveCountry($salesChannelContext);
        $shippingLocation = ShippingLocation::createFromCountry($country);

        return $this->returnExpressCheckoutCartData(
            $cart,
            $token,
            $formattedHandlerIdentifier,
            [],
            $shippingLocation,
            $customer,
            $salesChannelContext
        );
    }

    /**
     * @param string $productId
     * @param int $quantity
     * @param SalesChannelContext $salesChannelContext
     * @param array $newAddress
     * @param array $newShipping
     * @param string $formattedHandlerIdentifier
     * @param string $guestEmail
     * @param bool $makeNewCustomer
     * @param bool $createNewAddress
     * @param string|null $token
     * @param OrderEntity|null $order
     * @param string|null $fallbackShippingMethodId Shipping method to fall back to when $newShipping names none,
     *                                              instead of the method of the given context
     *
     * @return array
     *
     * @throws ResolveCountryException
     * @throws ResolveShippingMethodException
     */
    public function createCart(
        string $productId,
        int $quantity,
        SalesChannelContext $salesChannelContext,
        array $newAddress = [],
        array $newShipping = [],
        string $formattedHandlerIdentifier = '',
        string $guestEmail = '',
        bool $makeNewCustomer = false,
        bool $createNewAddress = false,
        ?string $token = null,
        ?OrderEntity $order = null,
        ?string $fallbackShippingMethodId = null
    ): array {
        $customer = $salesChannelContext->getCustomer();

        if ($order && $customer) {
            return $this->returnExpressCartDataForExistingOrder(
                $order,
                $newAddress,
                $newShipping,
                $formattedHandlerIdentifier,
                $customer,
                $salesChannelContext
            );
        }

        !$token && $token = $salesChannelContext->getToken();
        $cart = $this->cartService->getCart($token, $salesChannelContext);

        if ($productId !== "-1") { // product page
            // Creating new cart with the product from the product page
            $lineItem = new LineItem($productId, 'product', $productId, $quantity);
            $cart = $this->cartService->createNew($tokenNew = Uuid::randomHex());
            $cart->add($lineItem);
            $token = $tokenNew;
        }

        // Guest user in session during order creation
        if ($createNewAddress) {
            return $this->returnExpressCheckoutCartDataForGuestUserInSession(
                $cart,
                $token,
                $newAddress,
                $newShipping,
                $formattedHandlerIdentifier,
                $customer,
                $salesChannelContext
            );
        }

        // Guest user without session during order creation
        if ($makeNewCustomer) {
            return $this->returnExpressCheckoutCartDataForGuestUserWithoutSession(
                $cart,
                $token,
                $newAddress,
                $newShipping,
                $formattedHandlerIdentifier,
                $guestEmail,
                $salesChannelContext
            );
        }

        // Resolving shipping location for customer user
        if ($customer) {
            $shippingLocation = ShippingLocation::createFromAddress($customer->getDefaultShippingAddress());
        }

        // Resolving shipping location for guest user
        if (!$customer || $customer->getGuest()) {
            $country = $this->expressCheckoutRepository->resolveCountry($salesChannelContext, $newAddress);
            $shippingLocation = ShippingLocation::createFromCountry($country);
        }

        return $this->returnExpressCheckoutCartData(
            $cart,
            $token,
            $formattedHandlerIdentifier,
            $newShipping,
            $shippingLocation,
            $customer,
            $salesChannelContext,
            $fallbackShippingMethodId
        );
    }

    /**
     * Updates the SalesChannelContext for guest customer.
     *
     * @param ?string $customerId The ID of the customer whose context should be updated.
     * @param SalesChannelContext $salesChannelContext The existing sales channel context to be updated.
     *
     * @return SalesChannelContext The updated SalesChannelContext with the customer's details.
     *
     * @throws JsonException
     * @throws Exception
     */
    public function changeContext(
        ?string $customerId,
        SalesChannelContext $salesChannelContext
    ): SalesChannelContext {
        // Fetch the customer by ID
        if (!$customerId) {
            $salesChannelContext = $this->createContext(
                $salesChannelContext,
                $salesChannelContext->getToken(),
                $salesChannelContext->getShippingLocation(),
                $salesChannelContext->getPaymentMethod(),
            );

            $this->persistContext($salesChannelContext, true);

            return $salesChannelContext;
        }

        $customer = $this->expressCheckoutRepository->findCustomerById($customerId, $salesChannelContext);

        // Create the shipping location from the customer's billing address
        $shippingLocation = ShippingLocation::createFromAddress($customer->getDefaultBillingAddress());

        // Update the context
        $salesChannelContext = $this->createContext(
            $salesChannelContext,
            $salesChannelContext->getToken(),
            $shippingLocation,
            $salesChannelContext->getPaymentMethod(),
            $customer
        );

        $this->persistContext($salesChannelContext, true);

        return $salesChannelContext;
    }

    /**
     * Persists the express checkout context under the temporary express cart token, so that the
     * payment can be finalized in a later request.
     *
     * @param SalesChannelContext $sessionContext The shopper's live session context.
     * @param SalesChannelContext $expressContext The context bound to the temporary express cart token.
     *
     * @return void
     *
     * @throws JsonException
     */
    public function persistExpressContext(
        SalesChannelContext $sessionContext,
        SalesChannelContext $expressContext
    ): void {
        $salesChannelId = $expressContext->getSalesChannel()->getId();

        // Express checkout started from the cart page: no temporary cart is involved, the shopper's
        // own context row is the one being used and its customer binding must stay intact.
        if ($expressContext->getToken() === $sessionContext->getToken()) {
            $this->changeContext($expressContext->getCustomerId(), $expressContext);

            return;
        }

        // Carry over the shopper's session payload so the express context is not rebuilt from sales channel defaults.
        $payload = $this->contextPersister->load($sessionContext->getToken(), $salesChannelId);
        unset($payload['token'], $payload['expired']);

        $payload[SalesChannelContextService::CUSTOMER_ID] = $expressContext->getCustomerId();
        $payload[SalesChannelContextService::PAYMENT_METHOD_ID] = $expressContext->getPaymentMethod()->getId();
        $payload[SalesChannelContextService::SHIPPING_METHOD_ID] = $expressContext->getShippingMethod()->getId();

        $this->contextPersister->save($expressContext->getToken(), $payload, $salesChannelId);
    }

    /**
     * Snapshot of the shopper's persisted context payload, to be taken BEFORE an express order is
     * placed and handed back to restoreSessionContext() afterwards.
     *
     * @param SalesChannelContext $sessionContext
     *
     * @return array<string, mixed>
     * @throws JsonException
     */
    public function snapshotContextPayload(SalesChannelContext $sessionContext): array
    {
        $payload = $this->contextPersister->load(
            $sessionContext->getToken(),
            $sessionContext->getSalesChannel()->getId()
        );

        unset($payload['token'], $payload['expired']);

        return $payload;
    }

    /**
     * Repairs the shopper's session context after an express order was placed under the temporary
     * express cart token.
     *
     * @param SalesChannelContext $sessionContext The shopper's live session context.
     * @param string $expressToken The temporary express cart token the order was placed with.
     * @param array<string, mixed> $payloadSnapshot Payload captured before the order was placed.
     *
     * @return void
     *
     * @throws JsonException
     */
    public function restoreSessionContext(
        SalesChannelContext $sessionContext,
        string $expressToken,
        array $payloadSnapshot
    ): void {
        $customerId = $sessionContext->getCustomerId();

        if ($customerId === null || $expressToken === $sessionContext->getToken()) {
            return;
        }

        $salesChannelId = $sessionContext->getSalesChannel()->getId();

        // Drop the express row first so it no longer holds the unique customer id, then restore the
        // shopper's own row from the snapshot.
        $this->contextPersister->delete($expressToken, $salesChannelId);

        $payloadSnapshot[SalesChannelContextService::CUSTOMER_ID] = $customerId;

        $this->contextPersister->save(
            $sessionContext->getToken(),
            $payloadSnapshot,
            $salesChannelId,
            $customerId
        );
    }

    /**
     * @param string $cartToken
     * @param array $data
     * @param SalesChannelContext $salesChannelContext
     * @param array $newAddress
     * @param array $newShipping
     *
     * @return PaypalUpdateOrderResponse
     * @throws AdyenException|ResolveCountryException|ResolveShippingMethodException
     * @throws Exception
     */
    public function paypalUpdateOrder(
        string $cartToken,
        array $data,
        SalesChannelContext $salesChannelContext,
        array $newAddress = [],
        array $newShipping = []
    ): PaypalUpdateOrderResponse {
        $salesChannelId = $salesChannelContext->getSalesChannel()->getId();
        // Express checkout from the cart page runs on the shopper's own session token, from the product page on a
        // temporary cart token of its own
        $isSessionContext = $salesChannelContext->getToken() === $cartToken;
        $persistedShippingMethodId = null;

        if (!$isSessionContext) {
            // The shipping method selected in an earlier update is persisted with the cart token (see below), so it
            // stays the fallback when the address changes, instead of the method of the storefront session
            $persistedPayload = $this->contextPersister->load($cartToken, $salesChannelId);
            $persistedShippingMethodId = $persistedPayload[SalesChannelContextService::SHIPPING_METHOD_ID] ?? null;
        }

        $cartData = $this->createCart(
            '-1',
            -1,
            $salesChannelContext,
            $newAddress,
            $newShipping,
            'handler_adyen_paypalpaymentmethodhandler',
            '',
            false,
            false,
            $cartToken,
            null,
            $persistedShippingMethodId
        );
        /** @var Cart $cart */
        $cart = $cartData['cart'];

        $utilityApiService = new UtilityApi($this->clientService->getClient($salesChannelId));

        $currency = $salesChannelContext->getCurrency()->getIsoCode();
        $amountInMinorUnits = $this->currencyUtil->sanitize($cart->getPrice()->getTotalPrice(), $currency);
        $amount = new Amount();
        $amount->setCurrency($currency);
        $amount->setValue($amountInMinorUnits);
        $data['amount'] = $amount;
        $paypalUpdateOrderRequest = new PaypalUpdateOrderRequest($data);

        $deliveryMethods = [];
        $shippingMethods = $this->getFormatedShippingMethods($cartData, $currency);

        if (empty($shippingMethods)) {
            throw new ResolveShippingMethodException('No shipping method found!');
        }

        foreach ($shippingMethods as $shippingMethod) {
            $deliveryMethods[] = new DeliveryMethod(
                [
                    'amount' => new Amount($shippingMethod),
                    'description' => $shippingMethod['label'],
                    'reference' => $shippingMethod['id'],
                    'selected' => (!empty($newShipping) && $newShipping['id'] === $shippingMethod['id']) ?
                        $newShipping['selected'] : $shippingMethod['selected'],
                    'type' => 'SHIPPING',
                ]
            );
        }

        $paypalUpdateOrderRequest->setDeliveryMethods($deliveryMethods);


        if (!empty($newShipping)) {
            $this->cartService->recalculate($cart, $cartData['updatedSalesChannelContext']);
        }

        $response = $utilityApiService->updatesOrderForPaypalExpressCheckout($paypalUpdateOrderRequest);

        // A changed address can change the resolved shipping method as well, so it is persisted on every update, but
        // only once PayPal holds the matching amount: a context rebuilt from the token when the order is finalized
        // must not carry a shipping method PayPal was never told about.
        $this->persistContext($cartData['updatedSalesChannelContext'], $isSessionContext);

        return $response;
    }

    /**
     * @param string $orderId
     * @param SalesChannelContext $salesChannelContext
     * @param array $newAddress
     * @param array $newShipping
     * @param string $formattedHandlerIdentifier
     *
     * @return void
     *
     * @throws JsonException
     * @throws ResolveCountryException
     * @throws ResolveShippingMethodException
     */
    public function updateShopOrder(
        string $orderId,
        SalesChannelContext $salesChannelContext,
        array $newAddress = [],
        array $newShipping = [],
        string $formattedHandlerIdentifier = ''
    ): void {
        $order = $this->expressCheckoutRepository->getOrderById($orderId, $salesChannelContext->getContext());
        $customer = $salesChannelContext->getCustomer();
        if (!$order || !$customer || !$customer->getId() ||
            $order->getOrderCustomer()?->getCustomerId() !== $customer->getId() ||
            $order->getSalesChannelId() !== $salesChannelContext->getSalesChannelId()) {
            throw new AccessDeniedHttpException('Order is not accessible');
        }

        $cartData = $this->createCart(
            '-1',
            1,
            $salesChannelContext,
            $newAddress,
            $newShipping,
            $formattedHandlerIdentifier,
            '',
            false,
            false,
            '',
            $order
        );
        /** @var SalesChannelContext $updatedSalesChannelContext */
        $updatedSalesChannelContext = $cartData['updatedSalesChannelContext'];
        $liveContext = $updatedSalesChannelContext->getContext();

        $versionId = null;
        $liveContext->scope(Context::CRUD_API_SCOPE, function (Context $scopedCtx) use ($orderId, &$versionId): void {
            $versionId = $this->orderRepository->createVersion($orderId, $scopedCtx);
        });

        $contextWithNewVersion = $liveContext->createWithVersionId($versionId);

        /** @var OrderEntity $orderWithNewVersion */
        $orderWithNewVersion = $this->expressCheckoutRepository->getOrderById(
            $orderId,
            $contextWithNewVersion
        );
        $cartFromOrder = $this->orderConverter->convertToCart($orderWithNewVersion, $contextWithNewVersion);
        $cartFromOrder->setRuleIds($contextWithNewVersion->getRuleIds());
        $recalculatedCart = $this->cartService->recalculate($cartFromOrder, $updatedSalesChannelContext);

        $newOrderData = $this->orderConverter->convertToOrder(
            $recalculatedCart,
            $updatedSalesChannelContext,
            new OrderConversionContext()
        );
        $newOrderData['id'] = $order->getId();

        $orderDelivery = $order->getDeliveries()?->first();
        if ($orderDelivery) {
            $deliveryFromNewOrderData = ($newOrderData['deliveries'] && count($newOrderData['deliveries']) > 0) ?
                $newOrderData['deliveries'][0] : [];
            $deliveryFromNewOrderData['id'] = $orderDelivery->getId();
            $newOrderData['deliveries'][0] = $deliveryFromNewOrderData;
        }

        $orderTransaction = $order->getTransactions()?->first();
        if ($orderTransaction) {
            $transactionFromNewOrderData = ($newOrderData['transactions'] && count($newOrderData['transactions']) > 0) ?
                $newOrderData['transactions'][0] : [];
            $transactionFromNewOrderData['id'] = $orderTransaction->getId();
            $newOrderData['transactions'][0] = $transactionFromNewOrderData;
        }

        $this->expressCheckoutRepository->upsertOrder($newOrderData, $contextWithNewVersion);

        $liveContext->scope(Context::SYSTEM_SCOPE, function (Context $scopedCtx) use ($versionId): void {
            $this->orderRepository->merge($versionId, $scopedCtx);
        });

        $this->cartService->deleteCart($updatedSalesChannelContext);

        $this->changeContext($cartData['customerId'], $salesChannelContext);
    }

    /**
     * @param Cart $cart
     * @param string $token
     * @param array $newAddress
     * @param array $newShipping
     * @param string $formattedHandlerIdentifier
     * @param string $guestEmail
     * @param SalesChannelContext $salesChannelContext
     *
     * @return array
     *
     * @throws ResolveCountryException
     * @throws ResolveShippingMethodException
     */
    public function returnExpressCheckoutCartDataForGuestUserWithoutSession(
        Cart $cart,
        string $token,
        array $newAddress,
        array $newShipping,
        string $formattedHandlerIdentifier,
        string $guestEmail,
        SalesChannelContext $salesChannelContext
    ): array {
        $customer = $this->expressCheckoutRepository->createGuestCustomer(
            $salesChannelContext,
            $guestEmail,
            $newAddress
        );
        $shippingLocation = ShippingLocation::createFromAddress($customer->getDefaultBillingAddress());

        return $this->returnExpressCheckoutCartData(
            $cart,
            $token,
            $formattedHandlerIdentifier,
            $newShipping,
            $shippingLocation,
            $customer,
            $salesChannelContext
        );
    }

    /**
     * @param Cart $cart
     * @param string $token
     * @param array $newAddress
     * @param array $newShipping
     * @param CustomerEntity $customer
     * @param string $formattedHandlerIdentifier
     * @param SalesChannelContext $salesChannelContext
     *
     * @return array
     *
     * @throws ResolveCountryException
     * @throws ResolveShippingMethodException
     */
    private function returnExpressCheckoutCartDataForGuestUserInSession(
        Cart $cart,
        string $token,
        array $newAddress,
        array $newShipping,
        string $formattedHandlerIdentifier,
        CustomerEntity $customer,
        SalesChannelContext $salesChannelContext
    ): array {
        $shippingLocation = $salesChannelContext->getShippingLocation();

        if (!empty($newAddress)) {
            $guestCustomerAddress = $this->expressCheckoutRepository->createAddress(
                $newAddress,
                $customer,
                $salesChannelContext
            );

            $this->expressCheckoutRepository->updateDefaultCustomerAddress(
                $guestCustomerAddress,
                $customer,
                $salesChannelContext
            );

            $this->expressCheckoutRepository->updateGuestName(
                $newAddress,
                $customer,
                $salesChannelContext
            );

            $shippingLocation = ShippingLocation::createFromAddress($guestCustomerAddress);
            $customer->setActiveBillingAddress($guestCustomerAddress);
            $customer->setActiveShippingAddress($guestCustomerAddress);
        }

        return $this->returnExpressCheckoutCartData(
            $cart,
            $token,
            $formattedHandlerIdentifier,
            $newShipping,
            $shippingLocation,
            $customer,
            $salesChannelContext
        );
    }

    /**
     * @param Cart $cart
     * @param string $token
     * @param ShippingLocation $shippingLocation
     * @param CustomerEntity|null $customer
     * @param string $formattedHandlerIdentifier
     * @param SalesChannelContext $salesChannelContext
     * @param array $newShipping
     * @param string|null $fallbackShippingMethodId Shipping method to fall back to when $newShipping names none,
     *                                              instead of the method of the given context
     *
     * @return array
     *
     * @throws ResolveShippingMethodException
     * @throws Exception
     */
    private function returnExpressCheckoutCartData(
        Cart $cart,
        string $token,
        string $formattedHandlerIdentifier,
        array $newShipping,
        ShippingLocation $shippingLocation,
        ?CustomerEntity $customer,
        SalesChannelContext $salesChannelContext,
        ?string $fallbackShippingMethodId = null
    ): array {
        // Get payment method
        $paymentMethod = $salesChannelContext->getPaymentMethod();
        if ($formattedHandlerIdentifier !== '') {
            // Express checkout payment method
            $paymentMethod = $this->paymentMethodsFilterService
                ->getPaymentMethodByFormattedHandler($formattedHandlerIdentifier, $salesChannelContext->getContext());
        }

        // Create updated context
        $updatedSalesChannelContext = $this->createContext(
            $salesChannelContext,
            $token,
            $shippingLocation,
            $paymentMethod,
            $customer
        );

        // recalculate the cart
        $cart = $this->cartService->recalculate($cart, $updatedSalesChannelContext);

        // Fetch available shipping methods
        $shippingMethods = $this->expressCheckoutRepository
            ->fetchAvailableShippingMethods($updatedSalesChannelContext, $cart);

        // Fetch shipping method
        $shippingMethod = $this->resolveShippingMethod(
            $shippingMethods,
            $newShipping,
            $fallbackShippingMethodId ?? $salesChannelContext->getShippingMethod()->getId()
        );

        $updatedSalesChannelContext = $this->withShippingMethod($updatedSalesChannelContext, $shippingMethod);

        // Recalculate the cart
        $cart = $this->cartService->recalculate($cart, $updatedSalesChannelContext);

        // Fetch available express checkout payment methods
        $filteredPaymentMethods = $this->paymentMethodsFilterService
            ->getAvailableExpressCheckoutPaymentMethods($cart, $updatedSalesChannelContext);

        return [
            'cart' => $cart,
            'shippingMethods' => $shippingMethods,
            'shippingMethod' => $shippingMethod,
            'shippingLocation' => $shippingLocation,
            'paymentMethods' => $filteredPaymentMethods,
            'updatedSalesChannelContext' => $updatedSalesChannelContext,
            'customerId' => $customer ? $customer->getId() : '',
            'isTemporaryExpressCart' => ($token !== $salesChannelContext->getToken()),
            'temporaryToken' => $token,
        ];
    }

    /**
     * Resolves the shipping method based on the provided cart and new shipping details.
     *
     * @param ShippingMethodCollection $filteredMethods
     * @param array $newShipping Optional new shipping method details.
     * @param string|null $contextShippingMethodId Shipping method currently selected in the sales channel context.
     *
     * @return ShippingMethodEntity The resolved shipping method.
     *
     * @throws ResolveShippingMethodException
     */
    private function resolveShippingMethod(
        ShippingMethodCollection $filteredMethods,
        array $newShipping,
        ?string $contextShippingMethodId = null
    ): ShippingMethodEntity {
        // Check if a specific shipping method ID is provided in the new shipping data
        $newShippingMethodId = $newShipping['id'] ?? null;

        if ($newShippingMethodId) {
            $shippingMethod = $filteredMethods->get($newShippingMethodId);
        } else {
            // Fallback to the method selected in the context (e.g. on the cart page), then to the first available one
            $shippingMethod = ($contextShippingMethodId ? $filteredMethods->get($contextShippingMethodId) : null)
                ?? $filteredMethods->first();
        }

        // If no shipping method is resolved, throw an exception
        if (!$shippingMethod) {
            throw new ResolveShippingMethodException("No shipping method found!");
        }

        return $shippingMethod;
    }

    /**
     * Creates a SalesChannelContext for the given delivery location, customer, payment and shipping method.
     *
     * Shopware resolves the tax rules, the tax state and the cash rounding of a context for its customer and delivery
     * location when the context is built, and the cart is calculated with them. The context is therefore built by
     * Shopware for the new location instead of carrying those of the given context, which are resolved for another
     * location (for a guest without an address: the default country of the sales channel).
     *
     * @param SalesChannelContext $salesChannelContext The current sales channel context.
     * @param string $token The token to be associated with the new context.
     * @param ShippingLocation $shippingLocation The delivery location. With a customer, the customer address it was
     *                                           created from is used as the active shipping address, and the
     *                                           active billing address of the customer is kept. Without an address,
     *                                           the context is built for its country and state.
     * @param PaymentMethodEntity $paymentMethod The payment method entity to set in the context.
     * @param CustomerEntity|null $customer The customer entity (optional). It must be persisted.
     * @param ShippingMethodEntity|null $shippingMethod The optional shipping method entity to set in the context.
     *
     * @return SalesChannelContext The created SalesChannelContext.
     *
     * @throws RuntimeException When Shopware does not load the given customer into the context
     */
    public function createContext(
        SalesChannelContext $salesChannelContext,
        string $token,
        ShippingLocation $shippingLocation,
        PaymentMethodEntity $paymentMethod,
        ?CustomerEntity $customer = null,
        ?ShippingMethodEntity $shippingMethod = null
    ): SalesChannelContext {
        $options = [
            SalesChannelContextService::CURRENCY_ID => $salesChannelContext->getCurrency()->getId(),
            SalesChannelContextService::LANGUAGE_ID => $salesChannelContext->getContext()->getLanguageId(),
            SalesChannelContextService::DOMAIN_ID => $salesChannelContext->getDomainId(),
            SalesChannelContextService::PAYMENT_METHOD_ID => $paymentMethod->getId(),
            SalesChannelContextService::SHIPPING_METHOD_ID =>
                ($shippingMethod ?? $salesChannelContext->getShippingMethod())->getId(),
        ];
        $address = $shippingLocation->getAddress();

        if ($customer !== null && $address !== null) {
            $options[SalesChannelContextService::CUSTOMER_ID] = $customer->getId();
            $options[SalesChannelContextService::BILLING_ADDRESS_ID] = $customer->getActiveBillingAddress()?->getId();
            $options[SalesChannelContextService::SHIPPING_ADDRESS_ID] = $address->getId();
        } else {
            // Shopware takes the location of a context with a customer from the customer's address. A location
            // without an address (the country a guest selected in the payment sheet, which is not stored as an
            // address of the guest) is therefore given as the country, and the customer is set afterwards.
            $options[SalesChannelContextService::COUNTRY_ID] = $shippingLocation->getCountry()->getId();
            $options[SalesChannelContextService::COUNTRY_STATE_ID] = $shippingLocation->getState()?->getId();
        }

        $context = $this->salesChannelContextFactory->create(
            $token,
            $salesChannelContext->getSalesChannelId(),
            array_filter($options, static fn ($value) => $value !== null)
        );

        if ($customer === null) {
            return $context;
        }

        if ($address === null) {
            $context->assign(['customer' => $customer]);
        }

        // Shopware does not load a customer that is inactive or bound to another sales channel
        if ($context->getCustomer()?->getId() !== $customer->getId()) {
            throw new RuntimeException(
                sprintf('The sales channel context could not be created for customer %s.', $customer->getId())
            );
        }

        return $context;
    }

    /**
     * Returns a copy of a context built by createContext() with another shipping method. The tax rules, the tax state
     * and the cash rounding do not depend on the shipping method, so the copy keeps those of the given context
     * instead of building a context for every shipping method that is offered.
     *
     * @param SalesChannelContext $salesChannelContext
     * @param ShippingMethodEntity $shippingMethod
     *
     * @return SalesChannelContext
     *
     * @throws RuntimeException When the shipping method cannot be set on the copy
     */
    private function withShippingMethod(
        SalesChannelContext $salesChannelContext,
        ShippingMethodEntity $shippingMethod
    ): SalesChannelContext {
        $context = clone $salesChannelContext;
        $context->assign(['shippingMethod' => $shippingMethod]);

        // Struct::assign() skips a property it cannot set without an error
        if ($context->getShippingMethod()->getId() !== $shippingMethod->getId()) {
            throw new RuntimeException('The shipping method could not be set on the sales channel context.');
        }

        return $context;
    }

    /**
     * @param SalesChannelContext $salesChannelContext
     * @param string $token
     * @param array $newAddress
     *
     * @return SalesChannelContext
     *
     * @throws ResolveCountryException
     */
    public function createCustomerAndUpdateContext(
        SalesChannelContext $salesChannelContext,
        string $token,
        array $newAddress
    ): SalesChannelContext {
        $customer = $this->expressCheckoutRepository->createGuestCustomer(
            $salesChannelContext,
            $newAddress['email'] ?? '',
            $newAddress
        );

        $guestCustomerAddress = $this->expressCheckoutRepository->createAddress(
            $newAddress,
            $customer,
            $salesChannelContext
        );

        $this->expressCheckoutRepository->updateDefaultCustomerAddress(
            $guestCustomerAddress,
            $customer,
            $salesChannelContext
        );

        $this->expressCheckoutRepository->updateGuestName(
            $newAddress,
            $customer,
            $salesChannelContext
        );

        $customer->setActiveBillingAddress($guestCustomerAddress);
        $customer->setActiveShippingAddress($guestCustomerAddress);

        return $this->createContext(
            $salesChannelContext,
            $token,
            ShippingLocation::createFromAddress($guestCustomerAddress),
            $salesChannelContext->getPaymentMethod(),
            $customer,
            $salesChannelContext->getShippingMethod()
        );
    }

    /**
     * @param array $cartData
     * @param string $currency
     *
     * @return array
     *
     * @throws Exception
     */
    private function getFormatedShippingMethods(array $cartData, string $currency): array
    {
        /** @var ShippingMethodEntity $selectedShippingMethod */
        $selectedShippingMethod = $cartData['shippingMethod'];
        /** @var Cart $cart */
        $cart = $cartData['cart'];
        /** @var SalesChannelContext $salesChannelContext */
        $salesChannelContext = $cartData['updatedSalesChannelContext'];
        $shippingMethods = $cartData['shippingMethods'];

        if (empty($shippingMethods)) {
            return [];
        }

        $availableShippingMethods = array_map(function (ShippingMethodEntity $method) use (
            $currency,
            $salesChannelContext,
            $selectedShippingMethod,
            $cart
        ) {
            $salesChannelWithCurrentShippingMethod = $this->withShippingMethod($salesChannelContext, $method);

            $cart = $this->cartService->recalculate($cart, $salesChannelWithCurrentShippingMethod);
            // Shopware adds a shipping discount as a further delivery with negative costs, so all deliveries count
            $value = $this->currencyUtil->sanitize($cart->getShippingCosts()->getTotalPrice(), $currency);

            return [
                'id' => $method->getId(),
                'label' => $method->getTranslation('name') ?? '',
                'description' => $method->getTranslation('description') ?? '',
                'value' => $value,
                'currency' => $currency,
                'selected' => $selectedShippingMethod->getId() === $method->getId(),
            ];
        }, $shippingMethods->getElements());

        return $availableShippingMethods;
    }

    private function deleteTemporaryCart(array $cartData): void
    {
        if (empty($cartData['isTemporaryExpressCart'])
            || $cartData['isTemporaryExpressCart'] !== true
            || empty($cartData['temporaryToken'])
        ) {
            return;
        }

        /** @var SalesChannelContext $context */
        $context = $cartData['updatedSalesChannelContext'];

        $temporaryContext = new SalesChannelContext(
            $context->getContext(),
            $cartData['temporaryToken'],
            null,
            $context->getSalesChannel(),
            $context->getCurrency(),
            $context->getCurrentCustomerGroup(),
            $context->getTaxRules(),
            $context->getPaymentMethod(),
            $context->getShippingMethod(),
            $context->getShippingLocation(),
            null,
            $context->getItemRounding(),
            $context->getTotalRounding(),
            $context->getLanguageInfo(),
            $context->getAreaRuleIds()
        );

        $this->cartPersister->delete($cartData['temporaryToken'], $temporaryContext);
    }

    /**
     * Persists what a context rebuilt from the token (e.g. when the PayPal express order is finalized) must carry:
     * the customer, the payment method and the shipping method the shopper was charged for. Without the shipping
     * method the rebuilt context falls back to the sales channel default, which may be blocked for the delivery
     * country.
     *
     * The customer_id column is written for the shopper's own session row only. Shopware resolves a customer's
     * session through that column and it is unique per sales channel, so the temporary express cart row must not
     * take it over, while the session row must not lose it: save() replaces the whole row.
     *
     * @param SalesChannelContext $salesChannelContext
     * @param bool $isSessionContext Whether the token of the context is the shopper's own session token
     *
     * @return void
     *
     * @throws JsonException
     */
    private function persistContext(SalesChannelContext $salesChannelContext, bool $isSessionContext): void
    {
        $customerId = $salesChannelContext->getCustomer()?->getId();
        $payload = [
            SalesChannelContextService::PAYMENT_METHOD_ID => $salesChannelContext->getPaymentMethod()->getId(),
            SalesChannelContextService::SHIPPING_METHOD_ID => $salesChannelContext->getShippingMethod()->getId(),
        ];

        if ($customerId !== null) {
            $payload[SalesChannelContextService::CUSTOMER_ID] = $customerId;
        }

        $this->contextPersister->save(
            $salesChannelContext->getToken(),
            $payload,
            $salesChannelContext->getSalesChannel()->getId(),
            $isSessionContext ? $customerId : null
        );
    }

    /**
     * @param OrderEntity $order
     * @param array $newAddress
     * @param array $newShipping
     * @param string $formattedHandlerIdentifier
     * @param CustomerEntity $customer
     * @param SalesChannelContext $salesChannelContext
     *
     * @return array
     * @throws ResolveCountryException
     * @throws ResolveShippingMethodException
     */
    private function returnExpressCartDataForExistingOrder(
        OrderEntity $order,
        array $newAddress,
        array $newShipping,
        string $formattedHandlerIdentifier,
        CustomerEntity $customer,
        SalesChannelContext $salesChannelContext
    ): array {
        $cart = $this->orderConverter->convertToCart($order, $salesChannelContext->getContext());
        $cart->setRuleIds($salesChannelContext->getRuleIds());

        $shippingLocation = $salesChannelContext->getShippingLocation();

        if ($newAddress) {
            $this->expressCheckoutRepository->resolveCountry($salesChannelContext, $newAddress);
            $address = $this->expressCheckoutRepository->updateOrderAddressAndCustomer(
                $newAddress,
                $customer,
                $order->getBillingAddressId(),
                $order->getOrderCustomer() ? $order->getOrderCustomer()->getId() : '',
                $salesChannelContext
            );

            $shippingLocation = ShippingLocation::createFromAddress($address);
        }

        return $this->returnExpressCheckoutCartData(
            $cart,
            $salesChannelContext->getToken(),
            $formattedHandlerIdentifier,
            $newShipping,
            $shippingLocation,
            $customer,
            $salesChannelContext
        );
    }
}
