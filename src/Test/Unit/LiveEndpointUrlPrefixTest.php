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

use Adyen\Shopware\Service\LiveEndpointUrlPrefix;
use PHPUnit\Framework\TestCase;

/**
 * The prefix becomes the first part of the host name [prefix]-checkout-live.adyenpayments.com, so it may hold only
 * what a host name label holds. The cases follow the check of the Adyen Java library (adyen-java-api-library #2113).
 */
class LiveEndpointUrlPrefixTest extends TestCase
{
    /**
     * @dataProvider provideValidPrefixes
     */
    public function testAcceptsAPrefixOfAdyen(string $prefix): void
    {
        self::assertTrue(LiveEndpointUrlPrefix::isValid($prefix));
    }

    public static function provideValidPrefixes(): iterable
    {
        yield 'example of the Adyen documentation' => ['1797a841fbb37ca7-AdyenDemo'];
        yield 'company name with digits' => ['f880fb1f8a16d0b6-1boxoffice'];
        yield 'several hyphens' => ['123456789-my-company'];
        yield 'empty, for the test environment' => [''];
    }

    /**
     * @dataProvider provideInvalidPrefixes
     */
    public function testRejectsAPrefixThatChangesOrBreaksTheHost(string $prefix): void
    {
        self::assertFalse(LiveEndpointUrlPrefix::isValid($prefix));
    }

    public static function provideInvalidPrefixes(): iterable
    {
        yield 'fragment' => ['attacker.example/#'];
        yield 'query' => ['attacker.example?x='];
        yield 'path' => ['attacker.example/path'];
        yield 'user info' => ['user@attacker.example:443/'];
        yield 'at sign' => ['evil@example'];
        yield 'port' => ['attacker.example:443'];
        yield 'dot' => ['attacker.example'];
        yield 'backslash' => ['attacker.example\\x'];
        yield 'encoded slash' => ['evil%2Fexample'];
        yield 'whole URL' => ['https://1797a841fbb37ca7-AdyenDemo'];
        yield 'space inside' => ['prefix with space'];
        yield 'new line' => ["prefix\nnext-line"];
        yield 'underscore' => ['0123456789abcdef-Company_Name'];
        yield 'leading hyphen' => ['-0123456789abcdef-Company'];
        yield 'trailing hyphen' => ['0123456789abcdef-Company-'];
        yield 'double hyphen' => ['0123456789abcdef--Company'];
        yield 'only hyphens' => ['---'];
        yield 'no-break space copied from a web page' => ["1797a841fbb37ca7-AdyenDemo\u{00A0}"];
        yield 'letter outside ASCII' => ['1797a841fbb37ca7-Ädyen'];
        yield 'NUL inside' => ["abc\0evil"];
    }

    public function testRemovesSpacesAroundACopiedPrefix(): void
    {
        self::assertSame(
            '1797a841fbb37ca7-AdyenDemo',
            LiveEndpointUrlPrefix::normalize(" 1797a841fbb37ca7-AdyenDemo \n")
        );
    }

    /**
     * @dataProvider provideEmptyValues
     *
     * @param mixed $value
     */
    public function testTreatsAMissingPrefixAsEmpty($value): void
    {
        self::assertSame('', LiveEndpointUrlPrefix::normalize($value));
    }

    public static function provideEmptyValues(): iterable
    {
        yield 'not configured' => [null];
        yield 'not a string' => [['a']];
        yield 'spaces' => ['   '];
    }
}
