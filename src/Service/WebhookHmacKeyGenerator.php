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

use Adyen\AdyenException;
use Adyen\ConnectionException;
use Adyen\Environment;
use Adyen\Model\Management\Webhook;
use Adyen\Service\Management\WebhooksMerchantLevelApi;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\System\SalesChannel\SalesChannelEntity;
use Shopware\Core\System\SystemConfig\SystemConfigService;

/**
 * Webhooks are rejected without an HMAC key. On a plugin update this generates the key of the Adyen webhook of
 * every sales channel that has none, through the Management API, when the API key has the role
 * "Management API - Webhooks read and write". It never throws: the update must not fail because of it.
 */
class WebhookHmacKeyGenerator
{
    private const CONFIG_PREFIX = ConfigurationService::BUNDLE_NAME . '.config.';
    private const ENVIRONMENTS = [Environment::TEST => 'Test', Environment::LIVE => 'Live'];
    private const STOREFRONT_PATH = '/adyen/notification';
    private const STORE_API_PATH = '/store-api/adyen/notification/';
    private const WEBHOOKS_PER_PAGE = 100;
    private const MAX_WEBHOOK_PAGES = 20;

    /**
     * @var \Closure(string, string): WebhooksMerchantLevelApi Creates the API for an environment and API key.
     */
    private \Closure $webhookApiFactory;

    private SystemConfigService $systemConfigService;

    private EntityRepository $salesChannelRepository;

    private string $shopUrl;

    /**
     * @var array<string, array{webhooks: Webhook[]|null, error: string|null, hasKey: bool,
     *     reported: bool, active: bool, merchantAccount: string, environment: string}> Merchant accounts by
     *     environment, API key and account.
     */
    private array $accounts = [];

    /**
     * @var array<string, array{key: string, webhookId: string}> Keys this run saved in All Sales Channels, by
     *     environment.
     */
    private array $globalKeys = [];

    /**
     * @var string[] Problems of a single sales channel.
     */
    private array $failures = [];

    /**
     * @param string $shopUrl APP_URL of the shop: a Store API webhook must point to it or to a sales channel domain.
     */
    public function __construct(
        SystemConfigService $systemConfigService,
        EntityRepository $salesChannelRepository,
        \Closure $webhookApiFactory,
        string $shopUrl
    ) {
        $this->systemConfigService = $systemConfigService;
        $this->salesChannelRepository = $salesChannelRepository;
        $this->webhookApiFactory = $webhookApiFactory;
        $this->shopUrl = $shopUrl;
    }

    /**
     * @return array{generated: string[], failed: string[]} The sales channels with a new key, and the problems.
     */
    public function generateMissingKeys(Context $context): array
    {
        $this->accounts = [];
        $this->globalKeys = [];
        $this->failures = [];
        $generated = [];
        $failed = [];

        try {
            $criteria = (new Criteria())->addAssociation('domains');
            foreach ($this->salesChannelRepository->search($criteria, $context)->getEntities() as $salesChannel) {
                foreach (self::ENVIRONMENTS as $environment => $suffix) {
                    $result = $this->generateKey($salesChannel, $environment, $suffix);
                    if ($result !== null) {
                        $generated[] = $result;
                    }
                }
            }
        } catch (\Throwable $exception) {
            return [
                'generated' => $generated,
                'failed' => [
                    ...$this->failures,
                    'The HMAC keys of the webhooks could not be generated: ' . $exception->getMessage(),
                ],
            ];
        }

        $failed = $this->failures;

        foreach ($this->accounts as $account) {
            // Only the selected environment receives webhooks, and one webhook per merchant account is enough.
            if (!$account['active'] || $account['hasKey'] || $account['reported']) {
                continue;
            }

            $failed[] = $account['error'] ?? sprintf(
                'No active standard webhook of the merchant account %s (%s) points to this shop. Webhooks of the '
                    . 'company account are not checked: enter their HMAC key in the plugin configuration.',
                $account['merchantAccount'],
                $account['environment']
            );
        }

        return ['generated' => $generated, 'failed' => array_values(array_unique($failed))];
    }

    /**
     * @return string|null Name and environment of the sales channel if a key was generated.
     */
    private function generateKey(SalesChannelEntity $salesChannel, string $environment, string $suffix): ?string
    {
        $salesChannelId = $salesChannel->getId();
        $apiKey = $this->systemConfigService->get(self::CONFIG_PREFIX . 'apiKey' . $suffix, $salesChannelId);
        $merchantAccount = $this->systemConfigService->get(self::CONFIG_PREFIX . 'merchantAccount', $salesChannelId);
        if (!is_string($apiKey) || $apiKey === '' || !is_string($merchantAccount) || $merchantAccount === '') {
            return null;
        }

        $accountKey = $environment . "\n" . $apiKey . "\n" . $merchantAccount;
        $account = &$this->getAccount($accountKey, $environment, $merchantAccount);
        $selectedEnvironment = $this->systemConfigService->getBool(self::CONFIG_PREFIX . 'environment', $salesChannelId)
            ? Environment::LIVE
            : Environment::TEST;
        $isSelected = $selectedEnvironment === $environment;
        $account['active'] = $account['active'] || $isSelected;

        $keyName = self::CONFIG_PREFIX . 'hmac' . $suffix;
        // A sales channel with its own API key or merchant account receives the webhooks of its own webhook, so a
        // key it inherits from All Sales Channels belongs to another webhook. A key is saved where it is missing:
        // in All Sales Channels only when the sales channel sets none of these values itself.
        $ownConfig = $this->systemConfigService->getDomain(self::CONFIG_PREFIX, $salesChannelId);
        $hasOwnAccount = $this->hasOwnValue($ownConfig, self::CONFIG_PREFIX . 'apiKey' . $suffix)
            || $this->hasOwnValue($ownConfig, self::CONFIG_PREFIX . 'merchantAccount');
        $ownKey = $ownConfig[$keyName] ?? null;
        // An own row wins when the key is read, also when it is empty, so the key must replace it.
        $saveScope = $hasOwnAccount || array_key_exists($keyName, $ownConfig) ? $salesChannelId : null;
        $configuredKey = $hasOwnAccount ? $ownKey : $this->systemConfigService->get($keyName, $salesChannelId);
        // A key this run saved in All Sales Channels belongs to the webhook of another sales channel, which may not
        // be the webhook of this one.
        $sharedKey = $saveScope === null && isset($this->globalKeys[$environment])
            && $configuredKey === $this->globalKeys[$environment]['key']
            ? $this->globalKeys[$environment]
            : null;
        if ($sharedKey === null && (new WebhookHmacSignatureValidator())->isValidKey($configuredKey)) {
            $account['hasKey'] = true;

            return null;
        }

        if ($account['webhooks'] === null && $account['error'] === null) {
            $this->loadWebhooks($account, $environment, $apiKey, $merchantAccount);
        }

        $webhooks = array_values(array_filter(
            $account['webhooks'] ?? [],
            fn(Webhook $webhook): bool => $webhook->getType() === 'standard'
                && $webhook->getActive() === true
                && $this->pointsTo((string)$webhook->getUrl(), $salesChannel)
        ));
        if (count($webhooks) > 1) {
            $this->addFailure($account, $isSelected, sprintf(
                'Several active standard webhooks of the merchant account %s (%s) point to the same sales channel, '
                    . 'so the plugin cannot tell which key to use.',
                $merchantAccount,
                $environment
            ));

            return null;
        }

        if ($webhooks === []) {
            return null;
        }

        $webhookId = (string)$webhooks[0]->getId();
        if ($sharedKey !== null) {
            if ($sharedKey['webhookId'] === $webhookId) {
                return null;
            }

            $saveScope = $salesChannelId;
        }

        // Generating a key replaces the key of the webhook at Adyen. A copy of the shop, such as staging with the
        // production database, would then break the webhooks of the shop that uses the current key. The webhook is
        // read again, because another copy may have generated its key since the list was read.
        try {
            $hasKey = (string)$webhooks[0]->getHmacKeyCheckValue() !== ''
                || (string)($this->webhookApiFactory)($environment, $apiKey)
                    ->getWebhook($merchantAccount, $webhookId)
                    ->getHmacKeyCheckValue() !== '';
        } catch (\Throwable $exception) {
            $this->addFailure($account, $isSelected, sprintf(
                'The webhook %s of the merchant account %s (%s) cannot be read: %s.',
                $webhookId,
                $merchantAccount,
                $environment,
                $this->describeError($exception)
            ));

            return null;
        }

        if ($hasKey) {
            $this->addFailure($account, $isSelected, sprintf(
                'The webhook %s of the merchant account %s (%s) already has an HMAC key, which the plugin does not '
                    . 'replace because another copy of the shop may use it. Enter the key in use in the plugin '
                    . 'configuration of %s, or generate a new one for the webhook in the Customer Area, which '
                    . 'replaces it for every shop that uses this webhook.',
                $webhookId,
                $merchantAccount,
                $environment,
                $salesChannel->getName() ?? $salesChannelId
            ));

            return null;
        }

        try {
            $hmacKey = ($this->webhookApiFactory)($environment, $apiKey)
                ->generateHmacKey($merchantAccount, $webhookId)
                ->getHmacKey();
        } catch (\Throwable $exception) {
            $this->addFailure($account, $isSelected, sprintf(
                'The HMAC key of a webhook of the merchant account %s (%s) cannot be generated: %s.',
                $merchantAccount,
                $environment,
                $this->describeError($exception)
            ));

            return null;
        }

        if (!(new WebhookHmacSignatureValidator())->isValidKey($hmacKey)) {
            return null;
        }

        try {
            $this->systemConfigService->set($keyName, $hmacKey, $saveScope);
        } catch (\Throwable $exception) {
            // Adyen now has a key that nobody knows, and the next run sees that the webhook has a key.
            $this->addFailure($account, $isSelected, sprintf(
                'A new HMAC key of a webhook of the merchant account %s (%s) was generated at Adyen but cannot be '
                    . 'saved: %s Generate a new key for the webhook in the Customer Area and enter it in the plugin '
                    . 'configuration.',
                $merchantAccount,
                $environment,
                rtrim($exception->getMessage(), '.') . '.'
            ));

            return null;
        }

        if ($saveScope === null) {
            $this->globalKeys[$environment] = ['key' => $hmacKey, 'webhookId' => $webhookId];
        }
        $account['hasKey'] = true;

        return sprintf('%s (%s)', $salesChannel->getName() ?? $salesChannelId, $environment);
    }

    /**
     * A value of the sales channel itself that differs from All Sales Channels. A repeated value of All Sales
     * Channels points to the same account, whose key the sales channel can inherit.
     */
    private function hasOwnValue(array $ownConfig, string $key): bool
    {
        $value = $ownConfig[$key] ?? null;

        return !empty($value) && $value !== $this->systemConfigService->get($key);
    }

    /**
     * A problem of one sales channel. It is shown only for the selected environment, which alone receives webhooks,
     * and it replaces the message about the account.
     */
    private function addFailure(array &$account, bool $isSelected, string $message): void
    {
        if ($isSelected) {
            $account['reported'] = true;
            $this->failures[] = $message;
        }
    }

    private function &getAccount(string $accountKey, string $environment, string $merchantAccount): array
    {
        $this->accounts[$accountKey] ??= [
            'webhooks' => null,
            'error' => null,
            'hasKey' => false,
            'reported' => false,
            'active' => false,
            'merchantAccount' => $merchantAccount,
            'environment' => $environment,
        ];

        return $this->accounts[$accountKey];
    }

    /**
     * Loads the webhooks of a merchant account once, when a sales channel of it needs a key.
     */
    private function loadWebhooks(array &$account, string $environment, string $apiKey, string $merchantAccount): void
    {
        try {
            $webhookApi = ($this->webhookApiFactory)($environment, $apiKey);
            $webhooks = [];
            $page = 1;
            do {
                // Adyen returns 10 webhooks per page by default; a merchant account may have many.
                $response = $webhookApi->listAllWebhooks(
                    $merchantAccount,
                    ['queryParams' => ['pageNumber' => $page, 'pageSize' => self::WEBHOOKS_PER_PAGE]]
                );
                array_push($webhooks, ...($response->getData() ?? []));
                $page++;
            } while ($page <= min((int)$response->getPagesTotal(), self::MAX_WEBHOOK_PAGES));
            $account['webhooks'] = $webhooks;
        } catch (\Throwable $exception) {
            $account['error'] = sprintf(
                'The webhooks of the merchant account %s (%s) cannot be read: %s.',
                $merchantAccount,
                $environment,
                $this->describeError($exception)
            );
        }
    }

    private function describeError(\Throwable $exception): string
    {
        if ($exception instanceof AdyenException && in_array($exception->getCode(), [401, 403], true)) {
            return sprintf(
                'the API key needs the role "Management API - Webhooks read and write" (HTTP %d)',
                $exception->getCode()
            );
        }

        if ($exception instanceof AdyenException) {
            return sprintf('the Adyen API failed (HTTP %d)', $exception->getCode());
        }

        if ($exception instanceof ConnectionException) {
            return 'the Adyen API cannot be reached';
        }

        return 'the answer of the Adyen API cannot be read';
    }

    /**
     * The storefront route is under every domain of the sales channel; the Store API route carries its ID and must be
     * on APP_URL or a domain of the sales channel, so that a staging copy of the database with its own domains does
     * not change the key of the production webhook.
     */
    private function pointsTo(string $webhookUrl, SalesChannelEntity $salesChannel): bool
    {
        $target = self::normalise($webhookUrl);
        if ($target === null) {
            return false;
        }

        $shopHosts = [self::host($this->shopUrl)];
        foreach ($salesChannel->getDomains() ?? [] as $domain) {
            if (self::normalise(rtrim($domain->getUrl(), '/') . self::STOREFRONT_PATH) === $target) {
                return true;
            }

            $shopHosts[] = self::host($domain->getUrl());
        }

        $storeApiPath = self::STORE_API_PATH . strtolower($salesChannel->getId());

        return substr($target, -strlen($storeApiPath)) === $storeApiPath
            && in_array(self::host($webhookUrl), array_filter($shopHosts), true);
    }

    /**
     * @return string|null Host and port.
     */
    private static function host(string $url): ?string
    {
        $target = self::normalise($url);

        return $target === null ? null : explode('/', $target, 2)[0];
    }

    /**
     * @return string|null Host, port and path, without scheme, default port, query and trailing slash.
     */
    private static function normalise(string $url): ?string
    {
        $parts = parse_url($url);
        if (!is_array($parts) || empty($parts['host'])) {
            return null;
        }

        $defaultPort = ['http' => 80, 'https' => 443][strtolower($parts['scheme'] ?? '')] ?? null;
        $port = isset($parts['port']) && $parts['port'] !== $defaultPort ? ':' . $parts['port'] : '';

        return strtolower($parts['host']) . $port . rtrim(strtolower($parts['path'] ?? ''), '/');
    }
}
