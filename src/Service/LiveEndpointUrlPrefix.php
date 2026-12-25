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
 * The Adyen library builds the live Checkout URL as https://[prefix]-checkout-live.adyenpayments.com, so the prefix
 * is the start of a host name. A character such as / ? # @ or : would move the request, with the API key, to another
 * host. The prefix of Adyen is a hex part and the company name, and the host is one label of the certificate
 * *.adyenpayments.com, so only letters, digits and inner hyphens are valid: the rule of the Adyen Java library.
 */
final class LiveEndpointUrlPrefix
{
    private const PATTERN = '/^[A-Za-z0-9]+(?:-[A-Za-z0-9]+)*\z/';

    /**
     * @param mixed $prefix The configured value.
     *
     * @return string The prefix without the spaces a copy from the Customer Area may add.
     */
    public static function normalize(mixed $prefix): string
    {
        return is_string($prefix) ? trim($prefix) : '';
    }

    /**
     * @param string $prefix A normalized prefix.
     *
     * @return bool True for an empty prefix (test environment) or a prefix that keeps the host of Adyen.
     */
    public static function isValid(string $prefix): bool
    {
        return $prefix === '' || preg_match(self::PATTERN, $prefix) === 1;
    }
}
