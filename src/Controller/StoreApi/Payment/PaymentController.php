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
 * Copyright (c) 2022 Adyen N.V.
 * This file is open source and available under the MIT license.
 * See the LICENSE file for more info.
 *
 * Author: Adyen <shopware@adyen.com>
 */

namespace Adyen\Shopware\Controller\StoreApi\Payment;

use Adyen\Model\Checkout\PaymentDetailsRequest;
use Adyen\Shopware\Exception\ResolveCountryException;
use Adyen\Shopware\Exception\ResolveShippingMethodException;
use Adyen\Shopware\Service\ExpressCheckoutService;
use Adyen\Shopware\Service\OrderAccessService;
use Adyen\Shopware\Util\CheckoutStateDataValidator;
use Adyen\Shopware\Util\LogDataFilter;
use Adyen\Shopware\Exception\PaymentFailedException;
use Adyen\Shopware\Handlers\PaymentResponseHandler;
use Adyen\Shopware\Service\ConfigurationService;
use Adyen\Shopware\Service\PaymentDetailsService;
use Adyen\Shopware\Service\PaymentMethodsService;
use Adyen\Shopware\Service\PaymentResponseService;
use Adyen\Shopware\Service\PaymentStatusService;
use JsonException;
use Psr\Log\LoggerInterface;
use Shopware\Core\Checkout\Order\SalesChannel\AbstractSetPaymentOrderRoute;
use Shopware\Core\Checkout\Order\SalesChannel\SetPaymentOrderRouteResponse;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Exception\EntityNotFoundException;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Shopware\Core\System\StateMachine\StateMachineRegistry;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Annotation\Route;
use OpenApi\Annotations as OA;

/**
 * Class PaymentController
 *
 * @package Adyen\Shopware\Controller\StoreApi\Payment
 * @Route(defaults={"_routeScope"={"store-api"}})
 */
class PaymentController
{
    /**
     * @var PaymentMethodsService
     */
    private PaymentMethodsService $paymentMethodsService;
    /**
     * @var PaymentDetailsService
     */
    private PaymentDetailsService $paymentDetailsService;
    /**
     * @var CheckoutStateDataValidator
     */
    private CheckoutStateDataValidator $checkoutStateDataValidator;
    /**
     * @var PaymentStatusService
     */
    private PaymentStatusService $paymentStatusService;
    /**
     * @var PaymentResponseHandler
     */
    private PaymentResponseHandler $paymentResponseHandler;
    /**
     * @var PaymentResponseService
     */
    private PaymentResponseService $paymentResponseService;
    /**
     * @var EntityRepository
     */
    private EntityRepository $orderTransactionRepository;
    /**
     * @var StateMachineRegistry
     */
    private StateMachineRegistry $stateMachineRegistry;
    /**
     * @var LoggerInterface
     */
    private LoggerInterface $logger;
    /**
     * @var ConfigurationService
     */
    private ConfigurationService $configurationService;

    /** @var ExpressCheckoutService */
    private ExpressCheckoutService $expressCheckoutService;
    /**
     * @var OrderAccessService
     */
    private OrderAccessService $orderAccessService;
    /**
     * @var AbstractSetPaymentOrderRoute
     */
    private AbstractSetPaymentOrderRoute $setPaymentOrderRoute;

    /**
     * StoreApiController constructor.
     *
     * @param PaymentMethodsService $paymentMethodsService
     * @param PaymentDetailsService $paymentDetailsService
     * @param CheckoutStateDataValidator $checkoutStateDataValidator
     * @param PaymentStatusService $paymentStatusService
     * @param PaymentResponseHandler $paymentResponseHandler
     * @param PaymentResponseService $paymentResponseService
     * @param StateMachineRegistry $stateMachineRegistry
     * @param EntityRepository $orderTransactionRepository
     * @param ConfigurationService $configurationService
     * @param ExpressCheckoutService $expressCheckoutService
     * @param OrderAccessService $orderAccessService
     * @param AbstractSetPaymentOrderRoute $setPaymentOrderRoute
     * @param LoggerInterface $logger
     */
    public function __construct(
        PaymentMethodsService $paymentMethodsService,
        PaymentDetailsService $paymentDetailsService,
        CheckoutStateDataValidator $checkoutStateDataValidator,
        PaymentStatusService $paymentStatusService,
        PaymentResponseHandler $paymentResponseHandler,
        PaymentResponseService $paymentResponseService,
        StateMachineRegistry $stateMachineRegistry,
        EntityRepository $orderTransactionRepository,
        ConfigurationService $configurationService,
        ExpressCheckoutService $expressCheckoutService,
        OrderAccessService $orderAccessService,
        AbstractSetPaymentOrderRoute $setPaymentOrderRoute,
        LoggerInterface $logger
    ) {
        $this->paymentMethodsService = $paymentMethodsService;
        $this->paymentDetailsService = $paymentDetailsService;
        $this->checkoutStateDataValidator = $checkoutStateDataValidator;
        $this->paymentStatusService = $paymentStatusService;
        $this->paymentResponseHandler = $paymentResponseHandler;
        $this->paymentResponseService = $paymentResponseService;
        $this->stateMachineRegistry = $stateMachineRegistry;
        $this->orderTransactionRepository = $orderTransactionRepository;
        $this->configurationService = $configurationService;
        $this->expressCheckoutService = $expressCheckoutService;
        $this->orderAccessService = $orderAccessService;
        $this->setPaymentOrderRoute = $setPaymentOrderRoute;
        $this->logger = $logger;
    }

    /**
     * @Route(
     *     "/store-api/adyen/payment-methods",
     *     name="store-api.action.adyen.payment-methods",
     *     methods={"GET"}
     * )
     *
     * @param SalesChannelContext $context
     *
     * @return JsonResponse
     */
    public function getPaymentMethods(SalesChannelContext $context): JsonResponse
    {
        $paymentMethodsResponse = $this->paymentMethodsService->getPaymentMethods($context);
        return new JsonResponse($this->paymentMethodsService->getPaymentMethodsArray($paymentMethodsResponse));
    }

    /**
     * @Route(
     *     "/store-api/adyen/payment-details",
     *     name="store-api.action.adyen.payment-details",
     *     defaults={"_loginRequired"=true, "_loginRequiredAllowGuest"=true},
     *     methods={"POST"}
     * )
     *
     * @param Request $request
     * @param SalesChannelContext $context
     * @param string $formattedHandlerIdentifier
     *
     * @return JsonResponse
     *
     * @throws JsonException
     */
    public function postPaymentDetails(
        Request $request,
        SalesChannelContext $context,
        string $formattedHandlerIdentifier = ''
    ): JsonResponse {
        return $this->handlePaymentDetails($request, $context, $formattedHandlerIdentifier, null);
    }

    /**
     * @param Request $request
     * @param SalesChannelContext $context
     * @param string $formattedHandlerIdentifier
     * @param string|null $expressCustomerId The customer the storefront express checkout created the order for, see
     * OrderAccessService. Only FrontendProxyController passes it, never a Store API request.
     *
     * @return JsonResponse
     *
     * @throws JsonException
     */
    public function handlePaymentDetails(
        Request $request,
        SalesChannelContext $context,
        string $formattedHandlerIdentifier,
        ?string $expressCustomerId
    ): JsonResponse {
        $orderId = $request->request->get('orderId');
        $order = $this->orderAccessService->findOrder($orderId, $context, [], $expressCustomerId);
        if (!$order) {
            $message = 'Could not find a transaction';
            $this->logger->notice($message, ['orderId' => $orderId]);
            return new JsonResponse($message, 404);
        }

        $paymentResponse = $this->paymentResponseService->getWithOrder($order, $context->getContext());
        if (!$paymentResponse) {
            $message = 'Could not find a transaction';
            $this->logger->error($message, ['orderId' => $orderId]);
            return new JsonResponse($message, 404);
        }

        // Get state data object if sent
        $stateData = $request->request->get('stateData', '');
        $stateData = json_decode($stateData, true);

        // Validate stateData object
        if (!empty($stateData)) {
            $stateData = $this->checkoutStateDataValidator->getValidatedAdditionalData($stateData);
        }

        if (empty($stateData['details'])) {
            $message = 'Details missing in $stateData';
            $this->logger->error(
                $message,
                ['orderId' => $orderId, 'stateDataKeys' => LogDataFilter::keysOf($stateData)]
            );
            return new JsonResponse($message, 400);
        }

        $newAddress = $request->request->all()['newAddress'] ?? [];
        $newShipping = $request->request->all()['newShipping'] ?? [];

        try {
            if ($newAddress || $newShipping) {
                $this->expressCheckoutService->updateShopOrder(
                    $order,
                    $context,
                    $newAddress,
                    $newShipping,
                    $formattedHandlerIdentifier
                );
            }

            $result = $this->paymentDetailsService->getPaymentDetails(
                new PaymentDetailsRequest($stateData),
                $paymentResponse->getOrderTransaction()
            );
        } catch (ResolveCountryException|ResolveShippingMethodException $e) {
            $this->logger->error(
                $e->getMessage(),
                ['orderId' => $orderId, 'stateDataKeys' => LogDataFilter::keysOf($stateData)]
            );

            return new JsonResponse($e->getMessage(), 400);
        } catch (PaymentFailedException $exception) {
            $message = 'Error occurred finalizing payment';
            $this->logger->error(
                $message,
                ['orderId' => $orderId, 'stateDataKeys' => LogDataFilter::keysOf($stateData)]
            );
            return new JsonResponse($message, 500);
        }

        // If donation token is present in the result, store it in the custom fields of order transaction.
        $donationToken = $result->getDonationToken();
        if (isset($donationToken) &&
            $this->configurationService->isAdyenGivingEnabled($context->getSalesChannelId())) {
            $storedTransactionCustomFields = $paymentResponse->getOrderTransaction()->getCustomFields() ?: [];
            $transactionCustomFields[PaymentResponseHandler::DONATION_TOKEN] = $donationToken;

            $customFields = array_merge(
                $storedTransactionCustomFields,
                $transactionCustomFields
            );

            $paymentResponse->getOrderTransaction()->setCustomFields($customFields);
            $orderTransactionId = $paymentResponse->getOrderTransactionId();
            $context->getContext()->scope(
                Context::SYSTEM_SCOPE,
                function (Context $context) use ($orderTransactionId, $customFields) {
                    $this->orderTransactionRepository->update([
                        [
                            'id' => $orderTransactionId,
                            'customFields' => $customFields,
                        ]
                    ], $context);
                }
            );
        }

        return new JsonResponse($this->paymentResponseHandler->handleAdyenApis($result));
    }

    /**
     * @Route(
     *     "/store-api/adyen/payment-status",
     *     name="store-api.action.adyen.payment-status",
     *     defaults={"_loginRequired"=true, "_loginRequiredAllowGuest"=true},
     *     methods={"POST"}
     * )
     *
     * @param Request $request
     * @param SalesChannelContext $context
     *
     * @return JsonResponse
     */
    public function getPaymentStatus(Request $request, SalesChannelContext $context): JsonResponse
    {
        return $this->handlePaymentStatus($request, $context, null);
    }

    /**
     * @param Request $request
     * @param SalesChannelContext $context
     * @param string|null $expressCustomerId The customer the storefront express checkout created the order for, see
     * OrderAccessService. Only FrontendProxyController passes it, never a Store API request.
     *
     * @return JsonResponse
     */
    public function handlePaymentStatus(
        Request $request,
        SalesChannelContext $context,
        ?string $expressCustomerId
    ): JsonResponse {
        $orderId = $request->request->get('orderId');
        if (empty($orderId)) {
            return new JsonResponse('Order ID not provided', 400);
        }

        $order = $this->orderAccessService->findOrder($orderId, $context, [], $expressCustomerId);
        if (!$order) {
            $this->logger->notice('Order of the payment status request is not found.', ['orderId' => $orderId]);

            // The storefront sends the shopper to the return URL on a final status, as before for a missing order.
            return new JsonResponse(['isFinal' => true], 404);
        }

        try {
            return new JsonResponse(
                $this->paymentStatusService->getWithOrder($order, $context)
            );
        } catch (\Exception $exception) {
            $this->logger->error($exception->getMessage());
            return new JsonResponse(["isFinal" => true]);
        }
    }

    /**
     * Changes the payment method of an order of the shopper on the edit order page. The core route changes it, so
     * that the core rules apply: the transaction state, the availability rule and "Allow payment change after
     * checkout" of the payment method.
     *
     * @OA\Post(
     *      path="/adyen/set-payment",
     *      summary="set payment for an order",
     *      operationId="orderSetPayment",
     *      tags={"Store API", "Account"},
     *      @OA\RequestBody(
     *          required=true,
     *          @OA\JsonContent(
     *              @OA\Property(
     *                  property="paymentMethodId",
     *                  description="The ID of the new paymentMethod",
     *                  type="string"
     *              ),
     *              @OA\Property(property="orderId", description="The ID of the order", type="string")
     *          )
     *      ),
     *      @OA\Response(
     *          response="200",
     *          description="Successfully set a payment",
     *          @OA\JsonContent(ref="#/components/schemas/SuccessResponse")
     *     )
     * )
     * @Route(
     *     "/store-api/adyen/set-payment",
     *     name="store-api.action.adyen.set-payment",
     *     defaults={"_loginRequired"=true, "_loginRequiredAllowGuest"=true},
     *     methods={"POST"}
     * )
     *
     * @param Request $request
     * @param SalesChannelContext $context
     *
     * @return SetPaymentOrderRouteResponse
     *
     * @throws EntityNotFoundException When the order is not found, as the core route answers for a missing order.
     */
    public function updatePaymentMethod(Request $request, SalesChannelContext $context): SetPaymentOrderRouteResponse
    {
        $orderId = (string)$request->request->get('orderId');

        // The core route needs the shopper in the context. The edit order page has one, also for a guest.
        if ($context->getCustomer() === null || !$this->orderAccessService->findOrder($orderId, $context)) {
            throw new EntityNotFoundException('order', $orderId);
        }

        return $this->setPaymentOrderRoute->setPayment($request, $context);
    }
}
