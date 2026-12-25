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

namespace Adyen\Shopware\Controller\StoreApi\Donate;

use Adyen\AdyenException;
use Adyen\Shopware\Handlers\AbstractPaymentMethodHandler;
use Adyen\Shopware\Handlers\PaymentResponseHandler;
use Adyen\Shopware\Service\ConfigurationService;
use Adyen\Shopware\Service\DonationService;
use Adyen\Shopware\Service\OrderAccessService;
use Adyen\Shopware\Service\Repository\OrderTransactionRepository;
use Adyen\Shopware\Util\Currency;
use Adyen\Shopware\Util\LogDataFilter;
use Psr\Log\LoggerInterface;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\PlatformRequest;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionStates;
use Symfony\Component\Routing\Attribute\Route;

#[Route(defaults: ['_routeScope' => ['store-api']])]
class DonateController
{
    /**
     * @var OrderTransactionRepository
     */
    private OrderTransactionRepository $adyenOrderTransactionRepository;

    /**
     * @var EntityRepository
     */
    private EntityRepository $orderTransactionRepository;

    /**
     * @var DonationService
     */
    private DonationService $donationService;

    /**
     * @var ConfigurationService
     */
    private ConfigurationService $configurationService;

    /**
     * @var Currency
     */
    private Currency $currency;

    /**
     * @var OrderAccessService
     */
    private OrderAccessService $orderAccessService;

    /**
     * @var LoggerInterface
     */
    private LoggerInterface $logger;

    /**
     * StoreApiController constructor.
     *
     * @param DonationService $donationService
     * @param OrderTransactionRepository $adyenOrderTransactionRepository
     * @param EntityRepository $orderTransactionRepository
     * @param ConfigurationService $configurationService
     * @param Currency $currency
     * @param OrderAccessService $orderAccessService
     * @param LoggerInterface $logger
     */
    public function __construct(
        DonationService $donationService,
        OrderTransactionRepository $adyenOrderTransactionRepository,
        EntityRepository $orderTransactionRepository,
        ConfigurationService $configurationService,
        Currency $currency,
        OrderAccessService $orderAccessService,
        LoggerInterface $logger
    ) {
        $this->donationService = $donationService;
        $this->adyenOrderTransactionRepository = $adyenOrderTransactionRepository;
        $this->orderTransactionRepository = $orderTransactionRepository;
        $this->configurationService = $configurationService;
        $this->currency = $currency;
        $this->orderAccessService = $orderAccessService;
        $this->logger = $logger;
    }

    /**
     * @param Request $request
     * @param SalesChannelContext $salesChannelContext
     *
     * @return JsonResponse
     */
    #[Route(
        '/store-api/adyen/donate',
        name: 'store-api.action.adyen.donate',
        defaults: [
            PlatformRequest::ATTRIBUTE_LOGIN_REQUIRED => true,
            PlatformRequest::ATTRIBUTE_LOGIN_REQUIRED_ALLOW_GUEST => true,
        ],
        methods: ['POST']
    )]
    public function donate(Request $request, SalesChannelContext $salesChannelContext): JsonResponse
    {
        return $this->handleDonation($request, $salesChannelContext, null);
    }

    /**
     * @param Request $request
     * @param SalesChannelContext $salesChannelContext
     * @param string|null $expressCustomerId The customer the storefront express checkout created the order for, see
     * OrderAccessService. Only FrontendProxyController passes it, never a Store API request.
     *
     * @return JsonResponse
     */
    public function handleDonation(
        Request $request,
        SalesChannelContext $salesChannelContext,
        ?string $expressCustomerId
    ): JsonResponse {
        $orderId = $request->request->get('orderId');
        $order = $this->orderAccessService->findOrder($orderId, $salesChannelContext, [], $expressCustomerId);
        if (!$order) {
            $this->logger->notice('Order of the donation request is not found.', ['orderId' => $orderId]);

            return new JsonResponse('Order not found', 404);
        }

        $returnUrl = $request->request->get('returnUrl');
        $stateData = $request->request->get('stateData');
        $payload = json_decode($stateData, true);

        $currency = $payload['amount']['currency'];
        $value = $payload['amount']['value'];

        $transaction = $this->adyenOrderTransactionRepository
            ->getFirstAdyenOrderTransactionOfOrderByStates(
                $order,
                [OrderTransactionStates::STATE_AUTHORIZED, OrderTransactionStates::STATE_IN_PROGRESS]
            );
        if ($transaction === null) {
            $this->logger->notice(
                'Order of the donation request has no authorised Adyen payment.',
                ['orderId' => $orderId]
            );

            return new JsonResponse('Order not found', 404);
        }

        $orderCurrency = $transaction->getOrder()->getCurrency()->getIsoCode();
        $donationAmounts = $this->configurationService
            ->getAdyenGivingDonationAmounts($salesChannelContext->getSalesChannelId());

        $formatter = $this->currency;
        $donationAmountsMinorUnits = array_map(
            function ($amount) use ($formatter, $orderCurrency) {
                return $formatter->sanitize($amount, $orderCurrency);
            },
            explode(',', $donationAmounts)
        );
        if ($currency !== $orderCurrency || !in_array($value, $donationAmountsMinorUnits)) {
            $this->logger->error(
                'Invalid amount or currency from request',
                ['orderId' => $orderId, 'currency' => $currency, 'value' => $value]
            );
            return new JsonResponse('An unknown error occurred');
        }
        /** @var AbstractPaymentMethodHandler $paymentMethodIdentifier */
        $paymentMethodIdentifier = $transaction->getPaymentMethod()->getHandlerIdentifier();
        $paymentMethodCode = $paymentMethodIdentifier::getPaymentMethodCode();

        $donationToken = $transaction->getCustomFields()['donationToken'];
        $pspReference = $transaction->getCustomFields()['originalPspReference'];

        // Set donation token as null after first call.
        $storedTransactionCustomFields = $transaction->getCustomFields();
        $storedTransactionCustomFields[PaymentResponseHandler::DONATION_TOKEN] = null;

        $orderTransactionId = $transaction->getId();
        $salesChannelContext->getContext()->scope(
            Context::SYSTEM_SCOPE,
            function (Context $salesChannelContext) use ($orderTransactionId, $storedTransactionCustomFields) {
                $this->orderTransactionRepository->update([
                    [
                        'id' => $orderTransactionId,
                        'customFields' => $storedTransactionCustomFields,
                    ]
                ], $salesChannelContext);
            }
        );

        try {
            $this->donationService->donate(
                $salesChannelContext,
                $donationToken,
                $currency,
                $value,
                $returnUrl,
                $pspReference,
                $paymentMethodCode
            );
        } catch (AdyenException $e) {
            $this->logger->error($e->getMessage());
            return new JsonResponse('An unknown error occurred', $e->getCode());
        }

        return new JsonResponse('Donation completed successfully.');
    }
}
