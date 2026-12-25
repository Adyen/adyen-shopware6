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
use Adyen\Shopware\Service\ConfigurationService;
use Adyen\Shopware\Service\DonationService;
use Adyen\Shopware\Service\OrderAccessService;
use Adyen\Shopware\Service\Repository\OrderTransactionRepository;
use Adyen\Shopware\Test\Common\AdyenTestCase;
use Adyen\Shopware\Util\Currency;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Log\NullLogger;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionStates;
use Shopware\Core\Checkout\Order\OrderEntity;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Symfony\Component\HttpFoundation\Request;

/**
 * A donation is made only for an order of the shopper of the request.
 */
class DonateControllerOrderAccessTest extends AdyenTestCase
{
    private const ORDER_ID = '01a25ae8f6e173538f4b6067d9fc489d';

    private OrderAccessService&MockObject $orderAccessService;
    private OrderTransactionRepository&MockObject $transactionRepository;
    private DonationService&MockObject $donationService;

    protected function setUp(): void
    {
        parent::setUp();

        $this->orderAccessService = $this->getSimpleMock(OrderAccessService::class);
        $this->transactionRepository = $this->getSimpleMock(OrderTransactionRepository::class);
        $this->donationService = $this->getSimpleMock(DonationService::class);
    }

    public function testDonationForAnotherShoppersOrderIsNotFound(): void
    {
        $context = $this->getSimpleMock(SalesChannelContext::class);
        $this->orderAccessService->expects(self::once())->method('findOrder')
            ->with(self::ORDER_ID, $context, [], 'express-customer-1')
            ->willReturn(null);
        $this->transactionRepository->expects(self::never())->method('getFirstAdyenOrderTransactionOfOrderByStates');
        $this->donationService->expects(self::never())->method('donate');

        $response = $this->createController()->handleDonation($this->createRequest(), $context, 'express-customer-1');

        self::assertSame(404, $response->getStatusCode());
    }

    public function testDonationWithoutAnAuthorisedAdyenTransactionIsNotFound(): void
    {
        $order = new OrderEntity();
        $this->orderAccessService->method('findOrder')->willReturn($order);
        // The transaction is searched in the order of the shopper, not by the order ID of the request.
        $this->transactionRepository->expects(self::once())->method('getFirstAdyenOrderTransactionOfOrderByStates')
            ->with($order, [OrderTransactionStates::STATE_AUTHORIZED, OrderTransactionStates::STATE_IN_PROGRESS])
            ->willReturn(null);
        $this->donationService->expects(self::never())->method('donate');

        $response = $this->createController()->donate(
            $this->createRequest(),
            $this->getSimpleMock(SalesChannelContext::class)
        );

        self::assertSame(404, $response->getStatusCode());
    }

    private function createRequest(): Request
    {
        return new Request([], [
            'orderId' => self::ORDER_ID,
            'returnUrl' => 'https://shop.example.com',
            'stateData' => json_encode(['amount' => ['currency' => 'EUR', 'value' => 100]]),
        ]);
    }

    private function createController(): DonateController
    {
        return new DonateController(
            $this->donationService,
            $this->transactionRepository,
            $this->getSimpleMock(EntityRepository::class),
            $this->getSimpleMock(ConfigurationService::class),
            $this->getSimpleMock(Currency::class),
            $this->orderAccessService,
            new NullLogger()
        );
    }
}
