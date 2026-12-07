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

use Adyen\Model\Checkout\PaymentResponse;
use Adyen\Shopware\Handlers\PaymentResponseHandler;
use Adyen\Shopware\Service\CaptureConfigurationResolver;
use Adyen\Shopware\Service\ConfigurationService;
use Adyen\Shopware\Service\PaymentResponseService;
use Adyen\Shopware\Service\Repository\OrderTransactionRepository;
use Adyen\Shopware\Test\Common\AdyenTestCase;
use Adyen\Shopware\Test\Common\PersonalDataTestTrait;
use Adyen\Shopware\Test\Common\RecordingLogger;
use PHPUnit\Framework\Attributes\DataProvider;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionEntity;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionStateHandler;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;

class PaymentResponseHandlerLogTest extends AdyenTestCase
{
    use PersonalDataTestTrait;

    #[DataProvider('unhandledResultCodes')]
    public function testUnhandledResultCodeIsLoggedWithoutPersonalData(string $resultCode): void
    {
        $logger = new RecordingLogger();
        $handler = new PaymentResponseHandler(
            $logger,
            $this->getSimpleMock(PaymentResponseService::class),
            $this->getSimpleMock(OrderTransactionStateHandler::class),
            $this->getSimpleMock(EntityRepository::class),
            $this->getSimpleMock(CaptureConfigurationResolver::class),
            $this->getSimpleMock(ConfigurationService::class),
            $this->getSimpleMock(OrderTransactionRepository::class)
        );

        $orderTransaction = new OrderTransactionEntity();
        $orderTransaction->setId('transaction-1');

        $handler->handlePaymentResponse(new PaymentResponse([
            'resultCode' => $resultCode,
            'pspReference' => 'PSP123',
            'merchantReference' => '10001',
            'refusalReason' => 'Internal error',
            'additionalData' => [
                'shopperEmail' => 'shopper@example.com',
                'cardSummary' => '1111:03/2030',
                'cardHolderName' => 'Janet Doerfler',
            ],
        ]), $orderTransaction);

        $this->assertNoPersonalDataLogged($logger);
        $this->assertStringContainsString('"pspReference":"PSP123"', $logger->dump());
        $this->assertStringContainsString('"resultCode":"' . $resultCode . '"', $logger->dump());
    }

    public static function unhandledResultCodes(): array
    {
        return [
            'error' => ['Error'],
            'unknown' => ['UnknownResultCode'],
        ];
    }
}
