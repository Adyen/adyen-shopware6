<?php declare(strict_types=1);

namespace Adyen\Shopware\Test\Unit;

use Adyen\Shopware\Entity\PaymentResponse\PaymentResponseEntity;
use Adyen\Shopware\Entity\PaymentResponse\PaymentResponseEntityCollection;
use Adyen\Shopware\Service\PaymentResponseService;
use Adyen\Shopware\Test\Common\AdyenTestCase;
use Shopware\Core\Checkout\Customer\CustomerEntity;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionCollection;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionEntity;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\EntitySearchResult;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Sorting\FieldSorting;
use Shopware\Core\System\SalesChannel\SalesChannelContext;

class PaymentResponseServiceTest extends AdyenTestCase
{
    private Context $context;
    private PaymentResponseService $service;
    private PaymentResponseEntity $paymentResponse;
    private int $responseSearches;

    protected function setUp(): void
    {
        parent::setUp();
        $this->context = Context::createDefaultContext();
        $this->responseSearches = 0;

        $transaction = new OrderTransactionEntity();
        $transaction->setId('transaction-1');
        $this->paymentResponse = new PaymentResponseEntity();
        $this->paymentResponse->setId('response-1');

        $transactionRepository = $this->getSimpleMock(EntityRepository::class);
        $transactionRepository->method('search')->willReturnCallback(
            function (Criteria $criteria, Context $context) use ($transaction): EntitySearchResult {
                self::assertSame($this->context, $context);
                self::assertTrue($criteria->hasAssociation('order'));
                self::assertSame('createdAt', $criteria->getSorting()[0]->getField());
                self::assertSame(FieldSorting::DESCENDING, $criteria->getSorting()[0]->getDirection());
                $filters = [];
                foreach ($criteria->getFilters() as $filter) {
                    self::assertInstanceOf(EqualsFilter::class, $filter);
                    $filters[$filter->getField()] = $filter->getValue();
                }
                self::assertCount(3, $filters);

                $matches = $filters === [
                    'orderId' => 'order-1',
                    'order.salesChannelId' => 'channel-1',
                    'order.orderCustomer.customerId' => 'customer-1',
                ];

                return new EntitySearchResult(
                    'order_transaction',
                    $matches ? 1 : 0,
                    new OrderTransactionCollection($matches ? [$transaction] : []),
                    null,
                    $criteria,
                    $context
                );
            }
        );

        $responseRepository = $this->getSimpleMock(EntityRepository::class);
        $responseRepository->method('search')->willReturnCallback(
            function (Criteria $criteria, Context $context): EntitySearchResult {
                ++$this->responseSearches;
                return new EntitySearchResult(
                    'adyen_payment_response',
                    1,
                    new PaymentResponseEntityCollection([$this->paymentResponse]),
                    null,
                    $criteria,
                    $context
                );
            }
        );

        $this->service = new PaymentResponseService($responseRepository, $transactionRepository);
    }

    public function testOwnerCanRetrieveResponse(): void
    {
        self::assertSame(
            $this->paymentResponse,
            $this->service->getWithOrderId('order-1', $this->contextFor('customer-1', 'channel-1'))
        );
        self::assertSame(1, $this->responseSearches);
    }

    public function testGuestOwnerCanRetrieveResponse(): void
    {
        self::assertSame(
            $this->paymentResponse,
            $this->service->getWithOrderId('order-1', $this->contextFor('customer-1', 'channel-1', true))
        );
        self::assertSame(1, $this->responseSearches);
    }

    public function testOtherCustomerCannotRetrieveResponse(): void
    {
        self::assertNull($this->service->getWithOrderId('order-1', $this->contextFor('customer-2', 'channel-1')));
        self::assertSame(0, $this->responseSearches);
    }

    public function testOtherSalesChannelCannotRetrieveResponse(): void
    {
        self::assertNull($this->service->getWithOrderId('order-1', $this->contextFor('customer-1', 'channel-2')));
        self::assertSame(0, $this->responseSearches);
    }

    public function testAnonymousContextCannotRetrieveResponse(): void
    {
        self::assertNull($this->service->getWithOrderId('order-1', $this->contextFor(null, 'channel-1')));
        self::assertSame(0, $this->responseSearches);
    }

    private function contextFor(?string $customerId, string $channelId, bool $guest = false): SalesChannelContext
    {
        $context = $this->getSimpleMock(SalesChannelContext::class);
        $context->method('getCustomerId')->willReturn($customerId);
        $context->method('getSalesChannelId')->willReturn($channelId);
        $context->method('getContext')->willReturn($this->context);

        if ($guest) {
            $customer = new CustomerEntity();
            $customer->setGuest(true);
            $context->method('getCustomer')->willReturn($customer);
        }

        return $context;
    }
}
