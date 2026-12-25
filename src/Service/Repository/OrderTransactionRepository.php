<?php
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

namespace Adyen\Shopware\Service\Repository;

use Adyen\Shopware\Service\ConfigurationService;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionCollection;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionEntity;
use Shopware\Core\Checkout\Order\OrderEntity;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsAnyFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Sorting\FieldSorting;

class OrderTransactionRepository
{
    /**
     * @var EntityRepository
     */
    private EntityRepository $orderTransactionRepository;

    /**
     * OrderTransactionRepository constructor.
     *
     * @param EntityRepository $orderTransactionRepository
     */
    public function __construct(EntityRepository $orderTransactionRepository)
    {
        $this->orderTransactionRepository = $orderTransactionRepository;
    }

    /**
     * Searches every order, whoever placed it: merchant side only (administration, webhooks, scheduled tasks).
     * Shopper code uses getFirstAdyenOrderTransactionOfOrderByStates.
     *
     * @param string $orderId
     * @param array $states
     *
     * @return OrderTransactionEntity|null
     */
    public function getFirstAdyenOrderTransactionByStates(string $orderId, array $states): ?OrderTransactionEntity
    {
        $criteria = $this->createAdyenTransactionsByStatesCriteria($orderId, $states);
        $criteria->setLimit(1);

        return $this->orderTransactionRepository->search($criteria, Context::createDefaultContext())->first();
    }

    /**
     * The first Adyen transaction of an order that OrderAccessService returned to shopper code.
     *
     * @param OrderEntity $order
     * @param array $states
     *
     * @return OrderTransactionEntity|null
     */
    public function getFirstAdyenOrderTransactionOfOrderByStates(
        OrderEntity $order,
        array $states
    ): ?OrderTransactionEntity {
        return $this->getFirstAdyenOrderTransactionByStates($order->getId(), $states);
    }

    /**
     * @param string $orderId
     * @param array $states
     *
     * @return OrderTransactionCollection Newest transaction first.
     */
    public function getAdyenOrderTransactionsByStates(string $orderId, array $states): OrderTransactionCollection
    {
        /** @var OrderTransactionCollection $transactions */
        $transactions = $this->orderTransactionRepository->search(
            $this->createAdyenTransactionsByStatesCriteria($orderId, $states),
            Context::createDefaultContext()
        )->getEntities();

        return $transactions;
    }

    /**
     * Adyen transactions of the order in one of the given states, newest first.
     *
     * @param string $orderId
     * @param array $states
     *
     * @return Criteria
     */
    private function createAdyenTransactionsByStatesCriteria(string $orderId, array $states): Criteria
    {
        $criteria = new Criteria();
        $criteria->addAssociation('stateMachineState');
        $criteria->addAssociation('order');
        $criteria->addAssociation('order.currency');
        $criteria->addAssociation('paymentMethod');
        $criteria->addAssociation('paymentMethod.plugin');
        $criteria->addFilter(new EqualsFilter('order.id', $orderId));
        $criteria->addFilter(new EqualsAnyFilter('stateMachineState.technicalName', $states));
        $criteria->addFilter(new EqualsFilter('paymentMethod.plugin.name', ConfigurationService::BUNDLE_NAME));
        $criteria->addSorting(new FieldSorting('createdAt', FieldSorting::DESCENDING));

        return $criteria;
    }

    /**
     * @param string $orderId
     *
     * @return OrderTransactionEntity|null
     */
    public function getFirstAdyenOrderTransaction(string $orderId): ?OrderTransactionEntity
    {
        $criteria = new Criteria();
        $criteria->addAssociation('order');
        $criteria->addAssociation('order.currency');
        $criteria->addAssociation('paymentMethod');
        $criteria->addAssociation('paymentMethod.plugin');
        $criteria->addFilter(new EqualsFilter('order.id', $orderId));
        $criteria->addFilter(
            new EqualsFilter('paymentMethod.plugin.name', ConfigurationService::BUNDLE_NAME)
        );

        $criteria->setLimit(1);
        $criteria->addSorting(new FieldSorting('createdAt', FieldSorting::DESCENDING));

        return $this->orderTransactionRepository->search($criteria, Context::createDefaultContext())->first();
    }

    /**
     * @param string $orderTransactionId
     *
     * @return OrderTransactionEntity|null
     */
    public function getWithId(string $orderTransactionId): ?OrderTransactionEntity
    {
        $criteria = new Criteria();
        $criteria->addAssociation('order');
        $criteria->addAssociation('order.currency');
        $criteria->addAssociation('paymentMethod');
        $criteria->addAssociation('paymentMethod.plugin');
        $criteria->addAssociation('stateMachineState');
        $criteria->addFilter(new EqualsFilter('id', $orderTransactionId));

        return $this->orderTransactionRepository->search($criteria, Context::createDefaultContext())->first();
    }

    /**
     * @param OrderTransactionEntity $orderTransactionEntity
     *
     * @return void
     */
    public function updateCustomFields(OrderTransactionEntity $orderTransactionEntity): void
    {
        $this->orderTransactionRepository->update([
            [
                'id' => $orderTransactionEntity->getId(),
                'customFields' => $orderTransactionEntity->getCustomFields(),
            ]
        ], Context::createDefaultContext());
    }
}
