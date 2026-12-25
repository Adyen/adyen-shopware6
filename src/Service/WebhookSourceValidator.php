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

use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\ItemInterface;

/**
 * Checks that a webhook request comes from an address of Adyen.
 */
class WebhookSourceValidator
{
    private const CACHE_KEY = 'adyen_webhook_source_addresses';

    /**
     * Adyen recommends to resolve the addresses every hour.
     */
    private const CACHE_LIFETIME_SECONDS = 3600;

    private CacheInterface $cache;

    private AdyenWebhookHostResolver $hostResolver;

    public function __construct(CacheInterface $cache, AdyenWebhookHostResolver $hostResolver)
    {
        $this->cache = $cache;
        $this->hostResolver = $hostResolver;
    }

    /**
     * @param string|null $clientIp Address of the client, as Request::getClientIp() returns it.
     *
     * @return bool False also when the addresses of Adyen cannot be resolved.
     */
    public function isAdyenAddress(?string $clientIp): bool
    {
        $clientAddress = self::toBinary($clientIp);
        if ($clientAddress === null) {
            return false;
        }

        try {
            $adyenAddresses = $this->cache->get(self::CACHE_KEY, function (ItemInterface $item): array {
                $addresses = $this->hostResolver->resolve();
                if ($addresses === []) {
                    // Thrown so that the cache keeps no result and the next webhook resolves the host again.
                    throw new \RuntimeException('The webhook host of Adyen does not resolve.');
                }
                $item->expiresAfter(self::CACHE_LIFETIME_SECONDS);

                return $addresses;
            });
        } catch (\RuntimeException $exception) {
            return false;
        }

        foreach ($adyenAddresses as $adyenAddress) {
            if (self::toBinary($adyenAddress) === $clientAddress) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return string|null Binary form of the address; an IPv4 address mapped to IPv6 is given as IPv4.
     */
    private static function toBinary(?string $address): ?string
    {
        $binary = is_string($address) ? @inet_pton($address) : false;
        if ($binary === false) {
            return null;
        }

        if (strlen($binary) === 16 && strncmp($binary, str_repeat("\0", 10) . "\xff\xff", 12) === 0) {
            return substr($binary, 12);
        }

        return $binary;
    }
}
