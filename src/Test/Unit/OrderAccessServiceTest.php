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

use Adyen\Shopware\Service\OrderAccessService;
use Adyen\Shopware\Test\Common\AdyenTestCase;
use Shopware\Core\Checkout\Customer\CustomerEntity;
use Shopware\Core\Checkout\Order\Aggregate\OrderCustomer\OrderCustomerEntity;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionCollection;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionEntity;
use Shopware\Core\Checkout\Order\OrderCollection;
use Shopware\Core\Checkout\Order\OrderEntity;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\EntitySearchResult;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsAnyFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
use Shopware\Core\System\SalesChannel\SalesChannelContext;

class OrderAccessServiceTest extends AdyenTestCase
{
    private const ORDER_ID = '01a25ae8f6e173538f4b6067d9fc489d';
    private const SALES_CHANNEL_ID = '01a1634c448270e9ba73dd7b19197377';
    private const CUSTOMER_ID = '01a187898261736499eee247447addb9';
    private const EXPRESS_CUSTOMER_ID = '01a2a8b2edfb71b29f68acee1d7b60c6';
    private const TRANSACTION_ID = '01a25ae8f6de73118d9561d7dfa571a0';

    private ?Criteria $criteria = null;
    private int $searches = 0;
    private ?OrderEntity $storedOrder = null;
    private OrderAccessService $service;

    protected function setUp(): void
    {
        parent::setUp();

        $this->storedOrder = new OrderEntity();
        $this->storedOrder->setId(self::ORDER_ID);

        $repository = $this->getSimpleMock(EntityRepository::class);
        $repository->method('search')->willReturnCallback(
            function (Criteria $criteria, Context $context): EntitySearchResult {
                $this->criteria = $criteria;
                $this->searches++;
                $orders = new OrderCollection($this->storedOrder ? [$this->storedOrder] : []);

                return new EntitySearchResult('order', $orders->count(), $orders, null, $criteria, $context);
            }
        );

        $this->service = new OrderAccessService($repository);
    }

    public function testOrderIsSearchedInTheSalesChannelForTheCustomerOfTheContext(): void
    {
        $order = $this->service->findOrder(self::ORDER_ID, $this->createContext(self::CUSTOMER_ID), ['transactions']);

        self::assertSame($this->storedOrder, $order);
        self::assertSame([self::ORDER_ID], $this->criteria->getIds());
        self::assertTrue($this->criteria->hasAssociation('transactions'));
        $filters = $this->getFilterValues();
        self::assertSame(self::SALES_CHANNEL_ID, $filters['salesChannelId']);
        self::assertSame([self::CUSTOMER_ID], $filters['orderCustomer.customerId']);
    }

    public function testExpressCheckoutCustomerOfTheSessionOwnsTheOrderToo(): void
    {
        $this->service->findOrder(self::ORDER_ID, $this->createContext(null), [], self::EXPRESS_CUSTOMER_ID);

        self::assertSame([self::EXPRESS_CUSTOMER_ID], $this->getFilterValues()['orderCustomer.customerId']);

        $this->service->findOrder(
            self::ORDER_ID,
            $this->createContext(self::CUSTOMER_ID),
            [],
            self::EXPRESS_CUSTOMER_ID
        );

        self::assertSame(
            [self::CUSTOMER_ID, self::EXPRESS_CUSTOMER_ID],
            $this->getFilterValues()['orderCustomer.customerId']
        );
    }

    public function testOrderOfAnotherCustomerIsNotFound(): void
    {
        $this->storedOrder = null;

        self::assertNull($this->service->findOrder(self::ORDER_ID, $this->createContext(self::CUSTOMER_ID)));
    }

    public function testCallerWithoutCustomerFindsNoOrder(): void
    {
        self::assertNull($this->service->findOrder(self::ORDER_ID, $this->createContext(null)));
        self::assertSame(0, $this->searches);
    }

    public function testInvalidOrderIdFindsNoOrder(): void
    {
        self::assertNull($this->service->findOrder('not-a-uuid', $this->createContext(self::CUSTOMER_ID)));
        self::assertNull($this->service->findOrder(null, $this->createContext(self::CUSTOMER_ID)));
        self::assertSame(0, $this->searches);
    }

    public function testTransactionIsSearchedThroughTheOrderOfTheShopper(): void
    {
        $transaction = $this->givenStoredTransaction(self::CUSTOMER_ID);

        $found = $this->service->findOrderTransaction(
            self::TRANSACTION_ID,
            $this->createContext(self::CUSTOMER_ID),
            ['stateMachineState']
        );

        self::assertSame($transaction, $found);
        $filters = $this->getFilterValues();
        self::assertSame(self::TRANSACTION_ID, $filters['transactions.id']);
        self::assertSame(self::SALES_CHANNEL_ID, $filters['salesChannelId']);
        self::assertSame([self::CUSTOMER_ID], $filters['orderCustomer.customerId']);
        self::assertTrue($this->criteria->getAssociation('transactions')->hasAssociation('stateMachineState'));
    }

    public function testTransactionOfAnotherShopperIsNotFound(): void
    {
        $this->storedOrder = null;

        self::assertNull(
            $this->service->findOrderTransaction(self::TRANSACTION_ID, $this->createContext(self::CUSTOMER_ID))
        );
    }

    public function testExpressCheckoutCustomerOwnsOnlyTheTransactionOfTheExpressOrder(): void
    {
        $transaction = $this->givenStoredTransaction(self::EXPRESS_CUSTOMER_ID);

        self::assertSame($transaction, $this->service->findOrderTransaction(
            self::TRANSACTION_ID,
            $this->createContext(null),
            [],
            self::ORDER_ID,
            self::EXPRESS_CUSTOMER_ID
        ));
        self::assertSame([self::EXPRESS_CUSTOMER_ID], $this->getFilterValues()['orderCustomer.customerId']);

        self::assertNull($this->service->findOrderTransaction(
            self::TRANSACTION_ID,
            $this->createContext(null),
            [],
            '01a2a8d2ddd77251a8479555c7d94d2e',
            self::EXPRESS_CUSTOMER_ID
        ));
    }

    public function testInvalidTransactionIdOrCallerWithoutCustomerFindsNoTransaction(): void
    {
        self::assertNull($this->service->findOrderTransaction('not-a-uuid', $this->createContext(self::CUSTOMER_ID)));
        self::assertNull($this->service->findOrderTransaction(self::TRANSACTION_ID, $this->createContext(null)));
        self::assertSame(0, $this->searches);
    }

    private function givenStoredTransaction(string $customerId): OrderTransactionEntity
    {
        $transaction = new OrderTransactionEntity();
        $transaction->setId(self::TRANSACTION_ID);
        $transaction->setOrderId(self::ORDER_ID);
        $orderCustomer = new OrderCustomerEntity();
        $orderCustomer->setId('order-customer-1');
        $orderCustomer->setCustomerId($customerId);
        $this->storedOrder->setOrderCustomer($orderCustomer);
        $this->storedOrder->setTransactions(new OrderTransactionCollection([$transaction]));

        return $transaction;
    }

    private function createContext(?string $customerId): SalesChannelContext
    {
        $customer = null;
        if ($customerId !== null) {
            $customer = new CustomerEntity();
            $customer->setId($customerId);
        }

        $context = $this->getSimpleMock(SalesChannelContext::class);
        $context->method('getCustomer')->willReturn($customer);
        $context->method('getSalesChannelId')->willReturn(self::SALES_CHANNEL_ID);
        $context->method('getContext')->willReturn(Context::createDefaultContext());

        return $context;
    }

    /**
     * @return array<string, mixed> Value of every equals / equals any filter by field.
     */
    private function getFilterValues(): array
    {
        $values = [];
        foreach ($this->criteria->getFilters() as $filter) {
            if ($filter instanceof EqualsFilter || $filter instanceof EqualsAnyFilter) {
                $values[$filter->getField()] = $filter->getValue();
            }
        }

        return $values;
    }
}
