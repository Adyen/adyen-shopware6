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

namespace Adyen\Shopware\Test\Common;

use Adyen\Shopware\Entity\Notification\NotificationEntity;
use Shopware\Core\Checkout\Order\Aggregate\OrderCustomer\OrderCustomerEntity;
use Shopware\Core\Checkout\Order\OrderEntity;

trait PersonalDataTestTrait
{
    /**
     * Values that must never reach a log file.
     *
     * @return string[]
     */
    protected static function personalDataValues(): array
    {
        return [
            'shopper@example.com',
            'Janet',
            'Doerfler',
            '203.0.113.7',
            'Hauptstrasse 17',
            'DE89370400440532013000',
            '1111:03/2030',
            '1990-01-01',
            '19900101-1234',
            '+4915112345678',
            'secret-deep-link-code',
            'Please ring twice',
            'shopper-reference-42',
            'sw-payment-token-jwt',
        ];
    }

    /**
     * A webhook item as Adyen sends it with "Additional data" enabled in the Customer Area.
     *
     * @return array
     */
    protected static function webhookItemWithPersonalData(): array
    {
        return [
            'additionalData' => [
                'shopperEmail' => 'shopper@example.com',
                'shopperName' => 'Janet Doerfler',
                'shopperIP' => '203.0.113.7',
                'cardHolderName' => 'Janet Doerfler',
                'billingAddress.street' => 'Hauptstrasse 17',
                'iban' => 'DE89370400440532013000',
                'hmacSignature' => 'hmac',
            ],
            'amount' => ['currency' => 'EUR', 'value' => 1999],
            'eventCode' => 'AUTHORISATION',
            'eventDate' => '2026-12-04T10:00:00+01:00',
            'merchantAccountCode' => 'MerchantECOM',
            'merchantReference' => '10001',
            'originalReference' => '',
            'paymentMethod' => 'mc',
            'pspReference' => 'PSP123',
            'reason' => '065696:1111:03/2030',
            'success' => 'true',
        ];
    }

    protected function createNotificationWithPersonalData(string $eventCode = 'AUTHORISATION'): NotificationEntity
    {
        $item = self::webhookItemWithPersonalData();

        $notification = new NotificationEntity();
        $notification->setId('notification-1');
        $notification->setEventCode($eventCode);
        $notification->setSuccess(true);
        $notification->setPspreference('PSP123');
        $notification->setOriginalReference('ORIGINAL_PSP');
        $notification->setMerchantReference('10001');
        $notification->setPaymentMethod('mc');
        $notification->setAmountValue('1999');
        $notification->setAmountCurrency('EUR');
        $notification->setReason($item['reason']);
        $notification->setAdditionalData((string)json_encode($item['additionalData']));
        $notification->setErrorCount(0);

        return $notification;
    }

    protected function addCustomerWithPersonalData(OrderEntity $order): OrderEntity
    {
        $customer = new OrderCustomerEntity();
        $customer->setId('order-customer-1');
        $customer->setEmail('shopper@example.com');
        $customer->setFirstName('Janet');
        $customer->setLastName('Doerfler');
        $customer->setRemoteAddress('203.0.113.7');
        $order->setOrderCustomer($customer);
        $order->setDeepLinkCode('secret-deep-link-code');
        $order->setCustomerComment('Please ring twice');

        return $order;
    }

    protected function assertNoPersonalDataLogged(RecordingLogger $logger): void
    {
        $this->assertNotEmpty($logger->records, 'The scenario did not log anything.');

        $dump = $logger->dump();
        foreach (self::personalDataValues() as $value) {
            $this->assertStringNotContainsString($value, $dump, 'Personal data was logged.');
        }
    }
}
