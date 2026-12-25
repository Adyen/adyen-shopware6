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

use Adyen\Shopware\AdyenPaymentShopware6;
use Adyen\Shopware\Test\Common\AdyenTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\EntitySearchResult;
use Shopware\Core\Framework\Migration\MigrationCollection;
use Shopware\Core\Framework\Plugin\Context\UpdateContext;
use Shopware\Core\System\SalesChannel\SalesChannelCollection;
use Shopware\Core\System\SystemConfig\SystemConfigService;
use Symfony\Component\DependencyInjection\ContainerInterface;

class PluginUpdateWebhookNoticeTest extends AdyenTestCase
{
    private array $notifications = [];
    private bool $repositoryAvailable = true;

    public function testTellsAboutTheSourceIpCheckWhenUpdatingFromAVersionWithoutIt(): void
    {
        $this->update('4.9.5', false);

        self::assertCount(1, $this->notifications);
        self::assertSame('info', $this->notifications[0]['status']);
        self::assertStringContainsString('out.adyen.com', $this->notifications[0]['message']);
        self::assertStringContainsString('TRUSTED_PROXIES', $this->notifications[0]['message']);
    }

    public function testTellsAboutTheSourceIpCheckWhenTheKeyGenerationFails(): void
    {
        $this->repositoryAvailable = false;

        $this->update('4.9.5', false);

        self::assertCount(1, $this->notifications);
        self::assertStringContainsString('TRUSTED_PROXIES', $this->notifications[0]['message']);
    }

    #[DataProvider('updatesWithoutNotice')]
    public function testSaysNothingWhenTheCheckIsKnownOrDisabled(string $currentVersion, bool $disabled): void
    {
        $this->update($currentVersion, $disabled);

        self::assertSame([], $this->notifications);
    }

    public static function updatesWithoutNotice(): array
    {
        return [
            'update from a version with the check' => ['4.9.6', false],
            'check disabled' => ['4.9.5', true],
        ];
    }

    private function update(string $currentVersion, bool $disabled): void
    {
        $systemConfig = $this->getSimpleMock(SystemConfigService::class);
        $systemConfig->method('getBool')->willReturnCallback(
            fn(string $key) => $key === 'AdyenPaymentShopware6.config.disableWebhookSourceValidation' && $disabled
        );

        $repository = $this->getSimpleMock(EntityRepository::class);
        $repository->method('search')->willReturn(new EntitySearchResult(
            'sales_channel',
            0,
            new SalesChannelCollection(),
            null,
            new Criteria(),
            Context::createDefaultContext()
        ));

        // The administration bundle is not a dependency of the plugin, so its service is replaced by a stand-in.
        $notificationService = new class ($this->notifications) {
            public function __construct(private array &$notifications)
            {
            }

            public function createNotification(array $data, Context $context): void
            {
                $this->notifications[] = $data;
            }
        };

        $container = $this->getSimpleMock(ContainerInterface::class);
        $services = [
            SystemConfigService::class => $systemConfig,
            'Shopware\Administration\Notification\NotificationService' => $notificationService,
        ];
        if ($this->repositoryAvailable) {
            $services['sales_channel.repository'] = $repository;
        }
        $container->method('get')->willReturnCallback(
            fn(string $id) => $services[$id] ?? throw new \RuntimeException('Unknown service ' . $id)
        );

        $plugin = new AdyenPaymentShopware6(true, '');
        $plugin->setContainer($container);
        $plugin->postUpdate(new UpdateContext(
            $plugin,
            Context::createDefaultContext(),
            '6.6.10.0',
            $currentVersion,
            $this->getSimpleMock(MigrationCollection::class),
            '4.9.6'
        ));
    }
}
