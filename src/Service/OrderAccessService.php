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

namespace Adyen\Shopware\Service;

use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionEntity;
use Shopware\Core\Checkout\Order\OrderEntity;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsAnyFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\SalesChannel\SalesChannelContext;

/**
 * Loads an order for a shopper request (Store API and storefront routes). The order is returned only when it was
 * placed in the sales channel of the request by the shopper of the request, so an order ID alone gives no access
 * to an order. Every shopper route that takes an order or transaction ID loads it here, and reads further data
 * only from the returned order. The lookups by raw ID of the other services are for the merchant side; a static
 * test (ShopperCodeOrderLookupTest) keeps them out of shopper code and lists the exceptions with their reason.
 * StoreApiRouteAccessTest classifies every route.
 */
class OrderAccessService
{
    /**
     * @var EntityRepository
     */
    private EntityRepository $orderRepository;

    /**
     * @param EntityRepository $orderRepository
     */
    public function __construct(EntityRepository $orderRepository)
    {
        $this->orderRepository = $orderRepository;
    }

    /**
     * @param string|null $orderId
     * @param SalesChannelContext $context
     * @param string[] $associations
     * @param string|null $expressCustomerId The customer the storefront express checkout created the order for.
     * After an express checkout of a guest, the context of the storefront session has no customer.
     *
     * @return OrderEntity|null Null when the order does not exist or belongs to another shopper, so that the
     * caller cannot tell the two cases apart.
     */
    public function findOrder(
        ?string $orderId,
        SalesChannelContext $context,
        array $associations = [],
        ?string $expressCustomerId = null
    ): ?OrderEntity {
        $customerIds = array_values(array_unique(array_filter(
            [self::getCustomerId($context), $expressCustomerId]
        )));

        if ($orderId === null || !Uuid::isValid($orderId) || $customerIds === []) {
            return null;
        }

        $criteria = new Criteria([$orderId]);
        $criteria->addFilter(new EqualsFilter('salesChannelId', $context->getSalesChannelId()));
        $criteria->addFilter(new EqualsAnyFilter('orderCustomer.customerId', $customerIds));
        $criteria->addAssociations($associations);

        /** @var OrderEntity|null $order */
        $order = $this->orderRepository->search($criteria, $context->getContext())->first();

        return $order;
    }

    /**
     * Loads a transaction through its order, with the same check as findOrder.
     *
     * @param string|null $transactionId
     * @param SalesChannelContext $context
     * @param string[] $associations Associations of the transaction.
     * @param string|null $expressOrderId The order the storefront express checkout of the session created.
     * @param string|null $expressCustomerId The customer of that order. It owns only the transaction of that order.
     *
     * @return OrderTransactionEntity|null Null when the transaction does not exist or belongs to another shopper.
     */
    public function findOrderTransaction(
        ?string $transactionId,
        SalesChannelContext $context,
        array $associations = [],
        ?string $expressOrderId = null,
        ?string $expressCustomerId = null
    ): ?OrderTransactionEntity {
        $contextCustomerId = self::getCustomerId($context);
        $customerIds = array_values(array_unique(array_filter([
            $contextCustomerId,
            $expressOrderId !== null ? $expressCustomerId : null,
        ])));

        if ($transactionId === null || !Uuid::isValid($transactionId) || $customerIds === []) {
            return null;
        }

        $criteria = new Criteria();
        $criteria->addFilter(new EqualsFilter('transactions.id', $transactionId));
        $criteria->addFilter(new EqualsFilter('salesChannelId', $context->getSalesChannelId()));
        $criteria->addFilter(new EqualsAnyFilter('orderCustomer.customerId', $customerIds));
        $criteria->addAssociation('orderCustomer');
        $criteria->getAssociation('transactions')
            ->addFilter(new EqualsFilter('id', $transactionId))
            ->addAssociations($associations);

        /** @var OrderEntity|null $order */
        $order = $this->orderRepository->search($criteria, $context->getContext())->first();
        if ($order === null) {
            return null;
        }

        $orderCustomer = $order->getOrderCustomer();
        $isOrderOfContextCustomer = $contextCustomerId !== null
            && $orderCustomer !== null
            && $orderCustomer->getCustomerId() === $contextCustomerId;
        if (!$isOrderOfContextCustomer && $order->getId() !== $expressOrderId) {
            return null;
        }

        $transactions = $order->getTransactions();

        return $transactions !== null ? $transactions->get($transactionId) : null;
    }

    private static function getCustomerId(SalesChannelContext $context): ?string
    {
        $customer = $context->getCustomer();

        return $customer !== null ? $customer->getId() : null;
    }
}
