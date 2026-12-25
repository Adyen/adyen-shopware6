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

use Adyen\AdyenException;
use Adyen\ConnectionException;
use Adyen\Model\Management\GenerateHmacKeyResponse;
use Adyen\Model\Management\ListWebhooksResponse;
use Adyen\Model\Management\Webhook;
use Adyen\Service\Management\WebhooksMerchantLevelApi;
use Adyen\Shopware\Service\WebhookHmacKeyGenerator;
use Adyen\Shopware\Test\Common\AdyenTestCase;
use PHPUnit\Framework\MockObject\MockObject;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\EntitySearchResult;
use Shopware\Core\System\SalesChannel\Aggregate\SalesChannelDomain\SalesChannelDomainCollection;
use Shopware\Core\System\SalesChannel\Aggregate\SalesChannelDomain\SalesChannelDomainEntity;
use Shopware\Core\System\SalesChannel\SalesChannelCollection;
use Shopware\Core\System\SalesChannel\SalesChannelEntity;
use Shopware\Core\System\SystemConfig\SystemConfigService;

class WebhookHmacKeyGeneratorTest extends AdyenTestCase
{
    private const STOREFRONT_ID = '01a1634c448270e9ba73dd7b19197377';
    private const HEADLESS_ID = '0188da0e2a8d7a7a9c84a0b3d55c7d01';
    private const NEW_KEY = '44782DEF547AAA06C910C43932B1EB0C71FC68D9D0C057550C48EC2ACF6BA056';

    /** @var array<string, mixed> Configuration of every sales channel, inherited from All Sales Channels. */
    private array $config;
    /** @var array<string, array<string, mixed>> Values a sales channel sets itself, by sales channel ID. */
    private array $ownConfig = [];
    private bool $failingSave = false;
    private array $saved = [];
    private MockObject $webhookApi;
    private array $apiCalls = [];
    private array $currentCheckValues = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->config = [
            'AdyenPaymentShopware6.config.environment' => false,
            'AdyenPaymentShopware6.config.apiKeyTest' => 'test-api-key',
            'AdyenPaymentShopware6.config.merchantAccount' => 'MerchantECOM',
        ];
        $this->webhookApi = $this->getSimpleMock(WebhooksMerchantLevelApi::class);
        $this->webhookApi->method('generateHmacKey')
            ->willReturn(new GenerateHmacKeyResponse(['hmacKey' => self::NEW_KEY]));
        $this->webhookApi->method('getWebhook')->willReturnCallback(
            fn(string $merchantAccount, string $webhookId): Webhook => new Webhook([
                'id' => $webhookId,
                'hmacKeyCheckValue' => $this->currentCheckValues[$webhookId] ?? null,
            ])
        );
    }

    public function testGeneratesTheKeyOfTheWebhookOfTheStorefront(): void
    {
        $this->givenWebhooks([
            self::webhook('W1', 'https://Shop.example.com/de/adyen/notification/'),
            self::webhook('W2', 'https://other.example.com/adyen/notification'),
        ]);
        $this->webhookApi->expects(self::once())->method('generateHmacKey')->with('MerchantECOM', 'W1');

        $result = $this->generate();

        self::assertSame([['AdyenPaymentShopware6.config.hmacTest', self::NEW_KEY, null]], $this->saved);
        self::assertSame(['Storefront (test)'], $result['generated']);
        self::assertSame([], $result['failed']);
    }

    public function testGeneratesTheKeyOfTheStoreApiWebhookOfASalesChannel(): void
    {
        $this->givenWebhooks([
            self::webhook('W1', 'https://shop.example.com/store-api/adyen/notification/' . self::HEADLESS_ID),
        ]);

        $result = $this->generate();

        self::assertSame([['AdyenPaymentShopware6.config.hmacTest', self::NEW_KEY, null]], $this->saved);
        self::assertSame(['Headless (test)'], $result['generated']);
    }

    public function testSavesTheKeyForTheSalesChannelThatHasItsOwnApiKey(): void
    {
        $this->ownConfig[self::STOREFRONT_ID] = ['AdyenPaymentShopware6.config.apiKeyTest' => 'own-test-api-key'];
        $this->givenWebhooks([self::webhook('W1', 'https://shop.example.com/de/adyen/notification')]);

        $this->generate();

        self::assertSame([['AdyenPaymentShopware6.config.hmacTest', self::NEW_KEY, self::STOREFRONT_ID]], $this->saved);
    }

    public function testDoesNotReplaceTheKeyOfAWebhookThatAlreadyHasOne(): void
    {
        $this->givenWebhooks([
            self::webhook('W1', 'https://shop.example.com/de/adyen/notification', true, 'standard', '1a2b3c'),
        ]);
        $this->webhookApi->expects(self::never())->method('generateHmacKey');

        $result = $this->generate();

        self::assertSame([], $this->saved);
        self::assertSame([], $result['generated']);
        self::assertSame(
            ['The webhook W1 of the merchant account MerchantECOM (test) already has an HMAC key, which the plugin '
                . 'does not replace because another copy of the shop may use it. Enter the key in use in the plugin '
                . 'configuration of Storefront, or generate a new one for the webhook in the Customer Area, which '
                . 'replaces it for every shop that uses this webhook.'],
            $result['failed']
        );
    }

    public function testDoesNotReplaceAKeyThatTheWebhookGotAfterTheListWasRead(): void
    {
        $this->givenWebhooks([self::webhook('W1', 'https://shop.example.com/de/adyen/notification')]);
        $this->currentCheckValues['W1'] = '1a2b3c';
        $this->webhookApi->expects(self::never())->method('generateHmacKey');

        $result = $this->generate();

        self::assertSame([], $this->saved);
        self::assertStringContainsString('The webhook W1 ', $result['failed'][0]);
    }

    public function testDoesNotGenerateWhenTheWebhookCannotBeReadAgain(): void
    {
        $this->webhookApi = $this->getSimpleMock(WebhooksMerchantLevelApi::class);
        $this->givenWebhooks([self::webhook('W1', 'https://shop.example.com/de/adyen/notification')]);
        $this->webhookApi->method('getWebhook')->willThrowException(new AdyenException('Forbidden', 403));
        $this->webhookApi->expects(self::never())->method('generateHmacKey');

        $result = $this->generate();

        self::assertSame([], $this->saved);
        self::assertSame(
            ['The webhook W1 of the merchant account MerchantECOM (test) cannot be read: the API key needs the role '
                . '"Management API - Webhooks read and write" (HTTP 403).'],
            $result['failed']
        );
    }

    public function testReportsAFailureOfAnotherSalesChannelOfAnAccountWithAnExistingKey(): void
    {
        $this->webhookApi = $this->getSimpleMock(WebhooksMerchantLevelApi::class);
        $this->givenWebhooks([
            self::webhook('W1', 'https://shop.example.com/de/adyen/notification', true, 'standard', '1a2b3c'),
            self::webhook('W2', 'https://shop.example.com/store-api/adyen/notification/' . self::HEADLESS_ID),
        ]);
        $this->webhookApi->method('getWebhook')->willReturnCallback(
            fn(string $merchantAccount, string $webhookId): Webhook => new Webhook(['id' => $webhookId])
        );
        $this->webhookApi->method('generateHmacKey')->willThrowException(new AdyenException('Forbidden', 403));

        $failed = $this->generate()['failed'];

        self::assertCount(2, $failed);
        self::assertStringContainsString('The webhook W1 ', $failed[0]);
        self::assertStringContainsString('cannot be generated', $failed[1]);
    }

    public function testSavesTheKeyForASalesChannelWithAnEmptyOwnKey(): void
    {
        // The own empty row wins over All Sales Channels when the key is read.
        $this->ownConfig[self::STOREFRONT_ID] = ['AdyenPaymentShopware6.config.hmacTest' => ''];
        $this->givenWebhooks([self::webhook('W1', 'https://shop.example.com/de/adyen/notification')]);

        $this->generate();

        self::assertSame([['AdyenPaymentShopware6.config.hmacTest', self::NEW_KEY, self::STOREFRONT_ID]], $this->saved);
    }

    public function testMatchesAWebhookUrlWithTheDefaultPort(): void
    {
        $this->givenWebhooks([self::webhook('W1', 'https://shop.example.com:443/de/adyen/notification')]);
        $this->webhookApi->expects(self::once())->method('generateHmacKey')->with('MerchantECOM', 'W1');

        $result = $this->generate();

        self::assertSame(['Storefront (test)'], $result['generated']);
    }

    public function testDoesNotTouchTheStoreApiWebhookOfAnotherShop(): void
    {
        $this->givenWebhooks([
            self::webhook('W1', 'https://production.example.com/store-api/adyen/notification/' . self::HEADLESS_ID),
        ]);
        $this->webhookApi->expects(self::never())->method('generateHmacKey');

        $this->generate();

        self::assertSame([], $this->saved);
    }

    public function testGeneratesTheLiveKeyWhenTheTestApiCannotBeReached(): void
    {
        $this->config['AdyenPaymentShopware6.config.environment'] = true;
        $this->config['AdyenPaymentShopware6.config.apiKeyLive'] = 'live-api-key';
        $liveApi = $this->getSimpleMock(WebhooksMerchantLevelApi::class);
        $liveApi->method('listAllWebhooks')->willReturn(new ListWebhooksResponse([
            'data' => [self::webhook('W1', 'https://shop.example.com/de/adyen/notification')],
        ]));
        $liveApi->method('generateHmacKey')->willReturn(new GenerateHmacKeyResponse(['hmacKey' => self::NEW_KEY]));
        $this->webhookApi->method('listAllWebhooks')
            ->willThrowException(new ConnectionException('Could not connect to Adyen'));

        $result = $this->generate(['live' => $liveApi]);

        self::assertSame([['AdyenPaymentShopware6.config.hmacLive', self::NEW_KEY, null]], $this->saved);
        self::assertSame(['Storefront (live)'], $result['generated']);
    }

    /**
     * @dataProvider provideSalesChannelOrders
     */
    public function testDoesNotUseTheKeyOfAnotherMerchantAccount(bool $headlessFirst): void
    {
        $this->ownConfig[self::HEADLESS_ID] = ['AdyenPaymentShopware6.config.merchantAccount' => 'MerchantB'];
        $this->webhookApi->method('listAllWebhooks')->willReturnCallback(
            fn(string $merchantAccount) => new ListWebhooksResponse(['data' => [
                $merchantAccount === 'MerchantECOM'
                    ? self::webhook('WA', 'https://shop.example.com/de/adyen/notification')
                    : self::webhook('WB', 'https://shop.example.com/store-api/adyen/notification/' . self::HEADLESS_ID),
            ]])
        );
        $this->webhookApi->expects(self::exactly(2))->method('generateHmacKey');

        $this->generate([], $headlessFirst);

        self::assertEqualsCanonicalizing([
            ['AdyenPaymentShopware6.config.hmacTest', self::NEW_KEY, null],
            ['AdyenPaymentShopware6.config.hmacTest', self::NEW_KEY, self::HEADLESS_ID],
        ], $this->saved);
    }

    /**
     * @dataProvider provideSalesChannelOrders
     */
    public function testGivesEverySalesChannelTheKeyOfItsOwnWebhook(bool $headlessFirst): void
    {
        $keys = ['WA' => self::NEW_KEY, 'WB' => 'AABBCCDD'];
        $this->webhookApi = $this->getSimpleMock(WebhooksMerchantLevelApi::class);
        $this->webhookApi->method('generateHmacKey')->willReturnCallback(
            fn(string $merchantAccount, string $webhookId)
                => new GenerateHmacKeyResponse(['hmacKey' => $keys[$webhookId]])
        );
        $this->givenWebhooks([
            self::webhook('WA', 'https://shop.example.com/de/adyen/notification'),
            self::webhook('WB', 'https://shop.example.com/store-api/adyen/notification/' . self::HEADLESS_ID),
        ]);

        $this->generate([], $headlessFirst);

        $key = 'AdyenPaymentShopware6.config.hmacTest';
        $read = fn(string $salesChannelId) => !empty($this->ownConfig[$salesChannelId][$key])
            ? $this->ownConfig[$salesChannelId][$key]
            : $this->config[$key];
        self::assertSame(self::NEW_KEY, $read(self::STOREFRONT_ID));
        self::assertSame('AABBCCDD', $read(self::HEADLESS_ID));
    }

    public function testSharesTheGeneratedKeyWithASalesChannelOfTheSameWebhook(): void
    {
        $this->givenWebhooks([self::webhook('W1', 'https://shop.example.com/de/adyen/notification')]);
        $this->webhookApi->expects(self::once())->method('generateHmacKey');

        $this->generate();

        self::assertSame([['AdyenPaymentShopware6.config.hmacTest', self::NEW_KEY, null]], $this->saved);
    }

    public function testReportsSeveralWebhooksOfTheShop(): void
    {
        $this->givenWebhooks([
            self::webhook('W1', 'https://shop.example.com/de/adyen/notification'),
            self::webhook('W2', 'https://shop.example.com/de/adyen/notification/'),
        ]);
        $this->webhookApi->expects(self::never())->method('generateHmacKey');

        self::assertSame(
            ['Several active standard webhooks of the merchant account MerchantECOM (test) point to the same sales '
                . 'channel, so the plugin cannot tell which key to use.'],
            $this->generate()['failed']
        );
    }

    public function testReportsAKeyThatCannotBeGenerated(): void
    {
        $this->webhookApi = $this->getSimpleMock(WebhooksMerchantLevelApi::class);
        $this->givenWebhooks([self::webhook('W1', 'https://shop.example.com/de/adyen/notification')]);
        $this->webhookApi->method('generateHmacKey')->willThrowException(new AdyenException('Forbidden', 403));

        self::assertSame(
            ['The HMAC key of a webhook of the merchant account MerchantECOM (test) cannot be generated: the API key '
                . 'needs the role "Management API - Webhooks read and write" (HTTP 403).'],
            $this->generate()['failed']
        );
    }

    public function testReportsAKeyThatCannotBeSaved(): void
    {
        $this->failingSave = true;
        $this->givenWebhooks([self::webhook('W1', 'https://shop.example.com/de/adyen/notification')]);

        $result = $this->generate();

        self::assertSame([], $result['generated']);
        self::assertSame(
            ['A new HMAC key of a webhook of the merchant account MerchantECOM (test) was generated at Adyen but '
                . 'cannot be saved: The key is managed by the static configuration. Generate a new key for the '
                . 'webhook in the Customer Area and enter it in the plugin configuration.'],
            $result['failed']
        );
    }

    public static function provideSalesChannelOrders(): iterable
    {
        yield 'storefront first' => [false];
        yield 'headless first' => [true];
    }

    public function testKeepsTheValidKeyOfAllSalesChannelsWhenASalesChannelHasAnInvalidOwnKey(): void
    {
        $this->config['AdyenPaymentShopware6.config.hmacTest'] = 'AB12';
        $this->ownConfig[self::STOREFRONT_ID] = ['AdyenPaymentShopware6.config.hmacTest' => 'abc '];
        $this->givenWebhooks([self::webhook('W1', 'https://shop.example.com/de/adyen/notification')]);

        $this->generate();

        self::assertSame([['AdyenPaymentShopware6.config.hmacTest', self::NEW_KEY, self::STOREFRONT_ID]], $this->saved);
    }

    public function testGoesOnWhenTheWebhooksOfAnAccountCannotBeRead(): void
    {
        $this->config['AdyenPaymentShopware6.config.environment'] = true;
        $this->config['AdyenPaymentShopware6.config.apiKeyLive'] = 'live-api-key';
        $liveApi = $this->getSimpleMock(WebhooksMerchantLevelApi::class);
        $liveApi->method('listAllWebhooks')->willReturn(new ListWebhooksResponse([
            'data' => [self::webhook('W1', 'https://shop.example.com/de/adyen/notification')],
        ]));
        $liveApi->method('generateHmacKey')->willReturn(new GenerateHmacKeyResponse(['hmacKey' => self::NEW_KEY]));
        $this->webhookApi->method('listAllWebhooks')
            ->willThrowException(new \InvalidArgumentException('Invalid value for encryptionProtocol'));

        $result = $this->generate(['live' => $liveApi]);

        self::assertSame(['Storefront (live)'], $result['generated']);
    }

    public function testReadsEveryPageOfWebhooks(): void
    {
        $this->webhookApi->expects(self::exactly(2))->method('listAllWebhooks')
            ->willReturnCallback(function (string $merchantAccount, array $requestOptions): ListWebhooksResponse {
                $page = $requestOptions['queryParams']['pageNumber'];
                self::assertSame(100, $requestOptions['queryParams']['pageSize']);

                return new ListWebhooksResponse([
                    'pagesTotal' => 2,
                    'data' => $page === 1
                        ? [self::webhook('W1', 'https://other.example.com/adyen/notification')]
                        : [self::webhook('W2', 'https://shop.example.com/de/adyen/notification')],
                ]);
            });
        $this->webhookApi->expects(self::once())->method('generateHmacKey')->with('MerchantECOM', 'W2');

        self::assertSame(['Storefront (test)'], $this->generate()['generated']);
    }

    public function testKeepsAConfiguredKey(): void
    {
        $this->config['AdyenPaymentShopware6.config.hmacTest'] = 'AB12';
        $this->webhookApi->expects(self::never())->method('listAllWebhooks');

        self::assertSame(['generated' => [], 'failed' => []], $this->generate());
        self::assertSame([], $this->saved);
    }

    public function testSkipsAnEnvironmentWithoutApiKey(): void
    {
        unset($this->config['AdyenPaymentShopware6.config.apiKeyTest']);

        self::assertSame(['generated' => [], 'failed' => []], $this->generate());
        self::assertSame([], $this->apiCalls);
    }

    public function testGeneratesTheKeyOfTheLiveWebhookWithTheLiveApiKey(): void
    {
        $this->config['AdyenPaymentShopware6.config.environment'] = true;
        $this->config['AdyenPaymentShopware6.config.apiKeyLive'] = 'live-api-key';
        unset($this->config['AdyenPaymentShopware6.config.apiKeyTest']);
        $this->givenWebhooks([self::webhook('W1', 'https://shop.example.com/de/adyen/notification')]);

        $result = $this->generate();

        self::assertSame([['live', 'live-api-key']], array_unique($this->apiCalls, SORT_REGULAR));
        self::assertSame([['AdyenPaymentShopware6.config.hmacLive', self::NEW_KEY, null]], $this->saved);
        self::assertSame(['Storefront (live)'], $result['generated']);
    }

    public function testReportsAMerchantAccountWithoutAWebhookOfTheShop(): void
    {
        $this->givenWebhooks([self::webhook('W1', 'https://other.example.com/adyen/notification')]);

        $result = $this->generate();

        self::assertSame([], $this->saved);
        self::assertSame(
            ['No active standard webhook of the merchant account MerchantECOM (test) points to this shop. Webhooks '
                . 'of the company account are not checked: enter their HMAC key in the plugin configuration.'],
            $result['failed']
        );
    }

    public function testDoesNotReportAWebhookOfAnEnvironmentThatIsNotSelected(): void
    {
        $this->config['AdyenPaymentShopware6.config.environment'] = true;
        $this->config['AdyenPaymentShopware6.config.hmacLive'] = 'AB12';
        $this->givenWebhooks([]);

        self::assertSame(['generated' => [], 'failed' => []], $this->generate());
    }

    public function testIgnoresInactiveAndOtherWebhooks(): void
    {
        $this->givenWebhooks([
            self::webhook('W1', 'https://shop.example.com/de/adyen/notification', false),
            self::webhook('W2', 'https://shop.example.com/de/adyen/notification', true, 'merchant-report'),
        ]);

        $result = $this->generate();

        self::assertSame([], $this->saved);
        self::assertCount(1, $result['failed']);
    }

    public function testKeepsTheGlobalKeyForASalesChannelWithItsOwnAccount(): void
    {
        $this->config['AdyenPaymentShopware6.config.hmacTest'] = 'AB12';
        $this->ownConfig[self::HEADLESS_ID] = ['AdyenPaymentShopware6.config.merchantAccount' => 'MerchantB'];
        $this->givenWebhooks([
            self::webhook('WB', 'https://shop.example.com/store-api/adyen/notification/' . self::HEADLESS_ID),
        ]);

        $this->generate();

        self::assertSame([['AdyenPaymentShopware6.config.hmacTest', self::NEW_KEY, self::HEADLESS_ID]], $this->saved);
        self::assertSame('AB12', $this->config['AdyenPaymentShopware6.config.hmacTest']);
    }

    public function testAFailureOfTheOtherEnvironmentDoesNotHideAMissingWebhook(): void
    {
        // The headless sales channel works live, so only its live webhooks matter.
        $this->ownConfig[self::HEADLESS_ID] = ['AdyenPaymentShopware6.config.environment' => true];
        $this->givenWebhooks([
            self::webhook(
                'WH',
                'https://shop.example.com/store-api/adyen/notification/' . self::HEADLESS_ID,
                true,
                'standard',
                '1a2b3c'
            ),
        ]);

        self::assertSame(
            ['No active standard webhook of the merchant account MerchantECOM (test) points to this shop. Webhooks '
                . 'of the company account are not checked: enter their HMAC key in the plugin configuration.'],
            $this->generate()['failed']
        );
    }

    public function testTreatsAnAccountThatRepeatsTheGlobalOneAsInherited(): void
    {
        $this->config['AdyenPaymentShopware6.config.hmacTest'] = 'AB12';
        $this->ownConfig[self::STOREFRONT_ID] = [
            'AdyenPaymentShopware6.config.apiKeyTest' => 'test-api-key',
            'AdyenPaymentShopware6.config.merchantAccount' => 'MerchantECOM',
        ];
        $this->givenWebhooks([
            self::webhook('W1', 'https://shop.example.com/de/adyen/notification', true, 'standard', '1a2b3c'),
        ]);
        $this->webhookApi->expects(self::never())->method('generateHmacKey');

        $result = $this->generate();

        self::assertSame([], $this->saved);
        self::assertSame([], $result['failed']);
    }

    public function testReportsAnApiKeyWithoutTheWebhookRole(): void
    {
        $this->webhookApi->method('listAllWebhooks')->willThrowException(new AdyenException('Forbidden', 403));

        $result = $this->generate();

        self::assertSame([], $this->saved);
        self::assertSame(
            ['The webhooks of the merchant account MerchantECOM (test) cannot be read: the API key needs the role '
                . '"Management API - Webhooks read and write" (HTTP 403).'],
            $result['failed']
        );
    }

    public function testReportsAFailureInsteadOfThrowing(): void
    {
        $repository = $this->getSimpleMock(EntityRepository::class);
        $repository->method('search')->willThrowException(new \RuntimeException('database is gone'));

        $result = (new WebhookHmacKeyGenerator(
            $this->getSimpleMock(SystemConfigService::class),
            $repository,
            fn() => $this->webhookApi,
            'https://shop.example.com'
        ))->generateMissingKeys(Context::createDefaultContext());

        self::assertSame([], $result['generated']);
        self::assertSame(['The HMAC keys of the webhooks could not be generated: database is gone'], $result['failed']);
    }

    /**
     * @param array<string, WebhooksMerchantLevelApi> $apis The API of an environment, by default $this->webhookApi.
     */
    private function generate(array $apis = [], bool $headlessFirst = false): array
    {
        $systemConfig = $this->getSimpleMock(SystemConfigService::class);
        // Like SystemConfigLoader, which keeps one row per key: an own row of the sales channel wins, also when
        // its value is empty.
        $systemConfig->method('get')->willReturnCallback(
            fn(string $key, ?string $salesChannelId = null) => array_key_exists(
                $key,
                $this->ownConfig[$salesChannelId] ?? []
            )
                ? $this->ownConfig[$salesChannelId][$key]
                : $this->config[$key] ?? null
        );
        $systemConfig->method('getBool')->willReturnCallback(
            fn(string $key, ?string $salesChannelId = null) => (bool)(
                $this->ownConfig[$salesChannelId][$key] ?? $this->config[$key] ?? false
            )
        );
        $systemConfig->method('getDomain')->willReturnCallback(
            fn(string $domain, ?string $salesChannelId) => $this->ownConfig[$salesChannelId] ?? []
        );
        $systemConfig->method('set')->willReturnCallback(function (string $key, $value, ?string $salesChannelId): void {
            if ($this->failingSave) {
                throw new \RuntimeException('The key is managed by the static configuration.');
            }

            $this->saved[] = [$key, $value, $salesChannelId];
            if ($salesChannelId === null) {
                $this->config[$key] = $value;
            } else {
                $this->ownConfig[$salesChannelId][$key] = $value;
            }
        });

        $repository = $this->getSimpleMock(EntityRepository::class);
        $channels = [
            self::salesChannel(self::STOREFRONT_ID, 'Storefront', ['https://shop.example.com/de', 'http://localhost']),
            self::salesChannel(self::HEADLESS_ID, 'Headless', []),
        ];
        $channels = new SalesChannelCollection($headlessFirst ? array_reverse($channels) : $channels);
        $repository->method('search')->willReturn(
            new EntitySearchResult('sales_channel', 2, $channels, null, new Criteria(), Context::createDefaultContext())
        );

        return (new WebhookHmacKeyGenerator(
            $systemConfig,
            $repository,
            function (string $environment, string $apiKey) use ($apis): WebhooksMerchantLevelApi {
                $this->apiCalls[] = [$environment, $apiKey];

                return $apis[$environment] ?? $this->webhookApi;
            },
            'https://shop.example.com'
        ))->generateMissingKeys(Context::createDefaultContext());
    }

    private function givenWebhooks(array $webhooks): void
    {
        $this->webhookApi->method('listAllWebhooks')->willReturn(new ListWebhooksResponse(['data' => $webhooks]));
    }

    private static function webhook(
        string $id,
        string $url,
        bool $active = true,
        string $type = 'standard',
        ?string $hmacKeyCheckValue = null
    ): Webhook {
        return new Webhook([
            'id' => $id,
            'url' => $url,
            'active' => $active,
            'type' => $type,
            'hmacKeyCheckValue' => $hmacKeyCheckValue,
        ]);
    }

    private static function salesChannel(string $id, string $name, array $urls): SalesChannelEntity
    {
        $domains = new SalesChannelDomainCollection();
        foreach ($urls as $index => $url) {
            $domain = new SalesChannelDomainEntity();
            $domain->setId($id . $index);
            $domain->setUrl($url);
            $domains->add($domain);
        }

        $salesChannel = new SalesChannelEntity();
        $salesChannel->setId($id);
        $salesChannel->setName($name);
        $salesChannel->setDomains($domains);

        return $salesChannel;
    }
}
