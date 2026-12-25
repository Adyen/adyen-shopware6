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
 * Copyright (c) 2026 Adyen B.V.
 * This file is open source and available under the MIT license.
 * See the LICENSE file for more info.
 *
 */

namespace Adyen\Shopware\Test\Unit;

use Adyen\Shopware\Controller\StoreApi\Donate\DonateController;
use Adyen\Shopware\Controller\StoreApi\ExpressCheckout\ExpressCheckoutController;
use Adyen\Shopware\Controller\StoreApi\OrderApi\OrderApiController;
use Adyen\Shopware\Controller\StoreApi\Payment\PaymentController;
use Adyen\Shopware\Handlers\PaymentResponseHandler;
use Adyen\Shopware\Service\ClientService;
use Adyen\Shopware\Service\ExpressCheckoutService;
use Adyen\Shopware\Service\OrderAccessService;
use Adyen\Shopware\Service\PaymentRequest\PaymentRequestService;
use Adyen\Shopware\Service\PaymentReversalService;
use Adyen\Shopware\Service\PaypalPaymentService;
use Adyen\Shopware\Service\Repository\OrderRepository;
use Adyen\Shopware\Service\Repository\PaypalPaymentAttemptRepository;
use Adyen\Shopware\Service\Repository\SalesChannelRepository;
use Adyen\Shopware\Storefront\Controller\FrontendProxyController;
use Adyen\Shopware\Test\Common\AdyenTestCase;
use Adyen\Shopware\Util\ShopwarePaymentTokenValidator;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Log\NullLogger;
use Shopware\Core\Checkout\Cart\Cart;
use Shopware\Core\Checkout\Cart\SalesChannel\AbstractCartOrderRoute;
use Shopware\Core\Checkout\Cart\SalesChannel\CartOrderRouteResponse;
use Shopware\Core\Checkout\Cart\SalesChannel\CartService;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionEntity;
use Shopware\Core\Checkout\Order\OrderEntity;
use Shopware\Core\Checkout\Order\OrderException;
use Shopware\Core\Checkout\Payment\SalesChannel\AbstractHandlePaymentMethodRoute;
use Shopware\Core\Checkout\Payment\SalesChannel\HandlePaymentMethodRouteResponse;
use Shopware\Core\Framework\Validation\DataBag\RequestDataBag;
use Shopware\Core\System\NumberRange\ValueGenerator\NumberRangeValueGeneratorInterface;
use Shopware\Core\System\StateMachine\Exception\IllegalTransitionException;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Shopware\Core\System\StateMachine\Aggregation\StateMachineState\StateMachineStateEntity;
use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\Routing\RouterInterface;

/**
 * The storefront proxy routes pass the express checkout customer of the session on, so that the order checks
 * accept an order the express checkout created for a guest, and show a payment state only to the order's shopper.
 */
class FrontendProxyControllerOrderAccessTest extends AdyenTestCase
{
    private const CONTEXT_TOKEN = 'context-token-1';
    private const EXPRESS_CUSTOMER_ID = '01a2a8b2edfb71b29f68acee1d7b60c6';
    private const EXPRESS_ORDER_ID = '01a25ae8f6e173538f4b6067d9fc489d';
    private const OTHER_ORDER_ID = '01a2a8d2ddd77251a8479555c7d94d2e';
    private const TRANSACTION_ID = '01a25ae8f6de73118d9561d7dfa571a0';

    private PaymentController&MockObject $paymentController;
    private DonateController&MockObject $donateController;
    private ExpressCheckoutController&MockObject $expressCheckoutController;
    private AbstractCartOrderRoute&MockObject $cartOrderRoute;
    private OrderAccessService&MockObject $orderAccessService;
    private RouterInterface&MockObject $router;
    private AbstractHandlePaymentMethodRoute&MockObject $handlePaymentMethodRoute;
    private array $expressCustomerIds = [];
    private array $routeParameters = [];
    private RequestStack $requestStack;
    private SalesChannelContext&MockObject $context;

    protected function setUp(): void
    {
        parent::setUp();

        $this->paymentController = $this->getSimpleMock(PaymentController::class);
        $this->donateController = $this->getSimpleMock(DonateController::class);
        $this->expressCheckoutController = $this->getSimpleMock(ExpressCheckoutController::class);
        $this->cartOrderRoute = $this->getSimpleMock(AbstractCartOrderRoute::class);
        $this->orderAccessService = $this->getSimpleMock(OrderAccessService::class);
        $this->router = $this->getSimpleMock(RouterInterface::class);
        $this->handlePaymentMethodRoute = $this->getSimpleMock(AbstractHandlePaymentMethodRoute::class);
        $this->router->method('generate')->willReturnCallback(
            function (string $route, array $parameters = []): string {
                $this->routeParameters[] = $parameters;

                return 'https://shop.example.com/' . $route;
            }
        );
        $this->requestStack = new RequestStack();
        $this->context = $this->getSimpleMock(SalesChannelContext::class);
        $this->context->method('getToken')->willReturn(self::CONTEXT_TOKEN);
    }

    public function testExpressCheckoutRemembersTheOrderItCreated(): void
    {
        $order = new OrderEntity();
        $order->setId(self::EXPRESS_ORDER_ID);
        $this->expressCheckoutController->method('createCart')->willReturn([
            'cart' => new Cart('cart-token-1'),
            'updatedSalesChannelContext' => $this->context,
            'customerId' => self::EXPRESS_CUSTOMER_ID,
        ]);
        $this->cartOrderRoute->method('order')->willReturn(new CartOrderRouteResponse($order));
        $request = $this->createRequest(self::EXPRESS_ORDER_ID, null);
        $this->requestStack->push($request);

        $this->createController()->checkoutOrderExpressProduct($request, new RequestDataBag(), $this->context);

        self::assertSame(self::EXPRESS_ORDER_ID, $request->getSession()->get('adyenExpressOrderId'));
        self::assertSame(self::EXPRESS_CUSTOMER_ID, $request->getSession()->get('adyenCustomerId'));
    }

    public function testPaymentRoutesPassTheExpressCheckoutCustomerForTheExpressOrder(): void
    {
        $request = $this->createRequest(self::EXPRESS_ORDER_ID);

        $this->paymentController->expects(self::once())->method('handlePaymentDetails')
            ->with($request, $this->context, '', self::EXPRESS_CUSTOMER_ID)
            ->willReturn(new JsonResponse());
        $this->paymentController->expects(self::once())->method('handlePaymentStatus')
            ->with($request, $this->context, self::EXPRESS_CUSTOMER_ID)
            ->willReturn(new JsonResponse());
        $this->donateController->expects(self::once())->method('handleDonation')
            ->with($request, $this->context, self::EXPRESS_CUSTOMER_ID)
            ->willReturn(new JsonResponse());

        $controller = $this->createController();
        $controller->paymentDetails($request, $this->context);
        $controller->paymentStatus($request, $this->context);
        $controller->donate($request, $this->context);
    }

    public function testExpressCheckoutCustomerGivesNoAccessToAnotherOrder(): void
    {
        $request = $this->createRequest(self::OTHER_ORDER_ID);

        $this->paymentController->expects(self::once())->method('handlePaymentDetails')
            ->with($request, $this->context, '', null)
            ->willReturn(new JsonResponse());
        $this->paymentController->expects(self::once())->method('handlePaymentStatus')
            ->with($request, $this->context, null)
            ->willReturn(new JsonResponse());
        $this->donateController->expects(self::once())->method('handleDonation')
            ->with($request, $this->context, null)
            ->willReturn(new JsonResponse());

        $controller = $this->createController();
        $controller->paymentDetails($request, $this->context);
        $controller->paymentStatus($request, $this->context);
        $controller->donate($request, $this->context);
    }

    public function testHandlePaymentRefusesAnOrderOfAnotherShopper(): void
    {
        $this->orderAccessService->expects(self::exactly(2))->method('findOrder')
            ->with(self::OTHER_ORDER_ID, $this->context, [], null)
            ->willReturn(null);
        $this->expressCheckoutController->method('changeContext')->willReturn($this->context);
        $this->handlePaymentMethodRoute->expects(self::never())->method('load');

        $controller = $this->createController();
        $responses = [
            $controller->handlePayment($this->createRequest(self::OTHER_ORDER_ID), $this->context),
            $controller->handlePaymentExpressProduct($this->createRequest(self::OTHER_ORDER_ID), $this->context),
        ];

        foreach ($responses as $response) {
            self::assertSame(404, $response->getStatusCode());
        }
    }

    public function testOnlyTheExpressPaymentAcceptsTheExpressCheckoutCustomer(): void
    {
        $this->orderAccessService->expects(self::exactly(2))->method('findOrder')
            ->willReturnCallback(function (string $orderId, $context, array $associations, ?string $expressCustomerId) {
                $this->assertSame(self::EXPRESS_ORDER_ID, $orderId);
                $this->expressCustomerIds[] = $expressCustomerId;

                return new OrderEntity();
            });
        $this->expressCheckoutController->method('changeContext')->willReturn($this->context);
        $this->handlePaymentMethodRoute->expects(self::exactly(2))->method('load')
            ->willReturn(new HandlePaymentMethodRouteResponse(null));

        $controller = $this->createController();
        $responses = [
            $controller->handlePayment($this->createRequest(self::EXPRESS_ORDER_ID), $this->context),
            $controller->handlePaymentExpressProduct($this->createRequest(self::EXPRESS_ORDER_ID), $this->context),
        ];

        self::assertSame([null, self::EXPRESS_CUSTOMER_ID], $this->expressCustomerIds);
        foreach ($responses as $response) {
            self::assertSame(200, $response->getStatusCode());
        }
    }

    public function testHandlePaymentChecksTheOrderIdOfTheBodyLikeTheCoreRoute(): void
    {
        // The core route merges query and body, and the body wins.
        $request = $this->createRequest(self::OTHER_ORDER_ID);
        $request->query->set('orderId', self::EXPRESS_ORDER_ID);
        $this->orderAccessService->expects(self::once())->method('findOrder')
            ->with(self::OTHER_ORDER_ID)
            ->willReturn(null);
        $this->handlePaymentMethodRoute->expects(self::never())->method('load');

        self::assertSame(404, $this->createController()->handlePayment($request, $this->context)->getStatusCode());
    }

    public function testHandlePaymentRefusesAnOrderIdThatIsNotAString(): void
    {
        $request = $this->createRequest(self::EXPRESS_ORDER_ID);
        $request->request->set('orderId', 42);
        $this->orderAccessService->expects(self::never())->method('findOrder');
        $this->handlePaymentMethodRoute->expects(self::never())->method('load');

        self::assertSame(404, $this->createController()->handlePayment($request, $this->context)->getStatusCode());
    }

    public function testRefusedPaymentChangeIsAnsweredWithJson(): void
    {
        $this->paymentController->method('updatePaymentMethod')
            ->willThrowException(OrderException::paymentMethodNotChangeable());

        $response = $this->createController()->setPaymentMethod(
            $this->createRequest(self::EXPRESS_ORDER_ID),
            $this->context
        );

        self::assertInstanceOf(JsonResponse::class, $response);
        self::assertSame(403, $response->getStatusCode());
        self::assertFalse(json_decode((string)$response->getContent(), true)['success']);
    }

    public function testFailedPaymentChangeIsAnsweredWithJson(): void
    {
        $this->paymentController->method('updatePaymentMethod')
            ->willThrowException(new IllegalTransitionException('paid', 'cancel', []));

        $response = $this->createController()->setPaymentMethod(
            $this->createRequest(self::EXPRESS_ORDER_ID),
            $this->context
        );

        self::assertInstanceOf(JsonResponse::class, $response);
        self::assertSame(400, $response->getStatusCode());
        self::assertSame(
            ['success' => false, 'errorCode' => 'SYSTEM__ILLEGAL_STATE_TRANSITION'],
            json_decode((string)$response->getContent(), true)
        );
    }

    public function testFinalizeTransactionDoesNotShowThePaymentStateOfAnotherShoppersOrder(): void
    {
        $this->orderAccessService->expects(self::once())->method('findOrderTransaction')
            ->with(
                self::TRANSACTION_ID,
                $this->context,
                ['stateMachineState'],
                self::EXPRESS_ORDER_ID,
                self::EXPRESS_CUSTOMER_ID
            )
            ->willReturn(null);

        $response = $this->createController()->finalizeTransaction(
            $this->createFinalizeRequest(self::TRANSACTION_ID),
            $this->context
        );

        self::assertStringEndsWith('frontend.checkout.finish.page', $response->getTargetUrl());
    }

    public function testFinalizeTransactionAnswersAnInvalidTransactionIdLikeAnotherShoppersOne(): void
    {
        $this->orderAccessService->expects(self::never())->method('findOrderTransaction');

        $response = $this->createController()->finalizeTransaction(
            $this->createFinalizeRequest(null),
            $this->context
        );

        self::assertStringEndsWith('frontend.checkout.finish.page', $response->getTargetUrl());
    }

    public function testFinalizeTransactionShowsTheFailedPaymentToTheOrdersShopper(): void
    {
        $this->orderAccessService->method('findOrderTransaction')->willReturn($this->createFailedTransaction());

        $response = $this->createController()->finalizeTransaction(
            $this->createFinalizeRequest(self::TRANSACTION_ID),
            $this->context
        );

        self::assertStringEndsWith('frontend.account.edit-order.page', $response->getTargetUrl());
    }

    public function testFinalizeTransactionRedirectsToTheOrderOfTheTransaction(): void
    {
        // The order ID of the request may name another order; the transaction's own order is shown.
        $this->orderAccessService->method('findOrderTransaction')->willReturn($this->createFailedTransaction());
        $request = $this->createFinalizeRequest(self::TRANSACTION_ID);
        $request->query->set('orderId', self::OTHER_ORDER_ID);

        $this->createController()->finalizeTransaction($request, $this->context);

        self::assertSame(self::EXPRESS_ORDER_ID, end($this->routeParameters)['orderId']);
    }

    private function createRequest(string $orderId, ?string $expressOrderId = self::EXPRESS_ORDER_ID): Request
    {
        $session = new Session(new MockArraySessionStorage());
        $session->set('adyenSwContextToken', self::CONTEXT_TOKEN);
        if ($expressOrderId !== null) {
            $session->set('adyenCustomerId', self::EXPRESS_CUSTOMER_ID);
            $session->set('adyenExpressOrderId', $expressOrderId);
        }
        $request = new Request([], ['orderId' => $orderId]);
        $request->setSession($session);

        return $request;
    }

    private function createFinalizeRequest(?string $transactionId): Request
    {
        $request = $this->createRequest(self::EXPRESS_ORDER_ID);
        $request->query->set('transactionId', $transactionId);
        $request->query->set('orderId', self::EXPRESS_ORDER_ID);

        return $request;
    }

    private function createFailedTransaction(): OrderTransactionEntity
    {
        $state = new StateMachineStateEntity();
        $state->setId('state-1');
        $state->setTechnicalName('failed');
        $transaction = new OrderTransactionEntity();
        $transaction->setId(self::TRANSACTION_ID);
        $transaction->setOrderId(self::EXPRESS_ORDER_ID);
        $transaction->setStateMachineState($state);

        return $transaction;
    }

    private function createPaypalPaymentService(): PaypalPaymentService
    {
        return new PaypalPaymentService(
            $this->getSimpleMock(ClientService::class),
            $this->createMock(NumberRangeValueGeneratorInterface::class),
            $this->getSimpleMock(PaymentResponseHandler::class),
            $this->getSimpleMock(SalesChannelRepository::class),
            $this->getSimpleMock(AbstractCartOrderRoute::class),
            $this->getSimpleMock(AbstractHandlePaymentMethodRoute::class),
            $this->getSimpleMock(ExpressCheckoutService::class),
            $this->getSimpleMock(CartService::class),
            $this->getSimpleMock(RouterInterface::class),
            $this->getSimpleMock(PaymentRequestService::class),
            $this->getSimpleMock(OrderRepository::class),
            $this->getSimpleMock(PaymentReversalService::class),
            $this->getSimpleMock(PaypalPaymentAttemptRepository::class),
            new NullLogger()
        );
    }

    private function createController(): FrontendProxyController
    {
        $controller = new FrontendProxyController(
            $this->cartOrderRoute,
            $this->handlePaymentMethodRoute,
            $this->getSimpleMock(CartService::class),
            $this->router,
            $this->paymentController,
            $this->getSimpleMock(OrderApiController::class),
            $this->donateController,
            $this->expressCheckoutController,
            $this->getSimpleMock(ShopwarePaymentTokenValidator::class),
            $this->requestStack,
            $this->createPaypalPaymentService(),
            new NullLogger(),
            $this->orderAccessService
        );

        $container = new Container();
        $container->set('router', $this->router);
        $container->set('event_dispatcher', new EventDispatcher());
        $controller->setContainer($container);

        return $controller;
    }
}
