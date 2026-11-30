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

namespace Adyen\Shopware\Storefront\Controller;

use Adyen\AdyenException;
use Adyen\Shopware\Controller\StoreApi\Donate\DonateController;
use Adyen\Shopware\Controller\StoreApi\ExpressCheckout\ExpressCheckoutController;
use Adyen\Shopware\Controller\StoreApi\OrderApi\OrderApiController;
use Adyen\Shopware\Controller\StoreApi\Payment\PaymentController;
use Adyen\Shopware\Exception\IncompleteExpressCheckoutCustomerDataException;
use Adyen\Shopware\Exception\MissingExpressCheckoutCustomerDataException;
use Adyen\Shopware\Exception\PaymentReversedException;
use Adyen\Shopware\Exception\ResolveCountryException;
use Adyen\Shopware\Exception\ResolveShippingMethodException;
use Adyen\Shopware\Exception\ValidationException;
use Adyen\Shopware\Service\AdyenPaymentService;
use Adyen\Shopware\Service\PaypalPaymentService;
use Adyen\Shopware\Util\ShopwarePaymentTokenValidator;
use Error;
use Exception;
use Psr\Log\LoggerInterface;
use Shopware\Core\Checkout\Cart\Exception\InvalidCartException;
use Shopware\Core\Checkout\Cart\SalesChannel\AbstractCartOrderRoute;
use Shopware\Core\Checkout\Cart\SalesChannel\CartService;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionStates;
use Shopware\Core\Checkout\Order\Exception\EmptyCartException;
use Shopware\Core\Checkout\Payment\SalesChannel\AbstractHandlePaymentMethodRoute;
use Shopware\Core\Checkout\Payment\SalesChannel\HandlePaymentMethodRouteResponse;
use Shopware\Core\Framework\Validation\DataBag\RequestDataBag;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Shopware\Storefront\Controller\StorefrontController;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpKernel\Exception\UnauthorizedHttpException;
use Symfony\Component\Routing\Annotation\Route;
use OpenApi\Annotations as OA;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Routing\RouterInterface;
use Throwable;

/**
 * @Route(defaults={"_routeScope"={"storefront"}})
 */
class FrontendProxyController extends StorefrontController
{
    /**
     * @var AbstractCartOrderRoute
     */
    private AbstractCartOrderRoute $cartOrderRoute;

    /**
     * @var CartService
     */
    private CartService $cartService;

    /**
     * @var AbstractHandlePaymentMethodRoute
     */
    private AbstractHandlePaymentMethodRoute $handlePaymentMethodRoute;

    /**
     * @var RouterInterface
     */
    private RouterInterface $router;

    /**
     * @var PaymentController
     */
    private PaymentController $paymentController;

    /**
     * @var OrderApiController
     */
    private OrderApiController $orderApiController;

    /**
     * @var DonateController
     */
    private DonateController $donateController;

    /**
     * @var ExpressCheckoutController
     */
    private ExpressCheckoutController $expressCheckoutController;

    /**
     * @var ShopwarePaymentTokenValidator
     */
    private ShopwarePaymentTokenValidator $paymentTokenValidator;

    /**
     * @var AdyenPaymentService
     */
    private AdyenPaymentService $adyenPaymentService;

    /**
     * @var RequestStack $requestStack
     */
    private RequestStack $requestStack;

    /**
     * @var PaypalPaymentService $paypalPaymentService
     */
    private PaypalPaymentService $paypalPaymentService;

    /**
     * @var LoggerInterface $logger
     */
    private LoggerInterface $logger;

    /**
     * @param AbstractCartOrderRoute $cartOrderRoute
     * @param AbstractHandlePaymentMethodRoute $handlePaymentMethodRoute
     * @param CartService $cartService
     * @param RouterInterface $router
     * @param PaymentController $paymentController
     * @param OrderApiController $orderApiController
     * @param DonateController $donateController
     * @param ExpressCheckoutController $expressCheckoutController
     * @param ShopwarePaymentTokenValidator $paymentTokenValidator
     * @param AdyenPaymentService $adyenPaymentService
     * @param RequestStack $requestStack
     * @param PaypalPaymentService $paypalPaymentService
     * @param LoggerInterface $logger
     */
    public function __construct(//NOSONAR
        AbstractCartOrderRoute $cartOrderRoute,//NOSONAR
        AbstractHandlePaymentMethodRoute $handlePaymentMethodRoute,//NOSONAR
        CartService $cartService,//NOSONAR
        RouterInterface $router,//NOSONAR
        PaymentController $paymentController,//NOSONAR
        OrderApiController $orderApiController,//NOSONAR
        DonateController $donateController,//NOSONAR
        ExpressCheckoutController $expressCheckoutController,
        ShopwarePaymentTokenValidator $paymentTokenValidator,//NOSONAR
        AdyenPaymentService $adyenPaymentService,//NOSONAR
        RequestStack $requestStack,//NOSONAR
        PaypalPaymentService $paypalPaymentService,//NOSONAR
        LoggerInterface $logger//NOSONAR
    ) {//NOSONAR
        $this->cartOrderRoute = $cartOrderRoute;
        $this->cartService = $cartService;
        $this->handlePaymentMethodRoute = $handlePaymentMethodRoute;
        $this->router = $router;
        $this->paymentController = $paymentController;
        $this->orderApiController = $orderApiController;
        $this->donateController = $donateController;
        $this->expressCheckoutController = $expressCheckoutController;
        $this->paymentTokenValidator = $paymentTokenValidator;
        $this->adyenPaymentService = $adyenPaymentService;
        $this->requestStack = $requestStack;
        $this->paypalPaymentService = $paypalPaymentService;
        $this->logger = $logger;
    }

    /**
     * @Route(
     *     "/adyen/proxy-checkout-order",
     *     name="payment.adyen.proxy-checkout-order",
     *     defaults={"XmlHttpRequest"=true, "csrf_protected": false},
     *     methods={"POST"}
     * )
     */
    public function checkoutOrder(
        Request $request,
        RequestDataBag $data,
        SalesChannelContext $salesChannelContext
    ): JsonResponse {
        if ($salesChannelContext->getToken() !== $request->getSession()->get('adyenSwContextToken')) {
            return new JsonResponse(null, 401);
        }

        $cart = $this->cartService->getCart($salesChannelContext->getToken(), $salesChannelContext);
        try {
            $order = $this->cartOrderRoute->order($cart, $salesChannelContext, $data)->getOrder();

            return new JsonResponse(['id' => $order->getId()]);
        } catch (InvalidCartException|Error|EmptyCartException $exception) {
            $this->addCartErrors(
                $this->cartService->getCart($salesChannelContext->getToken(), $salesChannelContext)
            );

            return new JsonResponse(
                [
                    'url' => $this->generateUrl(
                        'frontend.checkout.cart.page',
                        [],
                        UrlGeneratorInterface::ABSOLUTE_URL
                    )
                ],
                400
            );
        }
    }

    /**
     * @Route(
     *     "/adyen/proxy-handle-payment",
     *     name="payment.adyen.proxy-handle-payment",
     *     defaults={"XmlHttpRequest"=true, "csrf_protected": false},
     *     methods={"POST"}
     * )
     */
    public function handlePayment(Request $request, SalesChannelContext $salesChannelContext): JsonResponse
    {
        if ($salesChannelContext->getToken() !== $request->getSession()->get('adyenSwContextToken')) {
            return new JsonResponse(null, 401);
        }

        $errorUrl = $this->overridePaymentReturnUrls($request);

        $routeResponse = $this->handlePaymentMethodRoute->load($request, $salesChannelContext);

        return $this->buildHandlePaymentResponse($routeResponse, $errorUrl);
    }

    /**
     * @Route(
     *     "/adyen/proxy-checkout-order-express-product",
     *     name="payment.adyen.proxy-checkout-order-express-product",
     *     defaults={"XmlHttpRequest"=true, "csrf_protected": false},
     *     methods={"POST"}
     * )
     */
    public function checkoutOrderExpressProduct(
        Request $request,
        RequestDataBag $data,
        SalesChannelContext $salesChannelContext
    ): JsonResponse {
        try {
            if ($salesChannelContext->getToken() !== $request->getSession()->get('adyenSwContextToken')) {
                return new JsonResponse(null, 401);
            }

            $cartData = $this->expressCheckoutController->createCart(
                $data,
                $salesChannelContext
            );
            $cart = $cartData['cart'];
            $updatedSalesChannelContext = $cartData['updatedSalesChannelContext'];
            $order = $this->cartOrderRoute->order($cart, $updatedSalesChannelContext, $data)->getOrder();
            $this->requestStack->getSession()->set('adyenCustomerId', $cartData['customerId']);
            $this->requestStack->getSession()->set(
                'adyenFormattedHandlerIdentifier',
                $data->get('formattedHandlerIdentifier') ?? ''
            );

            return new JsonResponse(['id' => $order->getId()]);
        } catch (MissingExpressCheckoutCustomerDataException
            | IncompleteExpressCheckoutCustomerDataException $exception
        ) {
            // Missing data: the page was rendered for a logged-in customer whose session is lost since, so the
            // payment sheet did not ask for the shopper data. The reloaded page is rendered for a guest, whose sheet
            // asks for it. Incomplete data: the shopper is shown which data to complete.
            $this->logger->info('Express checkout order is not created. Reason: ' . $exception->getMessage());
            $this->addFlash(
                self::DANGER,
                $this->trans(
                    $exception instanceof MissingExpressCheckoutCustomerDataException ?
                        'adyen.expressCheckoutSessionExpired' :
                        'adyen.expressCheckoutCustomerDataIncomplete'
                )
            );

            return new JsonResponse(['reload' => true], 400);
        } catch (InvalidCartException|EmptyCartException|Error|Exception $exception) {
            $this->addCartErrors(
                $this->cartService->getCart($salesChannelContext->getToken(), $salesChannelContext)
            );

            return new JsonResponse(
                [
                    'url' => $this->generateUrl(
                        'frontend.checkout.cart.page',
                        [],
                        UrlGeneratorInterface::ABSOLUTE_URL
                    )
                ],
                400
            );
        }
    }

    /**
     * @Route(
     *     "/adyen/proxy-handle-payment-express-product",
     *     name="payment.adyen.proxy-handle-payment-express-product",
     *     defaults={"XmlHttpRequest"=true, "csrf_protected": false},
     *     methods={"POST"}
     * )
     */
    public function handlePaymentExpressProduct(
        Request $request,
        SalesChannelContext $salesChannelContext
    ): JsonResponse {
        if ($salesChannelContext->getToken() !== $request->getSession()->get('adyenSwContextToken')) {
            return new JsonResponse(null, 401);
        }

        $customer = $salesChannelContext->getCustomer();

        if ($customer === null || $customer->getGuest()) {
            $customerId = $request->getSession()->get('adyenCustomerId');

            if ($customerId === null) {
                throw new UnauthorizedHttpException('Unauthorized.');
            }

            $salesChannelContext = $this->expressCheckoutController->changeContext($customerId, $salesChannelContext);
        }

        $errorUrl = $this->overridePaymentReturnUrls($request);

        $routeResponse = $this->handlePaymentMethodRoute->load($request, $salesChannelContext);

        return $this->buildHandlePaymentResponse($routeResponse, $errorUrl);
    }

    /**
     * @Route(
     *     "/adyen/proxy-finalize-transaction",
     *     name="payment.adyen.proxy-finalize-transaction",
     *     defaults={"XmlHttpRequest"=true, "csrf_protected": false},
     *     methods={"GET"}
     * )
     */
    public function finalizeTransaction(Request $request, SalesChannelContext $salesChannelContext): RedirectResponse
    {
        $paymentToken = $request->get('_sw_payment_token');
        if ($this->paymentTokenValidator->validateToken($paymentToken)) {
            return $this->redirectToRoute(
                'payment.finalize.transaction',
                $request->query->all(),
            );
        }

        $transactionId = $request->get('transactionId');
        $orderId = $request->get('orderId') ?? '';
        $transaction = $this->adyenPaymentService->getPaymentTransactionStruct($transactionId, $salesChannelContext);
        $transactionState = $transaction->getOrderTransaction()->getStateMachineState();
        $transactionStateTechnicalName = $transactionState ?
            $transactionState->getTechnicalName() : OrderTransactionStates::STATE_FAILED;

        if ($transactionStateTechnicalName === OrderTransactionStates::STATE_FAILED ||
            $transactionStateTechnicalName === OrderTransactionStates::STATE_CANCELLED) {
            return $this->redirectToRoute(
                'frontend.account.edit-order.page',
                [
                    'orderId' => $orderId,
                    'error-code' => 'CHECKOUT__UNKNOWN_ERROR',
                ]
            );
        }

        return $this->redirectToRoute(
            'frontend.checkout.finish.page',
            ['orderId' => $orderId]
        );
    }

    /**
     * @deprecated This method is deprecated and will be removed in future versions.
     * @Route(
     *     "/adyen/proxy-payment-methods",
     *     name="payment.adyen.proxy-payment-methods",
     *     defaults={"XmlHttpRequest"=true, "csrf_protected": false},
     *     methods={"GET"}
     * )
     */
    public function paymentMethods(Request $request, SalesChannelContext $context): JsonResponse
    {
        if ($context->getToken() !== $request->getSession()->get('adyenSwContextToken')) {
            return new JsonResponse(null, 401);
        }

        return $this->paymentController->getPaymentMethods($context);
    }

    /**
     * @Route(
     *     "/adyen/proxy-payment-status",
     *     name="payment.adyen.proxy-payment-status",
     *     defaults={"XmlHttpRequest"=true, "csrf_protected": false},
     *     methods={"POST"}
     * )
     */
    public function paymentStatus(Request $request, SalesChannelContext $context): JsonResponse
    {
        if ($context->getToken() !== $request->getSession()->get('adyenSwContextToken')) {
            return new JsonResponse(null, 401);
        }

        return $this->paymentController->getPaymentStatus($request, $context);
    }

    /**
     * @Route(
     *     "/adyen/proxy-payment-details",
     *     name="payment.adyen.proxy-payment-details",
     *     defaults={"XmlHttpRequest"=true, "csrf_protected": false},
     *     methods={"POST"}
     * )
     * @throws \JsonException
     */
    public function paymentDetails(Request $request, SalesChannelContext $context): JsonResponse
    {
        if ($context->getToken() !== $request->getSession()->get('adyenSwContextToken')) {
            return new JsonResponse(null, 401);
        }

        $formattedHandler = $request->getSession()->get('adyenFormattedHandlerIdentifier') ?? '';

        return $this->paymentController->postPaymentDetails($request, $context, $formattedHandler);
    }

    /**
     * @Route(
     *    "/adyen/proxy-set-payment",
     *    name="payment.adyen.proxy-set-payment",
     *    defaults={"XmlHttpRequest"=true, "csrf_protected": false},
     *    methods={"POST"}
     * )
     */
    public function setPaymentMethod(Request $request, SalesChannelContext $context)
    {
        if ($context->getToken() !== $request->getSession()->get('adyenSwContextToken')) {
            return new JsonResponse(null, 401);
        }

        return $this->paymentController->updatePaymentMethod($request, $context);
    }

    /**
     * @Route(
     *    "/adyen/proxy-check-balance",
     *    name="payment.adyen.proxy-check-balance",
     *    defaults={"XmlHttpRequest"=true, "csrf_protected": false},
     *    methods={"POST"}
     * )
     */
    public function checkBalance(Request $request, SalesChannelContext $context): JsonResponse
    {
        if ($context->getToken() !== $request->getSession()->get('adyenSwContextToken')) {
            return new JsonResponse(null, 401);
        }

        return $this->orderApiController->getPaymentMethodsBalance($context, $request);
    }

    /**
     * @Route(
     *     "/adyen/proxy-store-giftcard-state-data",
     *     name="payment.adyen.proxy-store-giftcard-state-data",
     *     defaults={"XmlHttpRequest"=true, "csrf_protected": false},
     *     methods={"POST"}
     * )
     *
     * @throws ValidationException
     * @throws AdyenException
     */
    public function storeGiftcardStateData(Request $request, SalesChannelContext $context): JsonResponse
    {
        if ($context->getToken() !== $request->getSession()->get('adyenSwContextToken')) {
            return new JsonResponse(null, 401);
        }

        return $this->orderApiController->giftcardStateData($context, $request);
    }

    /**
     * @Route(
     *     "/adyen/proxy-remove-giftcard-state-data",
     *     name="payment.adyen.proxy-remove-giftcard-state-data",
     *     defaults={"XmlHttpRequest"=true, "csrf_protected": false},
     *     methods={"POST"}
     * )
     */
    public function removeGiftcardStateData(Request $request, SalesChannelContext $context): JsonResponse
    {
        if ($context->getToken() !== $request->getSession()->get('adyenSwContextToken')) {
            return new JsonResponse(null, 401);
        }

        return $this->orderApiController->deleteGiftCardStateData($context, $request);
    }

    /**
     * @Route(
     *     "/adyen/proxy-fetch-redeemed-giftcards",
     *     name="payment.adyen.proxy-fetch-redeemed-giftcards",
     *     defaults={"XmlHttpRequest"=true, "csrf_protected": false},
     *     methods={"GET"}
     * )
     *
     */
    public function fetchRedeemedGiftcards(Request $request, SalesChannelContext $context): JsonResponse
    {
        if ($context->getToken() !== $request->getSession()->get('adyenSwContextToken')) {
            return new JsonResponse(null, 401);
        }

        return $this->orderApiController->fetchRedeemedGiftcards($context);
    }

    /**
     * @Route(
     *     "/adyen/proxy-donate",
     *     name="payment.adyen.proxy-donate",
     *     defaults={"XmlHttpRequest"=true, "csrf_protected": false},
     *     methods={"POST"}
     * )
     */
    public function donate(Request $request, SalesChannelContext $context): JsonResponse
    {
        if ($context->getToken() !== $request->getSession()->get('adyenSwContextToken')) {
            return new JsonResponse(null, 401);
        }

        return $this->donateController->donate($request, $context);
    }

    /**
     * @Route(
     *     "/adyen/proxy-express-checkout-config",
     *     name="payment.adyen.proxy-express-checkout-config",
     *     defaults={"XmlHttpRequest"=true, "csrf_protected": false},
     *     methods={"POST"}
     * )
     */
    public function getExpressCheckoutConfiguration(
        Request $request,
        SalesChannelContext $salesChannelContext
    ): JsonResponse {
        if ($salesChannelContext->getToken() !== $request->getSession()->get('adyenSwContextToken')) {
            return new JsonResponse(null, 401);
        }

        return $this->expressCheckoutController->getExpressCheckoutConfig($request, $salesChannelContext);
    }

    /**
     * @Route(
     *     "/adyen/proxy-express-checkout-update-paypal-order",
     *     name="payment.adyen.proxy-express-checkout-update-paypal-order",
     *     defaults={"XmlHttpRequest"=true, "csrf_protected": false},
     *     methods={"POST"}
     * )
     * @throws \JsonException
     */
    public function payPalUpdateOrder(
        Request $request,
        SalesChannelContext $salesChannelContext
    ): JsonResponse {
        if ($salesChannelContext->getToken() !== $request->getSession()->get('adyenSwContextToken')) {
            return new JsonResponse(null, 401);
        }

        $cartToken = $this->getCartTokenFromSession($request);

        return $this->expressCheckoutController->updatePayPalOrder($request, $salesChannelContext, $cartToken);
    }

    /**
     * @Route(
     *      "/adyen/proxy-paypal-order",
     *      name="payment.adyen.proxy-paypal-order",
     *      defaults={"XmlHttpRequest"=true, "csrf_protected": false},
     *      methods={"POST"}
     *  )
     *
     * @param Request $request
     * @param SalesChannelContext $context
     *
     * @return JsonResponse
     *
     * @throws AdyenException
     */

    public function paypalOrder(Request $request, SalesChannelContext $context): JsonResponse
    {
        if ($context->getToken() !== $request->getSession()->get('adyenSwContextToken')) {
            return new JsonResponse(null, 401);
        }

        $cart = $this->cartService->getCart($context->getToken(), $context);
        $stateData = $request->get('stateData') ?? [];

        try {
            return new JsonResponse(
                $this->paypalPaymentService->createPayPalPaymentRequest(
                    $cart,
                    $context,
                    json_decode($stateData, true)
                )
            );
        } catch (ValidationException $exception) {
            $this->logger->error('Error during creating PayPal order. Reason: ' . $exception->getMessage());

            return new JsonResponse(null, 400);
        }
    }

    /**
     * @Route(
     *      "/adyen/proxy-finalize-paypal-order",
     *      name="payment.adyen.proxy-paypal-order-finalize",
     *      defaults={"XmlHttpRequest"=true, "csrf_protected": false},
     *      methods={"POST"}
     *  )
     *
     * @param Request $request
     * @param RequestDataBag $dataBag
     * @param SalesChannelContext $context
     *
     * @return JsonResponse
     */
    public function finalizePaypalOrder(
        Request $request,
        RequestDataBag $dataBag,
        SalesChannelContext $context
    ): JsonResponse {
        if ($context->getToken() !== $request->getSession()->get('adyenSwContextToken')) {
            return new JsonResponse(null, 401);
        }

        $cart = $this->cartService->getCart($context->getToken(), $context);
        $stateData = $request->get('stateData') ?? '';

        try {
            $orderId = $this->paypalPaymentService->finalizePaypalPayment(
                $context,
                $cart,
                $request,
                $dataBag,
                json_decode($stateData, true)
            );

            return new JsonResponse([
                'redirectUrl' => $this->router->generate(
                    'frontend.checkout.finish.page',
                    ['orderId' => $orderId],
                    UrlGeneratorInterface::ABSOLUTE_URL
                )
            ]);
        } catch (Throwable $exception) {
            $this->logger->error('Error during finalizing PayPal order. Reason: ' . $exception->getMessage());

            return $this->buildPaypalFinalizeErrorResponse($context->getToken(), $context, $exception);
        }
    }

    /**
     * @Route(
     *      "/adyen/proxy-paypal-express-order",
     *      name="payment.adyen.proxy-paypal-express-order",
     *       defaults={"XmlHttpRequest"=true, "csrf_protected": false},
     *       methods={"POST"}
     *  )
     *
     * @param Request $request
     * @param RequestDataBag $data
     * @param SalesChannelContext $context
     *
     * @return JsonResponse
     *
     * @throws AdyenException
     * @throws ResolveCountryException
     * @throws ResolveShippingMethodException
     */
    public function paypalExpressCheckoutOrder(
        Request $request,
        RequestDataBag $data,
        SalesChannelContext $context
    ): JsonResponse {
        if ($context->getToken() !== $request->getSession()->get('adyenSwContextToken')) {
            return new JsonResponse(null, 401);
        }

        $cartData = $this->expressCheckoutController->createCartForPayPalExpressCheckout(
            $data,
            $context
        );

        $cart = $cartData['cart'];
        /** @var  SalesChannelContext $updatedSalesChannelContext */
        $updatedSalesChannelContext = $cartData['updatedSalesChannelContext'];
        $stateData = $request->get('stateData') ?? '';
        $this->requestStack->getSession()->set('adyenCartToken', $cart->getToken());

        return new JsonResponse(
            $this->paypalPaymentService->createPayPalExpressPaymentRequest(
                $cartData,
                $context,
                $updatedSalesChannelContext,
                json_decode($stateData, true)
            )
        );
    }

    /**
     * @Route(
     *       "/adyen/proxy-paypal-express-order-finalize",
     *       name="payment.adyen.proxy-paypal-express-order-finalize",
     *        defaults={"XmlHttpRequest"=true, "csrf_protected": false},
     *        methods={"POST"}
     *   )
     *
     * @param Request $request
     * @param RequestDataBag $dataBag
     * @param SalesChannelContext $context
     *
     * @return JsonResponse
     */
    public function finalizePaypalExpressOrder(
        Request $request,
        RequestDataBag $dataBag,
        SalesChannelContext $context
    ): JsonResponse {
        if ($context->getToken() !== $request->getSession()->get('adyenSwContextToken')) {
            return new JsonResponse(null, 401);
        }

        $cartToken = $this->getCartTokenFromSession($request);
        $stateData = $request->get('stateData') ?? [];
        $newAddress = $request->get('newAddress') ?? [];

        try {
            $orderId = $this->paypalPaymentService->finalizeExpressPaypalPayment(
                $cartToken,
                $context,
                $request,
                $dataBag,
                json_decode($stateData, true),
                $newAddress
            );

            return new JsonResponse([
                'redirectUrl' => $this->router->generate(
                    'frontend.checkout.finish.page',
                    ['orderId' => $orderId],
                    UrlGeneratorInterface::ABSOLUTE_URL
                )
            ]);
        } catch (Throwable $exception) {
            $this->logger->error(
                'Error during finalizing PayPal express order. Reason: ' . $exception->getMessage()
            );

            return $this->buildPaypalFinalizeErrorResponse($cartToken, $context, $exception);
        }
    }

    /**
     * Sends the shopper back to the cart with the Shopware cart errors that prevented the order, the same way
     * checkoutOrder() does. The shopper is told about the reversal only when it actually happened.
     *
     * @param string $cartToken
     * @param SalesChannelContext $context
     * @param Throwable $exception
     *
     * @return JsonResponse
     */
    private function buildPaypalFinalizeErrorResponse(
        string $cartToken,
        SalesChannelContext $context,
        Throwable $exception
    ): JsonResponse {
        try {
            $this->addCartErrors($this->cartService->getCart($cartToken, $context));
        } catch (Throwable $cartException) {
            $this->logger->warning(
                'Could not load cart errors after PayPal finalize failure. Reason: ' . $cartException->getMessage()
            );
        }

        $this->addFlash(
            self::DANGER,
            $this->trans(
                $exception instanceof PaymentReversedException ?
                    'adyen.paypalPaymentReversed' :
                    'adyen.paypalOrderNotCompleted'
            )
        );

        return new JsonResponse(
            [
                'url' => $this->generateUrl(
                    'frontend.checkout.cart.page',
                    [],
                    UrlGeneratorInterface::ABSOLUTE_URL
                )
            ],
            400
        );
    }

    /**
     * @param Request $request
     *
     * @return string
     */
    private function getCartTokenFromSession(Request $request): string
    {
        $cartToken = $request->getSession()->get('adyenCartToken');

        if ($cartToken === null) {
            throw new UnauthorizedHttpException('Unauthorized.');
        }

        return $cartToken;
    }

    /**
     * Replaces any client-supplied finishUrl/errorUrl on the request with values
     * generated server-side from the orderId.
     *
     * @return string the server-built errorUrl, used to detect failure responses
     */
    private function overridePaymentReturnUrls(Request $request): string
    {
        $orderId = (string) ($request->request->get('orderId') ?? $request->query->get('orderId') ?? '');

        $finishUrl = $this->router->generate(
            'frontend.checkout.finish.page',
            ['orderId' => $orderId],
            UrlGeneratorInterface::ABSOLUTE_URL
        );
        $errorUrl = $this->router->generate(
            'frontend.checkout.finish.page',
            [
                'orderId' => $orderId,
                'changedPayment' => false,
                'paymentFailed' => true,
            ],
            UrlGeneratorInterface::ABSOLUTE_URL
        );

        $request->request->set('finishUrl', $finishUrl);
        $request->request->set('errorUrl', $errorUrl);
        $request->query->remove('finishUrl');
        $request->query->remove('errorUrl');

        return $errorUrl;
    }

    /**
     * Wraps the core route response and adds an explicit paymentFailed flag,
     * so the storefront JS does not need to compare URLs to detect failure.
     */
    private function buildHandlePaymentResponse(
        HandlePaymentMethodRouteResponse $routeResponse,
        string $errorUrl
    ): JsonResponse {
        $redirect = $routeResponse->getRedirectResponse();
        $redirectUrl = $redirect ? $redirect->getTargetUrl() : null;
        $paymentFailed = $redirectUrl !== null && str_starts_with($redirectUrl, $errorUrl);

        return new JsonResponse([
            'redirectUrl' => $redirectUrl,
            'paymentFailed' => $paymentFailed,
        ]);
    }
}
