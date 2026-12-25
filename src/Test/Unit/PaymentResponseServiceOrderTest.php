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

use Adyen\Shopware\Service\PaymentResponseService;
use Adyen\Shopware\Test\Common\AdyenTestCase;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionCollection;
use Shopware\Core\Checkout\Order\OrderEntity;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\EntitySearchResult;

class PaymentResponseServiceOrderTest extends AdyenTestCase
{
    public function testOrderWithoutTransactionHasNoPaymentResponse(): void
    {
        $transactionRepository = $this->getSimpleMock(EntityRepository::class);
        $transactionRepository->method('search')->willReturnCallback(
            static fn(Criteria $criteria, Context $context): EntitySearchResult => new EntitySearchResult(
                'order_transaction',
                0,
                new OrderTransactionCollection(),
                null,
                $criteria,
                $context
            )
        );
        $paymentResponseRepository = $this->getSimpleMock(EntityRepository::class);
        $paymentResponseRepository->expects(self::never())->method('search');
        $order = new OrderEntity();
        $order->setId('01a25ae8f6e173538f4b6067d9fc489d');

        $service = new PaymentResponseService($paymentResponseRepository, $transactionRepository);

        self::assertNull($service->getWithOrder($order, Context::createDefaultContext()));
    }
}
