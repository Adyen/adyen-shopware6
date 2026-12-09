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
use Psr\Log\LoggerInterface;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;

class ClientServiceTest extends AdyenTestCase
{
    use PersonalDataTestTrait;

    private ClientService $clientService;
    private ConfigurationService&MockObject $configurationService;
    private RecordingLogger $apiLogger;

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

        $this->clientService = new ClientService(
            $this->getSimpleMock(EntityRepository::class),
            $this->createMock(LoggerInterface::class),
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

    public static function environmentProvider(): array
    {
        return [
            'test' => [Environment::TEST],
            'live' => [Environment::LIVE],
        ];
    }
}
