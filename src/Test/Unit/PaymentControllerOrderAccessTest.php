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

use Adyen\Shopware\Controller\StoreApi\Payment\PaymentController;
use Adyen\Shopware\Handlers\PaymentResponseHandler;
use Adyen\Shopware\Service\ConfigurationService;
use Adyen\Shopware\Service\ExpressCheckoutService;
use Adyen\Shopware\Service\OrderAccessService;
use Adyen\Shopware\Service\PaymentDetailsService;
use Adyen\Shopware\Service\PaymentMethodsService;
use Adyen\Shopware\Service\PaymentResponseService;
use Adyen\Shopware\Service\PaymentStatusService;
use Adyen\Shopware\Test\Common\AdyenTestCase;
use Adyen\Shopware\Util\CheckoutStateDataValidator;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Log\NullLogger;
use Shopware\Core\Checkout\Customer\CustomerEntity;
use Shopware\Core\Checkout\Order\OrderEntity;
use Shopware\Core\Checkout\Order\SalesChannel\AbstractSetPaymentOrderRoute;
use Shopware\Core\Checkout\Order\SalesChannel\SetPaymentOrderRouteResponse;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Exception\EntityNotFoundException;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Shopware\Core\System\StateMachine\StateMachineRegistry;
use Symfony\Component\HttpFoundation\Request;

/**
 * The shopper routes of PaymentController work only on an order of the shopper of the request.
 */
class PaymentControllerOrderAccessTest extends AdyenTestCase
{
    private const ORDER_ID = '01a25ae8f6e173538f4b6067d9fc489d';
    private const PAYMENT_METHOD_ID = '01a1634898bc73bea4aa2f5db6c75383';

    private MockObject $orderAccessService;
    private MockObject $paymentResponseService;
    private MockObject $paymentStatusService;
    private MockObject $paymentDetailsService;
    private MockObject $expressCheckoutService;
    private MockObject $setPaymentOrderRoute;
    private MockObject $context;

    protected function setUp(): void
    {
        parent::setUp();

        $this->orderAccessService = $this->getSimpleMock(OrderAccessService::class);
        $this->paymentResponseService = $this->getSimpleMock(PaymentResponseService::class);
        $this->paymentStatusService = $this->getSimpleMock(PaymentStatusService::class);
        $this->paymentDetailsService = $this->getSimpleMock(PaymentDetailsService::class);
        $this->expressCheckoutService = $this->getSimpleMock(ExpressCheckoutService::class);
        $this->setPaymentOrderRoute = $this->getSimpleMock(AbstractSetPaymentOrderRoute::class);
        $this->context = $this->getSimpleMock(SalesChannelContext::class);
        $this->context->method('getContext')->willReturn(Context::createDefaultContext());
        $this->context->method('getSalesChannelId')->willReturn('sales-channel-1');
    }

    public function testPaymentDetailsOfAnotherShoppersOrderAreNotFoundAndChangeNothing(): void
    {
        $this->orderAccessService->method('findOrder')->willReturn(null);
        $this->paymentResponseService->expects(self::never())->method('getWithOrder');
        $this->expressCheckoutService->expects(self::never())->method('updateShopOrder');
        $this->paymentDetailsService->expects(self::never())->method('getPaymentDetails');

        $request = new Request([], [
            'orderId' => self::ORDER_ID,
            'stateData' => json_encode(['details' => ['redirectResult' => 'result']]),
            'newAddress' => ['street' => 'Evil Street 1'],
        ]);

        $response = $this->createController()->postPaymentDetails($request, $this->context);

        self::assertSame(404, $response->getStatusCode());
    }

    public function testPaymentDetailsAcceptTheExpressCheckoutCustomerOfTheSession(): void
    {
        $this->orderAccessService->expects(self::once())->method('findOrder')
            ->with(self::ORDER_ID, $this->context, [], 'express-customer-1')
            ->willReturn(null);

        $this->createController()->handlePaymentDetails(
            new Request([], ['orderId' => self::ORDER_ID]),
            $this->context,
            '',
            'express-customer-1'
        );
    }

    public function testPaymentDetailsAndStatusUseTheOrderOfTheShopper(): void
    {
        $order = new OrderEntity();
        $order->setId(self::ORDER_ID);
        $this->orderAccessService->method('findOrder')->willReturn($order);
        // The payment response is searched in the order of the shopper, not by the order ID of the request.
        $this->paymentResponseService->expects(self::once())->method('getWithOrder')
            ->with($order)
            ->willReturn(null);
        $this->paymentStatusService->expects(self::once())->method('getWithOrder')
            ->with($order, $this->context)
            ->willReturn(['isFinal' => false]);

        $controller = $this->createController();
        $details = $controller->postPaymentDetails(new Request([], ['orderId' => self::ORDER_ID]), $this->context);
        $status = $controller->getPaymentStatus(new Request([], ['orderId' => self::ORDER_ID]), $this->context);

        self::assertSame(404, $details->getStatusCode());
        self::assertSame(['isFinal' => false], json_decode((string)$status->getContent(), true));
    }

    public function testPaymentStatusOfAnotherShoppersOrderIsNotFound(): void
    {
        $this->orderAccessService->method('findOrder')->willReturn(null);
        $this->paymentStatusService->expects(self::never())->method('getWithOrder');

        $response = $this->createController()->getPaymentStatus(
            new Request([], ['orderId' => self::ORDER_ID]),
            $this->context
        );

        self::assertSame(404, $response->getStatusCode());
        self::assertSame(['isFinal' => true], json_decode((string)$response->getContent(), true));
    }

    public function testPaymentMethodOfAnotherShoppersOrderIsNotChanged(): void
    {
        $this->context->method('getCustomer')->willReturn($this->createCustomer());
        $this->orderAccessService->method('findOrder')->willReturn(null);
        $this->setPaymentOrderRoute->expects(self::never())->method('setPayment');

        // The answer of the core route of Shopware 6.4 and 6.5 for a missing order.
        $this->expectExceptionObject(new EntityNotFoundException('order', self::ORDER_ID));

        $this->createController()->updatePaymentMethod($this->createSetPaymentRequest(), $this->context);
    }

    public function testPaymentMethodIsNotChangedWithoutACustomerInTheContext(): void
    {
        $this->context->method('getCustomer')->willReturn(null);
        $this->orderAccessService->method('findOrder')->willReturn(new OrderEntity());
        $this->setPaymentOrderRoute->expects(self::never())->method('setPayment');

        // The answer of the core route of Shopware 6.4 and 6.5 for a missing order.
        $this->expectExceptionObject(new EntityNotFoundException('order', self::ORDER_ID));

        $this->createController()->updatePaymentMethod($this->createSetPaymentRequest(), $this->context);
    }

    public function testPaymentMethodOfTheShoppersOrderIsChangedByTheCoreRoute(): void
    {
        $request = $this->createSetPaymentRequest();
        $coreResponse = new SetPaymentOrderRouteResponse();
        $this->context->method('getCustomer')->willReturn($this->createCustomer());
        $this->orderAccessService->expects(self::once())->method('findOrder')
            ->with(self::ORDER_ID, $this->context)
            ->willReturn(new OrderEntity());
        $this->setPaymentOrderRoute->expects(self::once())->method('setPayment')
            ->with($request, $this->context)
            ->willReturn($coreResponse);

        self::assertSame($coreResponse, $this->createController()->updatePaymentMethod($request, $this->context));
    }

    private function createCustomer(): CustomerEntity
    {
        $customer = new CustomerEntity();
        $customer->setId('customer-1');

        return $customer;
    }

    private function createSetPaymentRequest(): Request
    {
        return new Request([], ['orderId' => self::ORDER_ID, 'paymentMethodId' => self::PAYMENT_METHOD_ID]);
    }

    private function createController(): PaymentController
    {
        return new PaymentController(
            $this->getSimpleMock(PaymentMethodsService::class),
            $this->paymentDetailsService,
            new CheckoutStateDataValidator(),
            $this->paymentStatusService,
            $this->getSimpleMock(PaymentResponseHandler::class),
            $this->paymentResponseService,
            $this->getSimpleMock(StateMachineRegistry::class),
            $this->getSimpleMock(EntityRepository::class),
            $this->getSimpleMock(ConfigurationService::class),
            $this->expressCheckoutService,
            $this->orderAccessService,
            $this->setPaymentOrderRoute,
            new NullLogger()
        );
    }
}
