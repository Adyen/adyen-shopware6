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

use Adyen\Shopware\Entity\Notification\NotificationEntity;
use Adyen\Shopware\Test\Common\AdyenTestCase;
use Adyen\Shopware\Test\Common\PersonalDataTestTrait;
use Adyen\Shopware\Util\LogDataFilter;
use Shopware\Core\Checkout\Order\OrderEntity;

class LogDataFilterTest extends AdyenTestCase
{
    use PersonalDataTestTrait;

    public function testFilterPayloadKeepsOnlyTechnicalFieldsOfPaymentsRequest(): void
    {
        $filtered = LogDataFilter::filterPayload(self::paymentsRequestWithPersonalData());

        $this->assertSame([
            'reference' => '10001',
            'merchantAccount' => 'MerchantECOM',
            'amount' => ['currency' => 'EUR', 'value' => 1999],
            'paymentMethod' => ['type' => 'scheme', 'brand' => 'mc'],
            'countryCode' => 'DE',
            'shopperLocale' => 'de-DE',
            'channel' => 'Web',
            'shopperInteraction' => 'Ecommerce',
        ], $filtered);
    }

    public function testFilterPayloadKeepsOnlyTechnicalFieldsOfWebhookItem(): void
    {
        $filtered = LogDataFilter::filterPayload(self::webhookItemWithPersonalData());

        $this->assertSame([
            'pspReference' => 'PSP123',
            'originalReference' => '',
            'merchantReference' => '10001',
            'merchantAccountCode' => 'MerchantECOM',
            'eventCode' => 'AUTHORISATION',
            'eventDate' => '2026-12-04T10:00:00+01:00',
            'success' => 'true',
            'amount' => ['currency' => 'EUR', 'value' => 1999],
            'paymentMethod' => 'mc',
        ], $filtered);
    }

    public function testFilterPayloadKeepsResultOfPaymentsResponse(): void
    {
        $filtered = LogDataFilter::filterPayload([
            'additionalData' => ['cardSummary' => '1111', 'expiryDate' => '03/2030'],
            'pspReference' => 'PSP123',
            'merchantReference' => '10001',
            'resultCode' => 'Refused',
            'refusalReason' => 'CVC Declined',
            'refusalReasonCode' => '24',
            'fraudResult' => ['accountScore' => 10],
            'action' => ['type' => 'redirect', 'url' => 'https://example.com/?token=sw-payment-token-jwt'],
        ]);

        $this->assertSame([
            'pspReference' => 'PSP123',
            'merchantReference' => '10001',
            'resultCode' => 'Refused',
            'refusalReason' => 'CVC Declined',
            'refusalReasonCode' => '24',
        ], $filtered);
    }

    public function testFilterPayloadDropsNestedDataUnderScalarOnlyKeys(): void
    {
        $filtered = LogDataFilter::filterPayload([
            'reference' => ['shopperEmail' => 'shopper@example.com'],
            'amount' => ['currency' => 'EUR', 'value' => 1999, 'shopperEmail' => 'shopper@example.com'],
            'paymentMethod' => ['type' => 'scheme', 'holderName' => ['Janet Doerfler']],
        ]);

        $this->assertSame([
            'amount' => ['currency' => 'EUR', 'value' => 1999],
            'paymentMethod' => ['type' => 'scheme'],
        ], $filtered);
    }

    public function testFromNotificationKeepsIdentifiersOnly(): void
    {
        $context = LogDataFilter::fromNotification($this->createNotificationWithPersonalData());

        $this->assertSame([
            'notificationId' => 'notification-1',
            'pspReference' => 'PSP123',
            'originalReference' => 'ORIGINAL_PSP',
            'merchantReference' => '10001',
            'eventCode' => 'AUTHORISATION',
            'success' => true,
            'paymentMethod' => 'mc',
            'amountValue' => '1999',
            'amountCurrency' => 'EUR',
        ], $context);
    }

    public function testFromNotificationSkipsUninitializedFields(): void
    {
        $notification = new NotificationEntity();
        $notification->setPspreference('PSP123');

        $this->assertSame(['pspReference' => 'PSP123'], LogDataFilter::fromNotification($notification));
    }

    public function testFromOrderKeepsIdentifiersOnly(): void
    {
        $order = new OrderEntity();
        $order->setId('order-1');
        $order->setOrderNumber('10001');
        $this->addCustomerWithPersonalData($order);

        $this->assertSame(['orderId' => 'order-1', 'orderNumber' => '10001'], LogDataFilter::fromOrder($order));
    }

    public function testKeysOfListsKeysWithoutValues(): void
    {
        $this->assertSame(
            ['paymentMethod', 'billingAddress', 'shopperEmail'],
            LogDataFilter::keysOf([
                'paymentMethod' => ['type' => 'paypal'],
                'billingAddress' => ['street' => 'Hauptstrasse 17'],
                'shopperEmail' => 'shopper@example.com',
            ])
        );
        $this->assertSame([], LogDataFilter::keysOf('not an array'));
    }

    /**
     * A /payments request as the plugin sends it, taken from a TEST api.log.
     *
     * @return array
     */
    public static function paymentsRequestWithPersonalData(): array
    {
        return [
            'additionalData' => ['allow3DS2' => true],
            'amount' => ['currency' => 'EUR', 'value' => 1999],
            'billingAddress' => [
                'city' => 'Berlin',
                'country' => 'DE',
                'houseNumberOrName' => '17',
                'postalCode' => '10115',
                'street' => 'Hauptstrasse 17',
            ],
            'browserInfo' => ['userAgent' => 'Mozilla/5.0', 'language' => 'de-DE'],
            'channel' => 'Web',
            'countryCode' => 'DE',
            'dateOfBirth' => '1990-01-01',
            'deliveryAddress' => ['street' => 'Hauptstrasse 17', 'city' => 'Berlin'],
            'merchantAccount' => 'MerchantECOM',
            'origin' => 'https://shop.example.com',
            'paymentMethod' => [
                'type' => 'scheme',
                'brand' => 'mc',
                'holderName' => 'Janet Doerfler',
                'encryptedCardNumber' => 'eyJhbGciOiJSU0EtT0FFUC0yNTYi',
            ],
            'reference' => '10001',
            'returnUrl' => 'https://shop.example.com/payment/finalize?_sw_payment_token=sw-payment-token-jwt',
            'riskData' => ['clientData' => 'device-fingerprint'],
            'shopperEmail' => 'shopper@example.com',
            'shopperIP' => '203.0.113.7',
            'shopperInteraction' => 'Ecommerce',
            'shopperLocale' => 'de-DE',
            'shopperName' => ['firstName' => 'Janet', 'lastName' => 'Doerfler'],
            'shopperReference' => 'shopper-reference-42',
            'socialSecurityNumber' => '19900101-1234',
            'telephoneNumber' => '+4915112345678',
        ];
    }
}
