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

use Adyen\Shopware\Service\AdyenWebhookHostResolver;
use Adyen\Shopware\Service\WebhookSourceValidator;
use Adyen\Shopware\Test\Common\AdyenTestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;

class WebhookSourceValidatorTest extends AdyenTestCase
{
    private const ADYEN_ADDRESSES = ['82.199.90.162', '147.12.16.11', '2a02:a40:1:2::10'];

    /**
     * @dataProvider provideAdyenAddresses
     */
    public function testAcceptsAnAddressOfAdyen(string $clientIp): void
    {
        self::assertTrue($this->createValidator(self::ADYEN_ADDRESSES)->isAdyenAddress($clientIp));
    }

    public static function provideAdyenAddresses(): iterable
    {
        yield 'IPv4' => ['147.12.16.11'];
        yield 'IPv6' => ['2a02:a40:1:2:0:0:0:10'];
        yield 'IPv4 mapped to IPv6' => ['::ffff:82.199.90.162'];
    }

    /**
     * @dataProvider provideOtherAddresses
     */
    public function testRejectsAnyOtherAddress(?string $clientIp): void
    {
        self::assertFalse($this->createValidator(self::ADYEN_ADDRESSES)->isAdyenAddress($clientIp));
    }

    public static function provideOtherAddresses(): iterable
    {
        yield 'other IPv4' => ['147.12.16.12'];
        yield 'other IPv6' => ['2a02:a40:1:2::11'];
        yield 'no address' => [null];
        yield 'not an address' => ['out.adyen.com'];
    }

    public function testRejectsEveryAddressWhenTheDomainDoesNotResolve(): void
    {
        self::assertFalse($this->createValidator([])->isAdyenAddress('82.199.90.162'));
    }

    public function testResolvesTheDomainOnceForManyWebhooks(): void
    {
        $resolver = $this->getSimpleMock(AdyenWebhookHostResolver::class);
        $resolver->expects(self::once())->method('resolve')->willReturn(self::ADYEN_ADDRESSES);
        $validator = new WebhookSourceValidator(new ArrayAdapter(), $resolver);

        self::assertTrue($validator->isAdyenAddress('82.199.90.162'));
        self::assertFalse($validator->isAdyenAddress('10.0.0.1'));
    }

    public function testResolvesTheDomainAgainAfterAFailedLookup(): void
    {
        $resolver = $this->getSimpleMock(AdyenWebhookHostResolver::class);
        $resolver->expects(self::exactly(2))->method('resolve')
            ->willReturnOnConsecutiveCalls([], self::ADYEN_ADDRESSES);
        $validator = new WebhookSourceValidator(new ArrayAdapter(), $resolver);

        self::assertFalse($validator->isAdyenAddress('82.199.90.162'));
        self::assertTrue($validator->isAdyenAddress('82.199.90.162'));
    }

    private function createValidator(array $addresses): WebhookSourceValidator
    {
        $resolver = $this->getSimpleMock(AdyenWebhookHostResolver::class);
        $resolver->method('resolve')->willReturn($addresses);

        return new WebhookSourceValidator(new ArrayAdapter(), $resolver);
    }
}
