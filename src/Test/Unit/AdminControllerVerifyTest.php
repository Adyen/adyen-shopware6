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

use Adyen\Shopware\Controller\AdminController;
use Adyen\Shopware\Test\Common\AdyenTestCase;
use Psr\Log\LoggerInterface;
use Shopware\Core\Framework\Validation\DataBag\RequestDataBag;

/**
 * The "Test API" button sends the values of the form, so the live endpoint URL prefix is checked before a request
 * leaves the shop.
 */
class AdminControllerVerifyTest extends AdyenTestCase
{
    /**
     * @dataProvider provideUnsafePrefixes
     */
    public function testRefusesALivePrefixThatChangesTheHost(string $prefix): void
    {
        $response = $this->createController()->check(new RequestDataBag([
            'AdyenPaymentShopware6.config.environment' => true,
            'AdyenPaymentShopware6.config.apiKeyLive' => 'api-key',
            'AdyenPaymentShopware6.config.merchantAccount' => 'MerchantECOM',
            'AdyenPaymentShopware6.config.liveEndpointUrlPrefix' => $prefix,
        ]));

        self::assertSame(
            ['success' => false, 'message' => 'adyen.liveEndpointUrlPrefix.invalidError'],
            json_decode((string)$response->getContent(), true)
        );
    }

    public static function provideUnsafePrefixes(): iterable
    {
        // Each of them would send the API key to attacker.example.
        yield 'fragment' => ['attacker.example/#'];
        yield 'query' => ['attacker.example?x='];
        yield 'user info' => ['user@attacker.example:443/'];
    }

    private function createController(): AdminController
    {
        $arguments = [];
        foreach ((new \ReflectionMethod(AdminController::class, '__construct'))->getParameters() as $parameter) {
            $arguments[] = $this->getSimpleMock((string)$parameter->getType());
        }

        return new AdminController(...$arguments);
    }
}
