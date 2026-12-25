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

use Adyen\Shopware\Service\WebhookHmacSignatureValidator;
use PHPUnit\Framework\TestCase;

class WebhookHmacSignatureValidatorTest extends TestCase
{
    /**
     * The example of https://docs.adyen.com/development-resources/webhooks/secure-webhooks/verify-hmac-signatures
     */
    private const KEY = '44782DEF547AAA06C910C43932B1EB0C71FC68D9D0C057550C48EC2ACF6BA056';
    private const SIGNATURE = 'coqCmt/IZ4E3CzPvMY8zTjQVL5hYJUiBRg8UU+iCWo0=';

    public function testAcceptsTheSignatureOfAdyen(): void
    {
        self::assertTrue((new WebhookHmacSignatureValidator())->isValid(self::item(), self::KEY));
    }

    public function testAcceptsALowerCaseKey(): void
    {
        self::assertTrue((new WebhookHmacSignatureValidator())->isValid(self::item(), strtolower(self::KEY)));
    }

    /**
     * @dataProvider provideRejectedItems
     */
    public function testRejectsAnItemThatIsNotSignedWithTheKey(array $item): void
    {
        self::assertFalse((new WebhookHmacSignatureValidator())->isValid($item, self::KEY));
    }

    public static function provideRejectedItems(): iterable
    {
        yield 'changed amount' => [array_replace_recursive(self::item(), ['amount' => ['value' => 1]])];
        yield 'changed event' => [array_replace(self::item(), ['eventCode' => 'REFUND'])];
        yield 'changed success' => [array_replace(self::item(), ['success' => 'false'])];
        yield 'other signature' => [array_replace(self::item(), ['additionalData' => ['hmacSignature' => 'x']])];
        yield 'signature not a string' => [array_replace(self::item(), ['additionalData' => ['hmacSignature' => [1]]])];
        yield 'no signature' => [array_diff_key(self::item(), ['additionalData' => true])];
        yield 'amount not an array' => [array_replace(self::item(), ['amount' => 'EUR'])];
    }

    /**
     * @dataProvider provideInvalidKeys
     *
     * @param mixed $key
     */
    public function testRejectsEveryItemWithoutAUsableKey($key): void
    {
        $validator = new WebhookHmacSignatureValidator();

        self::assertFalse($validator->isValidKey($key));
        if (is_string($key)) {
            self::assertFalse($validator->isValid(self::item(), $key));
        }
    }

    public static function provideInvalidKeys(): iterable
    {
        yield 'null' => [null];
        yield 'empty' => [''];
        yield 'not hexadecimal' => ['44782DEF547AAA06C910C43932B1EB0C71FC68D9D0C057550C48EC2ACF6BA05Z'];
        yield 'odd length' => ['44782DEF5'];
        yield 'array' => [['44782DEF']];
    }

    public function testAcceptsAHexadecimalKey(): void
    {
        self::assertTrue((new WebhookHmacSignatureValidator())->isValidKey(self::KEY));
    }

    private static function item(): array
    {
        return [
            'additionalData' => ['hmacSignature' => self::SIGNATURE],
            'amount' => ['value' => 1130, 'currency' => 'EUR'],
            'pspReference' => '7914073381342284',
            'eventCode' => 'AUTHORISATION',
            'eventDate' => '2019-05-06T17:15:34.121+02:00',
            'merchantAccountCode' => 'TestMerchant',
            'operations' => ['CANCEL', 'CAPTURE', 'REFUND'],
            'merchantReference' => 'TestPayment-1407325143704',
            'paymentMethod' => 'visa',
            'success' => 'true',
            'live' => false,
        ];
    }
}
