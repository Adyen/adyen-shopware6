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

use Adyen\AdyenException;
use Adyen\Client;
use Adyen\Environment;
use Adyen\Shopware\Service\ClientService;
use Adyen\Shopware\Service\ConfigurationService;
use Adyen\Shopware\Test\Common\AdyenTestCase;
use Adyen\Shopware\Test\Common\PersonalDataTestTrait;
use Adyen\Shopware\Test\Common\RecordingLogger;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Cache\CacheItemInterface;
use Psr\Cache\CacheItemPoolInterface;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;

class ClientServiceTest extends AdyenTestCase
{
    use PersonalDataTestTrait;

    private ClientService $clientService;
    private ConfigurationService&MockObject $configurationService;
    private RecordingLogger $apiLogger;
    private RecordingLogger $genericLogger;

    protected function setUp(): void
    {
        parent::setUp();

        $moduleVersionCacheItem = $this->createMock(CacheItemInterface::class);
        $moduleVersionCacheItem->method('isHit')->willReturn(true);
        $moduleVersionCacheItem->method('get')->willReturn('5.5.0');

        $cache = $this->createMock(CacheItemPoolInterface::class);
        $cache->method('getItem')->willReturn($moduleVersionCacheItem);

        $this->configurationService = $this->getSimpleMock(ConfigurationService::class);
        $this->apiLogger = new RecordingLogger();
        $this->genericLogger = new RecordingLogger();

        $this->clientService = new ClientService(
            $this->getSimpleMock(EntityRepository::class),
            $this->genericLogger,
            $this->apiLogger,
            '6.6.10.0',
            $this->configurationService,
            $cache
        );
    }

    public function testGetApplicationInfoDescribesLibraryPluginAndPlatform(): void
    {
        $applicationInfo = $this->clientService->getApplicationInfo();

        $this->assertSame(Client::LIB_NAME, $applicationInfo->getAdyenLibrary()->getName());
        $this->assertSame(Client::LIB_VERSION, $applicationInfo->getAdyenLibrary()->getVersion());
        $this->assertNull($applicationInfo->getAdyenPaymentSource());
        $this->assertSame('adyen-shopware6', $applicationInfo->getMerchantApplication()->getName());
        $this->assertSame('5.5.0', $applicationInfo->getMerchantApplication()->getVersion());
        $this->assertSame('Shopware6', $applicationInfo->getExternalPlatform()->getName());
        $this->assertSame('6.6.10.0', $applicationInfo->getExternalPlatform()->getVersion());
        $this->assertSame('Logeecom', $applicationInfo->getExternalPlatform()->getIntegrator());
    }

    #[DataProvider('environmentProvider')]
    public function testLogRequestLogsNoPersonalData(string $environment): void
    {
        $this->configurationService->method('getEnvironment')->willReturn($environment);

        $this->clientService->logRequest(
            LogDataFilterTest::paymentsRequestWithPersonalData(),
            'v71',
            '/payments',
            'sales-channel-1'
        );

        $this->assertNoPersonalDataLogged($this->apiLogger);
        $this->assertSame('10001', $this->apiLogger->records[0]['context']['body']['reference']);
    }

    #[DataProvider('environmentProvider')]
    public function testLogResponseLogsNoPersonalData(string $environment): void
    {
        $this->configurationService->method('getEnvironment')->willReturn($environment);

        $this->clientService->logResponse([
            'additionalData' => ['shopperEmail' => 'shopper@example.com', 'cardSummary' => '1111:03/2030'],
            'pspReference' => 'PSP123',
            'resultCode' => 'Authorised',
            'merchantReference' => '10001',
        ], 'sales-channel-1');

        $this->assertNoPersonalDataLogged($this->apiLogger);
        $this->assertSame('Authorised', $this->apiLogger->records[0]['context']['body']['resultCode']);
    }

    public function testSendsLiveRequestsToTheCheckoutHostOfThePrefix(): void
    {
        $this->givenConfiguration(Environment::LIVE, " 1797a841fbb37ca7-AdyenDemo \n");

        $client = $this->clientService->getClient('sales-channel-1');

        $this->assertSame(
            'https://1797a841fbb37ca7-AdyenDemo-checkout-live.adyenpayments.com/checkout',
            $client->getConfig()->get('endpointCheckout')
        );
        $this->assertSame('1797a841fbb37ca7-AdyenDemo', $client->getConfig()->get('prefix'));
    }

    #[DataProvider('unsafePrefixProvider')]
    public function testRefusesALivePrefixThatChangesTheHost(string $prefix): void
    {
        $this->givenConfiguration(Environment::LIVE, $prefix);

        try {
            $this->clientService->getClient('sales-channel-1');
            $this->fail('A client with an unsafe live endpoint URL prefix was created.');
        } catch (AdyenException $exception) {
            $this->assertStringContainsString('live endpoint URL prefix', $exception->getMessage());
        }

        $this->assertStringContainsString('live endpoint URL prefix', $this->genericLogger->dump());
    }

    public static function unsafePrefixProvider(): array
    {
        return [
            'fragment' => ['attacker.example/#'],
            'user info' => ['user@attacker.example:443/'],
            'whole URL' => ['https://1797a841fbb37ca7-AdyenDemo'],
        ];
    }

    public function testIgnoresThePrefixInTheTestEnvironment(): void
    {
        $this->givenConfiguration(Environment::TEST, 'attacker.example/#');

        $client = $this->clientService->getClient('sales-channel-1');

        $this->assertSame(Client::ENDPOINT_CHECKOUT_TEST, $client->getConfig()->get('endpointCheckout'));
    }

    private function givenConfiguration(string $environment, string $prefix): void
    {
        $this->configurationService->method('getEnvironment')->willReturn($environment);
        $this->configurationService->method('getApiKey')->willReturn('api-key');
        $this->configurationService->method('getLiveEndpointUrlPrefix')->willReturn($prefix);
    }

    public static function environmentProvider(): array
    {
        return [
            'test' => [Environment::TEST],
            'live' => [Environment::LIVE],
        ];
    }
}
