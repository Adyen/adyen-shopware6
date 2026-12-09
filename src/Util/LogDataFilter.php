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
 * Adyen Payment Module
 *
 * Copyright (c) 2021 Adyen B.V.
 * This file is open source and available under the MIT license.
 * See the LICENSE file for more info.
 *
 * Author: Adyen <shopware@adyen.com>
 */

namespace Adyen\Shopware\Util;

use Adyen\Shopware\Entity\Notification\NotificationEntity;
use Shopware\Core\Checkout\Order\OrderEntity;

/**
 * Builds log context from payloads and entities that carry personal data of shoppers.
 *
 * Only the allowlisted keys reach the log, so a field Adyen adds to a payload stays out of it until it is listed here.
 * Personal data (names, email and IP addresses, addresses, card and bank details, the "reason" of a card
 * authorisation, which holds the last four digits and the expiry date) is never listed.
 */
final class LogDataFilter
{
    /**
     * Keys of an Adyen API request, API response or webhook item that may be logged, in the order they are logged.
     */
    private const ALLOWED_KEYS = [
        'pspReference',
        'originalReference',
        'merchantReference',
        'reference',
        'merchantOrderReference',
        'merchantAccount',
        'merchantAccountCode',
        'eventCode',
        'eventDate',
        'success',
        'resultCode',
        'refusalReason',
        'refusalReasonCode',
        'status',
        'amount',
        'paymentMethod',
        'countryCode',
        'shopperLocale',
        'channel',
        'shopperInteraction',
    ];

    /**
     * Keys whose value may also be an array, with the keys of that array that may be logged.
     */
    private const ALLOWED_NESTED_KEYS = [
        'amount' => ['currency', 'value'],
        'paymentMethod' => ['type', 'brand'],
    ];

    /**
     * Notification entity properties that may be logged, with the key they are logged under.
     */
    private const NOTIFICATION_KEYS = [
        'id' => 'notificationId',
        'pspreference' => 'pspReference',
        'originalReference' => 'originalReference',
        'merchantReference' => 'merchantReference',
        'eventCode' => 'eventCode',
        'success' => 'success',
        'paymentMethod' => 'paymentMethod',
        'amountValue' => 'amountValue',
        'amountCurrency' => 'amountCurrency',
    ];

    /**
     * @param array $data Adyen API request, API response or webhook item
     *
     * @return array
     */
    public static function filterPayload(array $data): array
    {
        $filtered = [];

        foreach (self::ALLOWED_KEYS as $key) {
            if (!array_key_exists($key, $data)) {
                continue;
            }

            $value = $data[$key];
            if (is_array($value)) {
                $nested = self::filterNested($key, $value);
                if (!empty($nested)) {
                    $filtered[$key] = $nested;
                }
            } elseif (is_scalar($value)) {
                $filtered[$key] = $value;
            }
        }

        return $filtered;
    }

    /**
     * @param NotificationEntity $notification
     *
     * @return array
     */
    public static function fromNotification(NotificationEntity $notification): array
    {
        // getVars() leaves out uninitialized properties, where a getter would throw.
        $vars = $notification->getVars();
        $context = [];

        foreach (self::NOTIFICATION_KEYS as $property => $key) {
            if (isset($vars[$property]) && is_scalar($vars[$property])) {
                $context[$key] = $vars[$property];
            }
        }

        return $context;
    }

    /**
     * @param OrderEntity|null $order
     *
     * @return array
     */
    public static function fromOrder(?OrderEntity $order): array
    {
        if ($order === null) {
            return [];
        }

        $vars = $order->getVars();

        return array_filter([
            'orderId' => $vars['id'] ?? null,
            'orderNumber' => $vars['orderNumber'] ?? null,
        ], static fn ($value) => $value !== null);
    }

    /**
     * The keys of a payload without its values, to show which fields a request had.
     *
     * @param mixed $data
     *
     * @return array
     */
    public static function keysOf(mixed $data): array
    {
        return is_array($data) ? array_keys($data) : [];
    }

    private static function filterNested(string $key, array $value): array
    {
        $nested = [];

        foreach (self::ALLOWED_NESTED_KEYS[$key] ?? [] as $nestedKey) {
            if (isset($value[$nestedKey]) && is_scalar($value[$nestedKey])) {
                $nested[$nestedKey] = $value[$nestedKey];
            }
        }

        return $nested;
    }
}
