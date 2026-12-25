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

use Adyen\Shopware\Exception\InvalidLiveEndpointUrlPrefixException;
use Adyen\Shopware\Subscriber\LiveEndpointUrlPrefixConfigSubscriber;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\System\SystemConfig\Event\BeforeSystemConfigMultipleChangedEvent;

class LiveEndpointUrlPrefixConfigSubscriberTest extends TestCase
{
    private const KEY = 'AdyenPaymentShopware6.config.liveEndpointUrlPrefix';

    #[DataProvider('invalidPrefixes')]
    public function testRejectsAnInvalidPrefix(string $prefix): void
    {
        $this->expectException(InvalidLiveEndpointUrlPrefixException::class);

        $this->save([self::KEY => $prefix, 'AdyenPaymentShopware6.config.merchantAccount' => 'MerchantECOM']);
    }

    public static function invalidPrefixes(): array
    {
        return [
            'another host' => ['attacker.example/#'],
            'user info' => ['x@attacker.example'],
            'no-break space' => ["1797a841fbb37ca7-AdyenDemo\u{00A0}"],
        ];
    }

    public function testRejectsAnInvalidPrefixUnderAKeyWithSpaces(): void
    {
        // SystemConfigService trims the key only after the event.
        $this->expectException(InvalidLiveEndpointUrlPrefixException::class);

        $this->save([' ' . self::KEY . ' ' => 'attacker.example/#']);
    }

    public function testRejectedPrefixIsAnHttp400(): void
    {
        try {
            $this->save([self::KEY => 'attacker.example/#']);
            self::fail('The prefix was accepted.');
        } catch (InvalidLiveEndpointUrlPrefixException $exception) {
            self::assertSame(400, $exception->getStatusCode());
            self::assertSame('ADYEN__INVALID_LIVE_ENDPOINT_URL_PREFIX', $exception->getErrorCode());
        }
    }

    #[DataProvider('acceptedValues')]
    public function testAcceptsAValidOrEmptyPrefix(array $values): void
    {
        $this->save($values);

        $this->addToAssertionCount(1);
    }

    public static function acceptedValues(): array
    {
        return [
            'valid prefix' => [[self::KEY => '1797a841fbb37ca7-AdyenDemo']],
            'surrounding spaces' => [[self::KEY => ' 1797a841fbb37ca7-AdyenDemo ']],
            'empty' => [[self::KEY => '']],
            'deleted' => [[self::KEY => null]],
            'other settings only' => [['AdyenPaymentShopware6.config.merchantAccount' => 'attacker.example/#']],
        ];
    }

    private function save(array $values): void
    {
        (new LiveEndpointUrlPrefixConfigSubscriber())->validate(
            new BeforeSystemConfigMultipleChangedEvent($values, null)
        );
    }
}
