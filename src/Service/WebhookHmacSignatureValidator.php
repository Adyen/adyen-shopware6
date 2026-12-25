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

/**
 * Verifies the HMAC signature of an Adyen standard webhook item, as described in
 * https://docs.adyen.com/development-resources/webhooks/secure-webhooks/verify-hmac-signatures.
 *
 * The webhook module compares the signatures with "==" and puts the key into its exception messages, so the
 * plugin signs the item itself and compares in constant time.
 */
class WebhookHmacSignatureValidator
{
    /**
     * @param mixed $key
     *
     * @return bool Whether the key is a hexadecimal HMAC key.
     */
    public function isValidKey(mixed $key): bool
    {
        return is_string($key) && $key !== '' && strlen($key) % 2 === 0 && ctype_xdigit($key);
    }

    /**
     * @param array $item NotificationRequestItem of the webhook.
     * @param string $key Hexadecimal HMAC key of the webhook.
     *
     * @return bool
     */
    public function isValid(array $item, string $key): bool
    {
        $signature = $item['additionalData']['hmacSignature'] ?? null;
        if (!$this->isValidKey($key) || !is_string($signature) || $signature === '') {
            return false;
        }

        $amount = is_array($item['amount'] ?? null) ? $item['amount'] : [];
        // The fields and their order are fixed by Adyen; an empty field is signed as an empty string.
        $signedData = implode(':', [
            self::field($item, 'pspReference'),
            self::field($item, 'originalReference'),
            self::field($item, 'merchantAccountCode'),
            self::field($item, 'merchantReference'),
            isset($amount['value']) && is_scalar($amount['value']) ? (string)$amount['value'] : '',
            self::field($amount, 'currency'),
            self::field($item, 'eventCode'),
            self::field($item, 'success'),
        ]);

        $expected = base64_encode(hash_hmac('sha256', $signedData, (string)hex2bin($key), true));

        return hash_equals($expected, $signature);
    }

    private static function field(array $data, string $name): string
    {
        $value = $data[$name] ?? null;

        return is_scalar($value) && $value !== '' ? (string)$value : '';
    }
}
