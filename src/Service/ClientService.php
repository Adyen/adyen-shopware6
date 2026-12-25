<?php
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
 * Copyright (c) 2020 Adyen B.V.
 * This file is open source and available under the MIT license.
 * See the LICENSE file for more info.
 *
 * Author: Adyen <shopware@adyen.com>
 */

namespace Adyen\Shopware\Service;

use Adyen\AdyenException;
use Adyen\Client;
use Adyen\Environment;
use Adyen\Model\Checkout\ApplicationInfo;
use Adyen\Model\Checkout\CommonField;
use Adyen\Model\Checkout\ExternalPlatform;
use Adyen\Shopware\Util\LogDataFilter;
use Psr\Log\LoggerInterface;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
use Shopware\Core\Framework\Plugin\PluginEntity;
use Psr\Cache\CacheItemPoolInterface;

class ClientService
{
    const MERCHANT_APPLICATION_NAME = 'adyen-shopware6';
    const EXTERNAL_PLATFORM_NAME = 'Shopware6';
    const EXTERNAL_PLATFORM_INTEGRATOR = 'Logeecom';
    const MODULE_VERSION_CACHE_TAG = 'adyen_module_version';

    /**
     * @var ConfigurationService
     */
    private ConfigurationService $configurationService;

    /**
     * @var LoggerInterface
     */
    private LoggerInterface $genericLogger;

    /**
     * @var LoggerInterface
     */
    private LoggerInterface $apiLogger;

    /**
     * @var string
     */
    private string $shopwareVersion;

    /**
     * @var EntityRepository
     */
    private EntityRepository $pluginRepository;

    /**
     * @var CacheItemPoolInterface
     */
    private CacheItemPoolInterface $cache;

    /**
     * Client constructor.
     *
     * @param EntityRepository $pluginRepository
     * @param LoggerInterface $genericLogger
     * @param LoggerInterface $apiLogger
     * @param string $shopwareVersion
     * @param ConfigurationService $configurationService
     * @param CacheItemPoolInterface $cache
     */
    public function __construct(
        EntityRepository $pluginRepository,
        LoggerInterface $genericLogger,
        LoggerInterface $apiLogger,
        string $shopwareVersion,
        ConfigurationService $configurationService,
        CacheItemPoolInterface $cache
    ) {
        $this->pluginRepository = $pluginRepository;
        $this->configurationService = $configurationService;
        $this->genericLogger = $genericLogger;
        $this->apiLogger = $apiLogger;
        $this->cache = $cache;
        $this->shopwareVersion = $shopwareVersion;
    }

    /**
     * @param $salesChannelId
     *
     * @return Client
     *
     * @throws AdyenException
     */
    public function getClient($salesChannelId): Client
    {
        // Checked outside the try block: in the live environment it returns no client, which callers cannot handle.
        $liveEndpointUrlPrefix = empty($salesChannelId) ? '' : LiveEndpointUrlPrefix::normalize(
            $this->configurationService->getLiveEndpointUrlPrefix($salesChannelId)
        );
        if (!empty($salesChannelId)
            && $this->configurationService->getEnvironment($salesChannelId) === Environment::LIVE
            && !LiveEndpointUrlPrefix::isValid($liveEndpointUrlPrefix)
        ) {
            $message = 'The live endpoint URL prefix is invalid: it can contain only letters, digits and hyphens. '
                . 'Copy it from your live Customer Area > Developers > API URLs > Prefix.';
            $this->genericLogger->error($message, ['salesChannelId' => $salesChannelId]);

            throw new AdyenException($message);
        }

        try {
            if (empty($salesChannelId)) {
                throw new AdyenException('The sales channel ID has not been configured.');
            }
            $environment = $this->configurationService->getEnvironment($salesChannelId);
            $apiKey = $this->configurationService->getApiKey($salesChannelId);

            $client = new Client();
            $client->setXApiKey($apiKey);
            $client->setMerchantApplication(self::MERCHANT_APPLICATION_NAME, $this->getModuleVersion());
            $client->setExternalPlatform(self::EXTERNAL_PLATFORM_NAME, $this->shopwareVersion);
            $client->setEnvironment($environment, $liveEndpointUrlPrefix !== '' ? $liveEndpointUrlPrefix : null);

            return $client;
        } catch (\Exception $e) {
            $this->genericLogger->error($e->getMessage());
            if ($this->configurationService->getEnvironment($salesChannelId) === Environment::TEST) {
                throw $e;
            }
        }
    }

    /**
     * @return ApplicationInfo
     */
    public function getApplicationInfo(): ApplicationInfo
    {
        $moduleVersion = $this->getModuleVersion();

        return new ApplicationInfo([
            'adyenLibrary' => new CommonField([
                'name' => Client::LIB_NAME,
                'version' => Client::LIB_VERSION,
            ]),
            'externalPlatform' => new ExternalPlatform([
                'name' => self::EXTERNAL_PLATFORM_NAME,
                'version' => $this->shopwareVersion,
                'integrator' => self::EXTERNAL_PLATFORM_INTEGRATOR,
            ]),
            'merchantApplication' => new CommonField([
                'name' => self::MERCHANT_APPLICATION_NAME,
                'version' => $moduleVersion,
            ]),
        ]);
    }

    /**
     * Get adyen module's version from cache if exists or from PluginEntity
     * Stores the module version in the cache when empty
     *
     * @return string
     */
    public function getModuleVersion(): string
    {
        try {
            $moduleVersionCacheItem = $this->cache->getItem(self::MODULE_VERSION_CACHE_TAG);
        } catch (\Psr\Cache\InvalidArgumentException $e) {
            $this->genericLogger->error($e->getMessage());
        }

        //Prefer the cached module version
        if (!$moduleVersionCacheItem->isHit() || !$moduleVersionCacheItem->get()) {
            /** @var PluginEntity $pluginEntity */
            $pluginEntity = $this->pluginRepository->search(
                (new Criteria())->addFilter(new EqualsFilter('name', ConfigurationService::BUNDLE_NAME)),
                Context::createDefaultContext()
            )->first();
            $pluginVersion = $pluginEntity->getVersion();
            $moduleVersionCacheItem->set($pluginVersion);
            $this->cache->save($moduleVersionCacheItem);
        } else {
            $pluginVersion = $moduleVersionCacheItem->get();
        }

        if (empty($pluginVersion)) {
            $this->genericLogger->error('Adyen plugin version is not available');
            return "NA";
        }

        return $pluginVersion;
    }

    /**
     * @param array $request
     * @param string $apiVersion
     * @param string $endpoint
     * @param string $salesChannelId
     *
     * @return void
     */
    public function logRequest(array $request, string $apiVersion, string $endpoint, string $salesChannelId): void
    {
        $context = ['apiVersion' => $apiVersion];

        if ($this->configurationService->getEnvironment($salesChannelId) !== Environment::TEST) {
            $context['livePrefix'] = $this->configurationService->getLiveEndpointUrlPrefix($salesChannelId);
        }

        // The full body is not logged in TEST either: test shops are often run with copies of real customer data.
        $context['body'] = LogDataFilter::filterPayload($request);

        $this->apiLogger->info('Request to Adyen API ' . $endpoint, $context);
    }

    /**
     * @param array $response
     * @param string $salesChannelId
     *
     * @return void
     */
    public function logResponse(array $response, string $salesChannelId): void
    {
        $this->apiLogger->info('Response from Adyen API', ['body' => LogDataFilter::filterPayload($response)]);
    }
}
