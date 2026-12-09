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

namespace Adyen\Shopware\Test\Unit;

use Adyen\Shopware\ScheduledTask\ProcessNotificationsHandler;
use Adyen\Shopware\ScheduledTask\Webhook\WebhookHandlerFactory;
use Adyen\Shopware\Service\AdyenPaymentService;
use Adyen\Shopware\Service\CaptureService;
use Adyen\Shopware\Service\NotificationService;
use Adyen\Shopware\Service\PaymentResponseService;
use Adyen\Shopware\Service\PaypalPaymentService;
use Adyen\Shopware\Service\Repository\OrderRepository;
use Adyen\Shopware\Service\Repository\OrderTransactionRepository;
use Adyen\Shopware\Test\Common\AdyenTestCase;
use Adyen\Shopware\Test\Common\PersonalDataTestTrait;
use Adyen\Shopware\Test\Common\RecordingLogger;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionEntity;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionStateHandler;
use Shopware\Core\Checkout\Order\OrderEntity;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;

class ProcessNotificationsHandlerLogTest extends AdyenTestCase
{
    use PersonalDataTestTrait;

    public function testInvalidNotificationIsLoggedWithoutPersonalData(): void
    {
        $logger = new RecordingLogger();
        $handler = new ProcessNotificationsHandler(
            $this->getSimpleMock(EntityRepository::class),
            $this->getSimpleMock(NotificationService::class),
            $this->getSimpleMock(OrderRepository::class),
            $this->getSimpleMock(EntityRepository::class),
            $this->getSimpleMock(OrderTransactionRepository::class),
            $this->getSimpleMock(AdyenPaymentService::class),
            $this->getSimpleMock(CaptureService::class),
            $this->getSimpleMock(WebhookHandlerFactory::class),
            $this->getSimpleMock(PaymentResponseService::class),
            // Not used by the processor creation, and a readonly class cannot be mocked by every PHPUnit version.
            (new \ReflectionClass(PaypalPaymentService::class))->newInstanceWithoutConstructor(),
            $this->getSimpleMock(OrderTransactionStateHandler::class)
        );
        $handler->setLogger($logger);

        $order = new OrderEntity();
        $order->setId('order-1');
        $order->setOrderNumber('10001');
        $orderTransaction = new OrderTransactionEntity();
        $orderTransaction->setId('transaction-1');
        $orderTransaction->setOrder($this->addCustomerWithPersonalData($order));

        $method = new \ReflectionMethod(ProcessNotificationsHandler::class, 'createProcessor');
        // Required before PHP 8.1, and v3 runs on PHP 7.4.
        $method->setAccessible(true);
        $processor = $method->invoke(
            $handler,
            $this->createNotificationWithPersonalData('UNSUPPORTED_EVENT_CODE'),
            'authorised',
            $orderTransaction,
            'sales-channel-1'
        );

        $this->assertNull($processor);
        $this->assertNoPersonalDataLogged($logger);
        $this->assertStringContainsString('"pspReference":"PSP123"', $logger->dump());
    }
}
