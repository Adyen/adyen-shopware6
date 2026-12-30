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

use Adyen\Client;
use Adyen\Config;
use Adyen\Environment;
use Adyen\HttpClient\ClientInterface;
use Adyen\Model\Checkout\ApplicationInfo;
use Adyen\Model\Checkout\CommonField;
use Adyen\Model\Checkout\PaymentRefundRequest;
use Adyen\Shopware\Entity\AdyenPayment\AdyenPaymentEntity;
use Adyen\Shopware\Entity\Notification\NotificationEntity;
use Adyen\Shopware\Entity\Refund\RefundEntity;
use Adyen\Shopware\Handlers\PaymentResponseHandler;
use Adyen\Shopware\Service\AdyenPaymentService;
use Adyen\Shopware\Service\ClientService;
use Adyen\Shopware\Service\ConfigurationService;
use Adyen\Shopware\Service\RefundService;
use Adyen\Shopware\Service\Repository\AdyenRefundRepository;
use Adyen\Shopware\Service\Repository\OrderTransactionRepository;
use Adyen\Shopware\Test\Common\AdyenTestCase;
use Adyen\Shopware\Test\Common\PersonalDataTestTrait;
use Adyen\Shopware\Test\Common\RecordingLogger;
use Adyen\Shopware\Util\Currency;
use Adyen\Shopware\Util\Idempotency;
use Monolog\Logger;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionEntity;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionStateHandler;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionStates;
use Shopware\Core\Checkout\Order\OrderEntity;
use Shopware\Core\Framework\DataAbstractionLayer\EntityCollection;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Event\EntityWrittenContainerEvent;
use Shopware\Core\System\Currency\CurrencyEntity;

class RefundServiceTest extends AdyenTestCase
{
    use PersonalDataTestTrait;


    protected function setUp(): void
    {
        parent::setUp();
    }

    public function testIsAmountRefundableNoRefunds()
    {
        $order = $this->createThrowAwayOrder('1', 100.01);
        $refundRepository = $this->getSimpleMock(AdyenRefundRepository::class);
        $refundRepository->method('getRefundsByOrderId')->willReturn(new EntityCollection([]));

        $refundService = $this->createMockedRefundService([
            AdyenRefundRepository::class => $refundRepository,
            Currency::class => new Currency()
        ]);

        $this->assertTrue($refundService->isAmountRefundable($order, '5000'));
    }

    public function testIsAmountRefundableFullRefundFalse()
    {
        $order = $this->createThrowAwayOrder('1', 100.01);
        $refund = $this->createThrowAwayRefund('1', 10001, RefundEntity::STATUS_SUCCESS);
        $refundRepository = $this->getSimpleMock(AdyenRefundRepository::class);
        $refundRepository->method('getRefundsByOrderId')->willReturn(new EntityCollection([$refund]));

        $refundService = $this->createMockedRefundService([
            AdyenRefundRepository::class => $refundRepository,
            Currency::class => new Currency()
        ]);

        $this->assertFalse($refundService->isAmountRefundable($order, '1'));
    }

    public function testIsAmountRefundablePartialRefundsTrue()
    {
        $order = $this->createThrowAwayOrder('1', 333.33);
        $refunds = [
            $this->createThrowAwayRefund('1', 22233, RefundEntity::STATUS_SUCCESS),
            $this->createThrowAwayRefund('2', 11100, RefundEntity::STATUS_FAILED),
            $this->createThrowAwayRefund('3', 5200, RefundEntity::STATUS_SUCCESS)
        ];

        $refundRepository = $this->getSimpleMock(AdyenRefundRepository::class);
        $refundRepository->method('getRefundsByOrderId')->willReturn(new EntityCollection($refunds));

        $refundService = $this->createMockedRefundService([
            AdyenRefundRepository::class => $refundRepository,
            Currency::class => new Currency()
        ]);

        $this->assertTrue($refundService->isAmountRefundable($order, '5900'));
    }

    public function testHandleRefundNotificationStoresRefundForRefundedTransaction()
    {
        $order = $this->createThrowAwayOrder('1', 100.00);
        $orderTransaction = $this->createOrderTransaction('transaction-1');

        $orderTransactionRepository = $this->getSimpleMock(OrderTransactionRepository::class);
        $orderTransactionRepository->expects($this->exactly(2))
            ->method('getFirstAdyenOrderTransactionByStates')
            ->with('1', RefundService::REFUND_TRANSACTION_STATES)
            ->willReturn($orderTransaction);

        $entityRepository = $this->getSimpleMock(EntityRepository::class);
        $entityRepository->expects($this->once())
            ->method('create')
            ->with([[
                'orderTransactionId' => 'transaction-1',
                'pspReference' => 'REFUND_PSP',
                'source' => RefundEntity::SOURCE_ADYEN,
                'status' => RefundEntity::STATUS_SUCCESS,
                'amount' => 10000
            ]]);

        $refundRepository = $this->getSimpleMock(AdyenRefundRepository::class);
        $refundRepository->method('getRefundForOrderByPspReference')->willReturn(null);
        $refundRepository->method('getRepository')->willReturn($entityRepository);

        $refundService = $this->createMockedRefundService([
            OrderTransactionRepository::class => $orderTransactionRepository,
            AdyenRefundRepository::class => $refundRepository
        ]);

        $this->assertContains(OrderTransactionStates::STATE_REFUNDED, RefundService::REFUND_TRANSACTION_STATES);
        $this->assertTrue($refundService->handleRefundNotification(
            $order,
            $this->createNotification('REFUND_PSP', '10000'),
            RefundEntity::STATUS_SUCCESS
        ));
    }

    public function testHandleRefundNotificationUpdatesStatusOfStoredRefund()
    {
        $refund = $this->createThrowAwayRefund('refund-1', 10000, RefundEntity::STATUS_PENDING_WEBHOOK);

        $entityRepository = $this->getSimpleMock(EntityRepository::class);
        $entityRepository->expects($this->never())->method('create');
        $entityRepository->expects($this->once())
            ->method('update')
            ->with([['id' => 'refund-1', 'status' => RefundEntity::STATUS_SUCCESS]]);

        $refundService = $this->createRefundServiceWithStoredRefund($refund, $entityRepository);

        $this->assertTrue($refundService->handleRefundNotification(
            $this->createThrowAwayOrder('1', 100.00),
            $this->createNotification('REFUND_PSP', '10000'),
            RefundEntity::STATUS_SUCCESS
        ));
    }

    public function testHandleRefundNotificationDoesNotUpdateRefundStoredWithSameStatus()
    {
        $refund = $this->createThrowAwayRefund('refund-1', 10000, RefundEntity::STATUS_SUCCESS);

        $entityRepository = $this->getSimpleMock(EntityRepository::class);
        $entityRepository->expects($this->never())->method('create');
        $entityRepository->expects($this->never())->method('update');

        $refundService = $this->createRefundServiceWithStoredRefund($refund, $entityRepository);

        $this->assertFalse($refundService->handleRefundNotification(
            $this->createThrowAwayOrder('1', 100.00),
            $this->createNotification('REFUND_PSP', '10000'),
            RefundEntity::STATUS_SUCCESS
        ));
    }

    public function testInsertAdyenRefundSearchesRefundableStatesByDefault()
    {
        $orderTransactionRepository = $this->getSimpleMock(OrderTransactionRepository::class);
        $orderTransactionRepository->expects($this->once())
            ->method('getFirstAdyenOrderTransactionByStates')
            ->with('1', RefundService::REFUNDABLE_STATES)
            ->willReturn($this->createOrderTransaction('transaction-1'));

        $refundRepository = $this->getSimpleMock(AdyenRefundRepository::class);
        $refundRepository->method('getRepository')->willReturn($this->getSimpleMock(EntityRepository::class));

        $refundService = $this->createMockedRefundService([
            OrderTransactionRepository::class => $orderTransactionRepository,
            AdyenRefundRepository::class => $refundRepository
        ]);

        $refundService->insertAdyenRefund(
            $this->createThrowAwayOrder('1', 100.00),
            'REFUND_PSP',
            RefundEntity::SOURCE_SHOPWARE,
            RefundEntity::STATUS_PENDING_WEBHOOK,
            10000
        );
    }

    public function testUpdateTotalRefundedAmountUpdatesAdyenPaymentOfNotification()
    {
        $adyenPayment = new AdyenPaymentEntity();

        $adyenPaymentService = $this->getSimpleMock(AdyenPaymentService::class);
        $adyenPaymentService->method('getAdyenPayment')->with('PAYMENT_PSP')->willReturn($adyenPayment);
        $adyenPaymentService->expects($this->once())
            ->method('updateTotalRefundedAmount')
            ->with($adyenPayment, 10000);

        $refundService = $this->createMockedRefundService([AdyenPaymentService::class => $adyenPaymentService]);

        $this->assertTrue($refundService->updateTotalRefundedAmount($this->createNotification('REFUND_PSP', '10000')));
    }

    public function testUpdateTotalRefundedAmountReturnsFalseWithoutAdyenPayment()
    {
        $adyenPaymentService = $this->getSimpleMock(AdyenPaymentService::class);
        $adyenPaymentService->method('getAdyenPayment')->willReturn(null);
        $adyenPaymentService->expects($this->never())->method('updateTotalRefundedAmount');

        $refundService = $this->createMockedRefundService([AdyenPaymentService::class => $adyenPaymentService]);

        $this->assertFalse($refundService->updateTotalRefundedAmount($this->createNotification('REFUND_PSP', '10000')));
    }

    public function testUpdateTotalRefundedAmountWithoutAdyenPaymentLogsNoPersonalData()
    {
        $logger = new RecordingLogger();
        $adyenPaymentService = $this->getSimpleMock(AdyenPaymentService::class);
        $adyenPaymentService->method('getAdyenPayment')->willReturn(null);

        $refundService = $this->createMockedRefundService([
            Logger::class => $logger,
            AdyenPaymentService::class => $adyenPaymentService,
        ]);
        $refundService->updateTotalRefundedAmount($this->createNotificationWithPersonalData('REFUND'));

        $this->assertNoPersonalDataLogged($logger);
        $this->assertStringContainsString('"pspReference":"PSP123"', $logger->dump());
    }

    public function testFailedUpdateOfTotalRefundedAmountLogsNoPersonalData()
    {
        $logger = new RecordingLogger();
        $adyenPaymentService = $this->getSimpleMock(AdyenPaymentService::class);
        $adyenPaymentService->method('getAdyenPayment')->willThrowException(new \RuntimeException('Database error'));

        $refundService = $this->createMockedRefundService([
            Logger::class => $logger,
            AdyenPaymentService::class => $adyenPaymentService,
        ]);
        $refundService->updateTotalRefundedAmount($this->createNotificationWithPersonalData('REFUND'));

        $this->assertNoPersonalDataLogged($logger);
        $this->assertStringContainsString('"pspReference":"PSP123"', $logger->dump());
    }

    public function testHandleSuccessfulRefundNotificationCountsNewRefund()
    {
        $adyenPaymentService = $this->getSimpleMock(AdyenPaymentService::class);
        $adyenPaymentService->method('getAdyenPayment')->willReturn(new AdyenPaymentEntity());
        $adyenPaymentService->expects($this->once())->method('updateTotalRefundedAmount');

        $refundService = $this->createRefundServiceWithStoredRefund(
            $this->createThrowAwayRefund('refund-1', 10000, RefundEntity::STATUS_PENDING_WEBHOOK),
            $this->getSimpleMock(EntityRepository::class),
            $adyenPaymentService
        );

        $this->assertTrue($refundService->handleSuccessfulRefundNotification(
            $this->createThrowAwayOrder('1', 100.00),
            $this->createNotification('REFUND_PSP', '10000')
        ));
    }

    public function testHandleSuccessfulRefundNotificationDoesNotCountRefundTwice()
    {
        $adyenPaymentService = $this->getSimpleMock(AdyenPaymentService::class);
        $adyenPaymentService->method('getAdyenPayment')->willReturn(new AdyenPaymentEntity());
        $adyenPaymentService->expects($this->never())->method('updateTotalRefundedAmount');

        $refundService = $this->createRefundServiceWithStoredRefund(
            $this->createThrowAwayRefund('refund-1', 10000, RefundEntity::STATUS_SUCCESS),
            $this->getSimpleMock(EntityRepository::class),
            $adyenPaymentService
        );

        $this->assertTrue($refundService->handleSuccessfulRefundNotification(
            $this->createThrowAwayOrder('1', 100.00),
            $this->createNotification('REFUND_PSP', '10000')
        ));
    }

    public function testHandleSuccessfulRefundNotificationReturnsFalseWithoutAdyenPayment()
    {
        $adyenPaymentService = $this->getSimpleMock(AdyenPaymentService::class);
        $adyenPaymentService->method('getAdyenPayment')->willReturn(null);

        $refundService = $this->createRefundServiceWithStoredRefund(
            $this->createThrowAwayRefund('refund-1', 10000, RefundEntity::STATUS_PENDING_WEBHOOK),
            $this->getSimpleMock(EntityRepository::class),
            $adyenPaymentService
        );

        $this->assertFalse($refundService->handleSuccessfulRefundNotification(
            $this->createThrowAwayOrder('1', 100.00),
            $this->createNotification('REFUND_PSP', '10000')
        ));
    }

    private function createRefundServiceWithStoredRefund(
        RefundEntity $refund,
        EntityRepository $entityRepository,
        ?AdyenPaymentService $adyenPaymentService = null
    ): RefundService {
        $orderTransactionRepository = $this->getSimpleMock(OrderTransactionRepository::class);
        $orderTransactionRepository->method('getFirstAdyenOrderTransactionByStates')
            ->willReturn($this->createOrderTransaction('transaction-1'));

        $refundRepository = $this->getSimpleMock(AdyenRefundRepository::class);
        $refundRepository->method('getRefundForOrderByPspReference')->willReturn($refund);
        $refundRepository->method('getRepository')->willReturn($entityRepository);

        return $this->createMockedRefundService([
            OrderTransactionRepository::class => $orderTransactionRepository,
            AdyenRefundRepository::class => $refundRepository,
            AdyenPaymentService::class => $adyenPaymentService ?? $this->getSimpleMock(AdyenPaymentService::class)
        ]);
    }

    private function createOrderTransaction(string $id): OrderTransactionEntity
    {
        $orderTransaction = new OrderTransactionEntity();
        $orderTransaction->setId($id);
        $orderTransaction->setCustomFields([PaymentResponseHandler::ORIGINAL_PSP_REFERENCE => 'PAYMENT_PSP']);

        return $orderTransaction;
    }

    private function createNotification(string $pspReference, string $amountValue): NotificationEntity
    {
        $notification = new NotificationEntity();
        $notification->setPspreference($pspReference);
        $notification->setOriginalReference('PAYMENT_PSP');
        $notification->setAmountValue($amountValue);

        return $notification;
    }

    public function testGetRefundRequestAddsApplicationInfoWithoutChangingIdempotencyKey(): void
    {
        $applicationInfo = new ApplicationInfo([
            'merchantApplication' => new CommonField(['name' => 'adyen-shopware6', 'version' => '5.5.0']),
        ]);
        $clientService = $this->getSimpleMock(ClientService::class);
        $clientService->method('getApplicationInfo')->willReturn($applicationInfo);
        $refundService = $this->createMockedRefundService([
            ClientService::class => $clientService,
            Idempotency::class => new Idempotency(),
        ]);

        $refundRequest = $refundService->getRefundRequest(1000, 'EUR', 'TestMerchant', 'PSP123', '10001');

        /** @var PaymentRefundRequest $request */
        $request = $refundRequest['requestObject'];
        $this->assertSame($applicationInfo, $request->getApplicationInfo());
        $this->assertSame(
            (new Idempotency())->createKeyFromRequest([
                'amount' => ['currency' => 'EUR', 'value' => 1000],
                'merchantAccount' => 'TestMerchant',
                'reference' => '10001',
            ]),
            $refundRequest['requestOptions']['idempotencyKey']
        );
    }

    /**
     * @dataProvider refundStrategyProvider
     */
    public function testRefundIsRequestedAgainAfterEachFailedRefund(string $refundStrategy): void
    {
        $refunds = new EntityCollection();
        $answers = [];
        $refundService = $this->createRefundServiceWithIdempotentAdyen($refunds, $answers, [10000], $refundStrategy);
        $order = $this->createRefundableOrder();

        for ($requestedRefunds = 1; $requestedRefunds <= 3; $requestedRefunds++) {
            $refundService->refund($order, 20.00);
            // The same refund is submitted twice
            $refundService->refund($order, 20.00);
            // The answer from Adyen was not stored and the refund is submitted again
            $refunds->remove($refunds->last()->getPspReference());
            $refundService->refund($order, 20.00);

            $this->assertCount($requestedRefunds, $answers);
            $this->assertCount($requestedRefunds, $refunds);

            $refunds->last()->setStatus(RefundEntity::STATUS_FAILED);
        }
    }

    public static function refundStrategyProvider(): array
    {
        return [
            'first payment first' => [RefundService::REFUND_STRATEGY_FIRST_PAYMENT_FIRST],
            'last payment first' => [RefundService::REFUND_STRATEGY_LAST_PAYMENT_FIRST],
            'ratio' => [RefundService::REFUND_STRATEGY_RATIO],
        ];
    }

    public function testFailedRefundIsNotRequestedAgainWhileRefundOfSameAmountIsPending(): void
    {
        $refunds = new EntityCollection();
        $answers = [];
        $refundService = $this->createRefundServiceWithIdempotentAdyen($refunds, $answers, [10000]);
        $order = $this->createRefundableOrder();

        $refundService->refund($order, 20.00);
        $refunds->last()->setStatus(RefundEntity::STATUS_FAILED);
        $refunds->add($this->createStoredRefund('OTHER_REFUND', 2000, RefundEntity::STATUS_PENDING_WEBHOOK));
        $refundService->refund($order, 20.00);

        $this->assertCount(1, $answers);
    }

    public function testFailedPartOfRefundOverSeveralPaymentsIsNotRequestedAgain(): void
    {
        $refunds = new EntityCollection();
        $answers = [];
        $refundService = $this->createRefundServiceWithIdempotentAdyen($refunds, $answers, [1500, 8500]);
        $order = $this->createRefundableOrder();

        $refundService->refund($order, 20.00);
        $refunds->first()->setStatus(RefundEntity::STATUS_FAILED);
        $refundService->refund($order, 20.00);

        $this->assertCount(2, $answers);
    }

    public function testFirstRefundRequestKeepsIdempotencyKeyOfPreviousVersions(): void
    {
        $refunds = new EntityCollection();
        $answers = [];
        $this->createRefundServiceWithIdempotentAdyen($refunds, $answers, [10000])
            ->refund($this->createRefundableOrder(), 20.00);

        $this->assertSame([
            (new Idempotency())->createKeyFromRequest([
                'amount' => ['currency' => 'EUR', 'value' => 2000],
                'merchantAccount' => 'TestMerchant',
                'reference' => '10001',
            ], ['totalRefunded' => 0, 'originalPspReference' => 'PAYMENT_1'])
        ], array_keys($answers));
    }

    private function createRefundableOrder(): OrderEntity
    {
        $currency = new CurrencyEntity();
        $currency->setIsoCode('EUR');
        $order = $this->createThrowAwayOrder('1', 100.00);
        $order->setSalesChannelId('sales-channel-1');
        $order->setCurrency($currency);

        return $order;
    }

    private function createStoredRefund(string $pspReference, int $amount, string $status): RefundEntity
    {
        $refund = $this->createThrowAwayRefund($pspReference, $amount, $status);
        $refund->setPspReference($pspReference);

        return $refund;
    }

    /**
     * Like Adyen, answers a known idempotency key with the refund that was created for it
     *
     * @param EntityCollection $refunds Stored refunds, new refunds are added
     * @param array $answers PSP references of the refunds created at Adyen by idempotency key
     * @param int[] $paymentAmounts
     * @param string $refundStrategy
     *
     * @return RefundService
     */
    private function createRefundServiceWithIdempotentAdyen(
        EntityCollection $refunds,
        array &$answers,
        array $paymentAmounts,
        string $refundStrategy = RefundService::REFUND_STRATEGY_FIRST_PAYMENT_FIRST
    ): RefundService {
        $adyenPayments = [];
        foreach ($paymentAmounts as $index => $paymentAmount) {
            $adyenPayment = new AdyenPaymentEntity();
            $adyenPayment->setPspreference('PAYMENT_' . ($index + 1));
            $adyenPayment->setMerchantReference('10001');
            $adyenPayment->setAmountValue($paymentAmount);
            $adyenPayment->setTotalRefunded(0);
            $adyenPayments[] = $adyenPayment;
        }
        $adyenPaymentService = $this->getSimpleMock(AdyenPaymentService::class);
        $adyenPaymentService->method('getAdyenPayments')->willReturn($adyenPayments);

        $configurationService = $this->getSimpleMock(ConfigurationService::class);
        $configurationService->method('getMerchantAccount')->willReturn('TestMerchant');
        $configurationService->method('getRefundStrategyForGiftcards')->willReturn($refundStrategy);

        $entityRepository = $this->getSimpleMock(EntityRepository::class);
        $entityRepository->method('create')->willReturnCallback(
            function (array $data) use ($refunds) {
                $refunds->add(
                    $this->createStoredRefund($data[0]['pspReference'], $data[0]['amount'], $data[0]['status'])
                );

                return $this->getSimpleMock(EntityWrittenContainerEvent::class);
            }
        );
        $refundRepository = $this->getSimpleMock(AdyenRefundRepository::class);
        $refundRepository->method('getRepository')->willReturn($entityRepository);
        $refundRepository->method('getRefundsByOrderId')->willReturn($refunds);
        $refundRepository->method('getRefundForOrderByPspReference')->willReturnCallback(
            fn (string $orderTransactionId, string $pspReference) => $refunds->get($pspReference)
        );

        $orderTransactionRepository = $this->getSimpleMock(OrderTransactionRepository::class);
        $orderTransactionRepository->method('getFirstAdyenOrderTransactionByStates')
            ->willReturn($this->createOrderTransaction('transaction-1'));

        $httpClient = $this->createMock(ClientInterface::class);
        $httpClient->method('requestHttp')->willReturnCallback(
            function ($service, $url, $params, $method, $requestOptions) use (&$answers) {
                $answers[$requestOptions['idempotencyKey']] ??= 'REFUND_' . (count($answers) + 1);

                return ['pspReference' => $answers[$requestOptions['idempotencyKey']], 'status' => 'received'];
            }
        );
        $client = new Client(new Config(['environment' => Environment::TEST]));
        $client->setHttpClient($httpClient);
        $clientService = $this->getSimpleMock(ClientService::class);
        $clientService->method('getClient')->willReturn($client);
        $clientService->method('getApplicationInfo')->willReturn(new ApplicationInfo());

        return $this->createMockedRefundService([
            ConfigurationService::class => $configurationService,
            ClientService::class => $clientService,
            AdyenRefundRepository::class => $refundRepository,
            Currency::class => new Currency(),
            OrderTransactionRepository::class => $orderTransactionRepository,
            AdyenPaymentService::class => $adyenPaymentService,
            Idempotency::class => new Idempotency(),
        ]);
    }

    /**
     * Use default mocks to create RefundService, except for what is passed in the array
     * Not using a for loop to ensure better readability
     *
     * @param array $classArguments
     * @return RefundService
     */
    private function createMockedRefundService(array $classArguments) : RefundService
    {
        $logger = $this->getSimpleMock(Logger::class);
        $configService = $this->getSimpleMock(ConfigurationService::class);
        $clientService = $this->getSimpleMock(ClientService::class);
        $refundRepo = $this->getSimpleMock(AdyenRefundRepository::class);
        $currency = $this->getSimpleMock(Currency::class);
        $orderTransactionRepo = $this->getSimpleMock(OrderTransactionRepository::class);
        $orderTransactionStateHandler = $this->getSimpleMock(OrderTransactionStateHandler::class);
        $adyenPaymentService = $this->getSimpleMock(AdyenPaymentService::class);
        $idempotency = $this->getSimpleMock(Idempotency::class);

        if (array_key_exists(Logger::class, $classArguments)) {
            $logger = $classArguments[Logger::class];
        }

        if (array_key_exists(ConfigurationService::class, $classArguments)) {
            $configService = $classArguments[ConfigurationService::class];
        }

        if (array_key_exists(ClientService::class, $classArguments)) {
            $clientService = $classArguments[ClientService::class];
        }

        if (array_key_exists(AdyenRefundRepository::class, $classArguments)) {
            $refundRepo = $classArguments[AdyenRefundRepository::class];
        }

        if (array_key_exists(Currency::class, $classArguments)) {
            $currency = $classArguments[Currency::class];
        }

        if (array_key_exists(OrderTransactionRepository::class, $classArguments)) {
            $orderTransactionRepo = $classArguments[OrderTransactionRepository::class];
        }

        if (array_key_exists(OrderTransactionStateHandler::class, $classArguments)) {
            $orderTransactionStateHandler = $classArguments[OrderTransactionStateHandler::class];
        }

        if (array_key_exists(AdyenPaymentService::class, $classArguments)) {
            $adyenPaymentService = $classArguments[AdyenPaymentService::class];
        }

        if (array_key_exists(Idempotency::class, $classArguments)) {
            $idempotency = $classArguments[Idempotency::class];
        }

        return new RefundService(
            $logger,
            $configService,
            $clientService,
            $refundRepo,
            $currency,
            $orderTransactionRepo,
            $orderTransactionStateHandler,
            $adyenPaymentService,
            $idempotency
        );
    }
}
