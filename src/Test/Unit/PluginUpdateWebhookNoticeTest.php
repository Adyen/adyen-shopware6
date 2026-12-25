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
    /**
     * Admin notifications are a service of the administration bundle on Shopware 6.4 and 6.5.
     */
    private const NOTIFICATION_SERVICE = 'Shopware\\Administration\\Notification\\NotificationService';

    private array $notifications = [];
    private bool $repositoryAvailable = true;

    public function testTellsAboutTheSourceIpCheckWhenUpdatingFromAVersionWithoutIt(): void
    {
        $this->update('3.24.4', false);

        self::assertCount(1, $this->notifications);
        self::assertSame('info', $this->notifications[0]['status']);
        self::assertStringContainsString('out.adyen.com', $this->notifications[0]['message']);
        self::assertStringContainsString('TRUSTED_PROXIES', $this->notifications[0]['message']);
    }

    public function testTellsAboutTheSourceIpCheckWhenTheKeyGenerationFails(): void
    {
        $this->repositoryAvailable = false;

        $this->update('3.24.4', false);

        self::assertCount(1, $this->notifications);
        self::assertStringContainsString('TRUSTED_PROXIES', $this->notifications[0]['message']);
    }

    /**
     * @dataProvider updatesWithoutNotice
     */
    public function testSaysNothingWhenTheCheckIsKnownOrDisabled(string $currentVersion, bool $disabled): void
    {
        $this->update($currentVersion, $disabled);

        self::assertSame([], $this->notifications);
    }

    public static function updatesWithoutNotice(): array
    {
        return [
            'update from a version with the check' => ['3.24.5', false],
            'check disabled' => ['3.24.4', true],
        ];
    }

    private function update(string $currentVersion, bool $disabled): void
    {
        $systemConfig = $this->getSimpleMock(SystemConfigService::class);
        $systemConfig->method('getBool')->willReturnCallback(
            static function (string $key) use ($disabled): bool {
                return $key === 'AdyenPaymentShopware6.config.disableWebhookSourceValidation' && $disabled;
            }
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

        $notificationService = new class () {
            public array $notifications = [];

            public function createNotification(array $data, Context $context): void
            {
                $this->notifications[] = $data;
            }
        };

        $container = $this->getSimpleMock(ContainerInterface::class);
        $services = [
            SystemConfigService::class => $systemConfig,
            self::NOTIFICATION_SERVICE => $notificationService,
        ];
        if ($this->repositoryAvailable) {
            $services['sales_channel.repository'] = $repository;
        }
        $container->method('get')->willReturnCallback(
            static function (string $id) use ($services) {
                if (!isset($services[$id])) {
                    throw new \RuntimeException('Unknown service ' . $id);
                }

                return $services[$id];
            }
        );

        $plugin = new AdyenPaymentShopware6(true, '');
        $plugin->setContainer($container);
        $plugin->postUpdate(new UpdateContext(
            $plugin,
            Context::createDefaultContext(),
            // From Shopware 6.5 the update compiles no themes.
            '6.5.0.0',
            $currentVersion,
            $this->getSimpleMock(MigrationCollection::class),
            '3.24.5'
        ));

        $this->notifications = $notificationService->notifications;
    }
}
