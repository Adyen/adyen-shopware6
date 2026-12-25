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

namespace Adyen\Shopware\Test\Unit;

use Adyen\Shopware\Util\CheckoutStateDataValidator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class CheckoutStateDataValidatorTest extends TestCase
{
    public function testKeysOutsideTheAllowListAreRemoved(): void
    {
        $validated = (new CheckoutStateDataValidator())->getValidatedAdditionalData([
            'paymentMethod' => ['type' => 'scheme'],
            'fraudOffset' => -1000,
            'splits' => [],
            'shopperReference' => 'another-shopper',
        ]);

        $this->assertSame(['paymentMethod' => ['type' => 'scheme']], $validated);
    }

    public function testRiskDataKeepsOnlyTheClientData(): void
    {
        $validated = (new CheckoutStateDataValidator())->getValidatedAdditionalData([
            'riskData' => [
                'clientData' => 'client-data',
                'fraudOffset' => -1000,
                'profileReference' => 'other-risk-profile',
                'customFields' => ['field' => 'value'],
            ],
        ]);

        $this->assertSame(['riskData' => ['clientData' => 'client-data']], $validated);
    }

    public function testBankAccountKeepsOnlyTheFieldsOfTheRatepayComponent(): void
    {
        $validated = (new CheckoutStateDataValidator())->getValidatedAdditionalData([
            'bankAccount' => [
                'iban' => 'DE87123456781234567890',
                'ownerName' => 'A. Schneider',
                'countryCode' => 'DE',
                'bankName' => 'injected bank',
            ],
        ]);

        $this->assertSame(
            [
                'bankAccount' => [
                    'iban' => 'DE87123456781234567890',
                    'ownerName' => 'A. Schneider',
                    'countryCode' => 'DE',
                ],
            ],
            $validated
        );
    }

    public function testNestedValuesThatAreNotTextAreRemoved(): void
    {
        $validated = (new CheckoutStateDataValidator())->getValidatedAdditionalData([
            'bankAccount' => ['iban' => ['nested' => 'value'], 'ownerName' => 123, 'countryCode' => 'DE'],
            'riskData' => ['clientData' => ['nested' => 'value']],
        ]);

        self::assertSame(['bankAccount' => ['countryCode' => 'DE']], $validated);
    }

    public function testBankAccountThatIsNotAnArrayIsRemoved(): void
    {
        $validated = (new CheckoutStateDataValidator())->getValidatedAdditionalData([
            'paymentMethod' => ['type' => 'ratepay_directdebit'],
            'bankAccount' => 'DE87123456781234567890',
        ]);

        $this->assertSame(['paymentMethod' => ['type' => 'ratepay_directdebit']], $validated);
    }

    #[DataProvider('riskDataWithoutClientData')]
    public function testRiskDataWithoutClientDataIsRemoved($riskData): void
    {
        $validated = (new CheckoutStateDataValidator())->getValidatedAdditionalData([
            'paymentMethod' => ['type' => 'scheme'],
            'riskData' => $riskData,
        ]);

        $this->assertSame(['paymentMethod' => ['type' => 'scheme']], $validated);
    }

    public static function riskDataWithoutClientData(): array
    {
        return [
            'only merchant fields' => [['fraudOffset' => -1000, 'profileReference' => 'other-risk-profile']],
            'not an array' => ['client-data'],
        ];
    }

    public function testEmptyStateDataStaysEmpty(): void
    {
        $this->assertSame([], (new CheckoutStateDataValidator())->getValidatedAdditionalData([]));
    }
}
