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
 * Copyright (c) 2020 Adyen B.V.
 * This file is open source and available under the MIT license.
 * See the LICENSE file for more info.
 *
 * Author: Adyen <shopware@adyen.com>
 */
// phpcs:disable PSR1.Files.SideEffects

namespace Adyen\Shopware;

use Adyen\Shopware\Entity\AdyenPayment\AdyenPaymentEntityDefinition;
use Adyen\Shopware\Entity\Notification\NotificationEntityDefinition;
use Adyen\Shopware\Entity\PaymentCapture\PaymentCaptureEntityDefinition;
use Adyen\Shopware\Entity\PaymentResponse\PaymentResponseEntityDefinition;
use Adyen\Shopware\Entity\PaymentStateData\PaymentStateDataEntityDefinition;
use Adyen\Shopware\Entity\PaypalPaymentAttempt\PaypalPaymentAttemptEntityDefinition;
use Adyen\Shopware\Entity\Refund\RefundEntityDefinition;
use Adyen\Shopware\Handlers\KlarnaDebitRiskPaymentMethodHandler;
use Adyen\Shopware\Handlers\KlarnaPayOverTimePaymentMethodHandler;
use Adyen\Shopware\Service\CaptureConfigurationMigrator;
use Adyen\Shopware\Service\ConfigurationService;
use Adyen\Shopware\Service\WebhookHmacKeyGenerator;
use Adyen\Client;
use Adyen\Service\Management\WebhooksMerchantLevelApi;
use Shopware\Core\DevOps\Environment\EnvironmentHelper;
use Shopware\Core\Checkout\Payment\PaymentMethodEntity;
use Shopware\Core\Framework\Plugin;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\Plugin\Context\ActivateContext;
use Shopware\Core\Framework\Plugin\Context\DeactivateContext;
use Shopware\Core\Framework\Plugin\Context\InstallContext;
use Shopware\Core\Framework\Plugin\Context\UpdateContext;
use Shopware\Core\Framework\Plugin\Context\UninstallContext;
use Shopware\Core\Framework\Plugin\PluginLifecycleService;
use Shopware\Core\Framework\Plugin\Util\PluginIdProvider;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\ContainsFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\OrFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\PrefixFilter;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Doctrine\DBAL\Connection;
use Shopware\Core\System\SalesChannel\SalesChannelEntity;
use Shopware\Core\System\SystemConfig\SystemConfigService;
use Symfony\Component\Console\CommandLoader\CommandLoaderInterface;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\NullOutput;

class AdyenPaymentShopware6 extends Plugin
{
    public const SOFORT = 'Adyen\Shopware\Handlers\SofortPaymentMethodHandler';
    public const KLARNA_ACCOUNT = 'Adyen\Shopware\Handlers\KlarnaAccountPaymentMethodHandler';

    /**
     * First release that accepts webhooks only from the IP addresses of Adyen. Must match the version of that release.
     */
    private const WEBHOOK_SOURCE_CHECK_VERSION = '3.24.5';

    /**
     * Service of the administration bundle that stores admin notifications on Shopware 6.4 and 6.5. Referenced by
     * its ID because the plugin does not require shopware/administration.
     */
    private const ADMIN_NOTIFICATION_SERVICE = 'Shopware\Administration\Notification\NotificationService';

    public function installJsAssets($shopwareVersion)
    {
        $storefrontAssetPath = __DIR__ . '/Resources/app/storefront/dist/storefront/js/adyen-payment-shopware6.js';
        $adminAssetPath = __DIR__ . '/Resources/public/administration/js/adyen-payment-shopware6.js';
        if (\version_compare($shopwareVersion, '6.5.0.0', '<')) {
            $resultStorefront = $this->safeCopyAsset(
                __DIR__ . '/Resources/app/storefront/build/storefront/js/adyen-payment-shopware64.js.dist',
                $storefrontAssetPath
            );
            $resultAdmin = $this->safeCopyAsset(
                __DIR__ . '/Resources/public/administration/js/adyen-payment-shopware64.js.dist',
                $adminAssetPath
            );
        } else {
            $resultStorefront = $this->safeCopyAsset(
                __DIR__ . '/Resources/app/storefront/build/storefront/js/adyen-payment-shopware65.js.dist',
                $storefrontAssetPath
            );
            $resultAdmin = $this->safeCopyAsset(
                __DIR__ . '/Resources/public/administration/js/adyen-payment-shopware65.js.dist',
                $adminAssetPath
            );
        }

        if (!$resultStorefront) {
            // @todo: add notice:
            // Unable to install your storefront javascript assets, please run the command `bin/build-storefront.sh`
            // from your Shopware web directory
        }

        if (!$resultAdmin) {
            // @todo: add notice:
            // Unable to install your admin javascript assets, please run the command `bin/build-administration.sh`
            // from your Shopware web directory
        }
    }

    public function install(InstallContext $installContext): void
    {
        $this->installJsAssets($installContext->getCurrentShopwareVersion());
        foreach (PaymentMethods\PaymentMethods::PAYMENT_METHODS as $paymentMethod) {
            $this->addPaymentMethod(new $paymentMethod(), $installContext->getContext());
        }

        $this->initializeExpressCheckoutPages($installContext->getContext());

        // After the payment methods exist: sets the capture defaults, or migrates settings kept from an earlier
        // installation.
        $this->getCaptureConfigurationMigrator()->migrate();
    }

    public function activate(ActivateContext $activateContext): void
    {
        $this->installJsAssets($activateContext->getCurrentShopwareVersion());
        foreach (PaymentMethods\PaymentMethods::PAYMENT_METHODS as $paymentMethod) {
            $this->setPaymentMethodIsActive(true, $activateContext->getContext(), new $paymentMethod());
        }
        parent::activate($activateContext);
    }

    public function deactivate(DeactivateContext $deactivateContext): void
    {
        foreach (PaymentMethods\PaymentMethods::PAYMENT_METHODS as $paymentMethod) {
            $this->setPaymentMethodIsActive(false, $deactivateContext->getContext(), new $paymentMethod());
        }
        parent::deactivate($deactivateContext);
    }

    public function uninstall(UninstallContext $uninstallContext): void
    {
        parent::uninstall($uninstallContext);

        //Deactivating payment methods
        foreach (PaymentMethods\PaymentMethods::PAYMENT_METHODS as $paymentMethod) {
            $this->setPaymentMethodIsActive(false, $uninstallContext->getContext(), new $paymentMethod());
        }

        //Exit here if the user prefers to keep the plugin's data
        if ($uninstallContext->keepUserData()) {
            return;
        }

        $this->removePluginData();
    }

    public function update(UpdateContext $updateContext): void
    {
        $this->installJsAssets($updateContext->getCurrentShopwareVersion());
        $currentVersion = $updateContext->getCurrentPluginVersion();

        if (\version_compare($currentVersion, '1.2.0', '<')) {
            $this->updateTo120($updateContext);
        }

        if (\version_compare($currentVersion, '1.4.0', '<')) {
            $this->updateTo140($updateContext);
        }

        if (\version_compare($currentVersion, '1.6.0', '<')) {
            $this->updateTo160($updateContext);
        }

        if (\version_compare($currentVersion, '2.0.0', '<')) {
            $this->updateTo200($updateContext);
        }

        if (\version_compare($currentVersion, '3.0.0', '<')) {
            $this->updateTo300($updateContext);
        }

        if (\version_compare($currentVersion, '3.2.0', '<')) {
            $this->updateTo320($updateContext);
        }

        if (\version_compare($currentVersion, '3.5.0', '<')) {
            $this->updateTo350($updateContext);
        }

        if (\version_compare($currentVersion, '3.7.0', '<')) {
            $this->updateTo370($updateContext);
        }

        if (\version_compare($currentVersion, '3.10.0', '<')) {
            $this->updateTo3100($updateContext);
        }

        if (\version_compare($currentVersion, '3.15.0', '<')) {
            $this->updateTo3150($updateContext);
        }

        if (\version_compare($currentVersion, '3.16.0', '<')) {
            $this->updateTo3160($updateContext);
        }

        if (\version_compare($currentVersion, '3.17.0', '<')) {
            $this->updateTo3170($updateContext);
        }

        if (\version_compare($currentVersion, '3.21.0', '<')) {
            $this->updateTo3210($updateContext);
        }

        if (\version_compare($currentVersion, '3.21.7', '<')) {
            $this->updateTo3217($updateContext);
        }

        if (\version_compare($currentVersion, '3.22.0', '<')) {
            $this->updateTo3220($updateContext);
        }

        if (\version_compare($currentVersion, '3.22.1', '<')) {
            $this->updateTo3221($updateContext);
        }

        if (\version_compare($currentVersion, '3.23.0', '<')) {
            $this->updateTo3230($updateContext);
        }

        // Always the last step, after every step that creates payment methods. Runs only once per shop.
        $this->getCaptureConfigurationMigrator()->migrate();
    }

    /**
     * Built here instead of taken from the container: update() runs with the container of the previous version.
     *
     * @return CaptureConfigurationMigrator
     */
    private function getCaptureConfigurationMigrator(): CaptureConfigurationMigrator
    {
        return new CaptureConfigurationMigrator(
            $this->container->get(Connection::class),
            $this->container->get(SystemConfigService::class)
        );
    }

    public function postUpdate(UpdateContext $updateContext): void
    {
        $currentVersion = $updateContext->getCurrentPluginVersion();
        if (\version_compare($currentVersion, '3.17.0', '<')) {
            $handler = $this->container->get("Adyen\Shopware\Service\FetchLogosService");
            $handler->getHandler()->run();
        }

        $this->recompileThemesBelowShopware65($updateContext);

        $this->generateMissingWebhookHmacKeys($updateContext->getContext(), $currentVersion);
    }

    /**
     * Webhooks are rejected without an HMAC key, so every update generates the missing keys it can and tells the
     * administrator about the sales channels that still need one. Never throws: the update must not fail.
     *
     * @param Context $context
     * @param string $currentVersion Version before the update.
     *
     * @return void
     */
    private function generateMissingWebhookHmacKeys(Context $context, string $currentVersion): void
    {
        $messages = [];
        $status = 'success';

        try {
            $tellAboutSourceCheck = \version_compare($currentVersion, self::WEBHOOK_SOURCE_CHECK_VERSION, '<')
                && !$this->container->get(SystemConfigService::class)->getBool(
                    ConfigurationService::BUNDLE_NAME . '.config.disableWebhookSourceValidation'
                );
            if ($tellAboutSourceCheck) {
                // Behind a proxy without trusted proxies the shop sees the IP of the proxy and rejects every webhook.
                $messages[] = 'Adyen webhooks are now accepted only from the IP addresses of out.adyen.com. If the '
                    . 'shop is behind a proxy, load balancer or CDN, set TRUSTED_PROXIES so that the shop sees the IP '
                    . 'of Adyen, or disable the check in the Adyen plugin configuration and restrict webhooks to '
                    . 'Adyen in your network instead.';
                $status = 'info';
            }
        } catch (\Throwable $exception) {
            // The help text of the setting describes the check as well.
        }

        try {
            // Built here instead of taken from the container: it may be the container of the previous version.
            $generator = new WebhookHmacKeyGenerator(
                $this->container->get(SystemConfigService::class),
                $this->container->get('sales_channel.repository'),
                static function (string $environment, string $apiKey): WebhooksMerchantLevelApi {
                    $client = new Client();
                    $client->setXApiKey($apiKey);
                    $client->setEnvironment($environment);
                    $client->setTimeout(10);

                    return new WebhooksMerchantLevelApi($client);
                },
                (string)EnvironmentHelper::getVariable('APP_URL', '')
            );
            $result = $generator->generateMissingKeys($context);

            if ($result['generated'] !== []) {
                $messages[] = 'Adyen generated the HMAC key of the webhook for: ' . implode(', ', $result['generated'])
                    . '.';
            }
            if ($result['failed'] !== []) {
                $messages[] = 'Adyen rejects webhooks without a valid HMAC key. Enter the HMAC key of your webhook '
                    . 'in the Adyen plugin configuration. ' . implode(' ', $result['failed']);
                $status = 'warning';
            }
        } catch (\Throwable $exception) {
            // The configuration page still asks for the key, and webhooks without it are rejected and retried.
        }

        if ($messages === []) {
            return;
        }

        try {
            $this->container->get(self::ADMIN_NOTIFICATION_SERVICE)->createNotification([
                'id' => Uuid::randomHex(),
                'status' => $status,
                'message' => implode(' ', $messages),
                'adminOnly' => true,
                'requiredPrivileges' => [],
            ], $context);
        } catch (\Throwable $exception) {
            // The update must not fail because of the notification.
        }
    }

    private function addPaymentMethod(PaymentMethods\PaymentMethodInterface $paymentMethod, Context $context): void
    {
        $paymentMethodId = $this->getPaymentMethodId($paymentMethod->getPaymentHandler());

        /** @var PluginIdProvider $pluginIdProvider */
        $pluginIdProvider = $this->container->get(PluginIdProvider::class);
        $pluginId = $pluginIdProvider->getPluginIdByBaseClass(get_class($this), $context);

        /** @var EntityRepository $paymentRepository */
        $paymentRepository = $this->container->get('payment_method.repository');

        // Rename if Klarna Debit Risk doesnt exist from previous installations
        if ($paymentMethod->getPaymentHandler() === KlarnaDebitRiskPaymentMethodHandler::class
            && $paymentMethodId === null) {
            $sofortMethodId = $this->getPaymentMethodId(self::SOFORT);

            if ($sofortMethodId) {
                // update Sofort to Klarna Debit Risk
                $method = new PaymentMethods\KlarnaDebitRiskPaymentMethod();

                $paymentMethodData = [
                    'id' => $sofortMethodId,
                    'handlerIdentifier' => $method->getPaymentHandler(),
                    'name' => $method->getName(),
                    'description' => $method->getDescription(),
                ];

                $paymentRepository->update([$paymentMethodData], $context);

                return;
            }
        }

        if ($paymentMethod->getPaymentHandler() === KlarnaPayOverTimePaymentMethodHandler::class
            && $paymentMethodId === null) {
            $klarnaAccountMethodId = $this->getPaymentMethodId(self::KLARNA_ACCOUNT);

            if ($klarnaAccountMethodId) {
                $paymentMethodData = [
                    'id' => $klarnaAccountMethodId,
                    'handlerIdentifier' => $paymentMethod->getPaymentHandler(),
                    'name' => $paymentMethod->getName(),
                    'description' => $paymentMethod->getDescription(),
                    'pluginId' => $pluginId,
                ];

                $paymentRepository->update([$paymentMethodData], $context);
                return;
            }
        }

        // Payment method exists already, set the pluginId
        if ($paymentMethodId) {
            $this->setPluginId($paymentMethodId, $pluginId, $context);
            return;
        }

        $newPaymentMethodId = Uuid::randomHex();
        $paymentData = [
            'id' => $newPaymentMethodId,
            'handlerIdentifier' => $paymentMethod->getPaymentHandler(),
            'name' => $paymentMethod->getName(),
            'description' => $paymentMethod->getDescription(),
            'pluginId' => $pluginId,
            'afterOrderEnabled' => true
        ];

        $paymentRepository->create([$paymentData], $context);

        // A new open invoice method keeps the open invoice default (manual capture), spec §9.4.
        if (CaptureConfigurationMigrator::isOpenInvoiceHandler($paymentMethod->getPaymentHandler())) {
            $this->getCaptureConfigurationMigrator()->applyNewOpenInvoiceDefault($newPaymentMethodId);
        }
    }

    private function setPluginId(string $paymentMethodId, string $pluginId, Context $context): void
    {
        /** @var EntityRepository $paymentRepository */
        $paymentRepository = $this->container->get('payment_method.repository');
        $paymentMethodData = [
            'id' => $paymentMethodId,
            'pluginId' => $pluginId,
        ];

        $paymentRepository->update([$paymentMethodData], $context);
    }

    private function getPaymentMethodId(string $paymentMethodHandler): ?string
    {
        /** @var EntityRepository $paymentRepository */
        $paymentRepository = $this->container->get('payment_method.repository');

        $paymentCriteria = (new Criteria())->addFilter(new EqualsFilter(
            'handlerIdentifier',
            $paymentMethodHandler
        ));

        $paymentIds = $paymentRepository->searchIds($paymentCriteria, Context::createDefaultContext());

        if ($paymentIds->getTotal() === 0) {
            return null;
        }

        return $paymentIds->getIds()[0];
    }

    private function setPaymentMethodIsActive(
        bool $active,
        Context $context,
        PaymentMethods\PaymentMethodInterface $paymentMethod
    ): void {
        /** @var EntityRepository $paymentRepository */
        $paymentRepository = $this->container->get('payment_method.repository');

        $paymentMethodId = $this->getPaymentMethodId($paymentMethod->getPaymentHandler());

        // Payment does not even exist, so nothing to (de-)activate here
        if (!$paymentMethodId) {
            return;
        }

        $paymentMethodData = [
            'id' => $paymentMethodId,
            'active' => $active,
        ];

        $paymentRepository->update([$paymentMethodData], $context);
    }

    private function removePluginData()
    {
        //Search for config keys that contain the bundle's name
        /** @var EntityRepository $systemConfigRepository */
        $systemConfigRepository = $this->container->get('system_config.repository');
        $criteria = (new Criteria())
            ->addFilter(
                new OrFilter([
                    new ContainsFilter('configurationKey', ConfigurationService::BUNDLE_NAME . '.config'),
                    new PrefixFilter('configurationKey', ConfigurationService::CAPTURE_CONFIGURATION_PREFIX),
                ])
            );
        $idSearchResult = $systemConfigRepository->searchIds($criteria, Context::createDefaultContext());

        //Formatting IDs array and deleting config keys
        $ids = \array_map(static function ($id) {
            return ['id' => $id];
        }, $idSearchResult->getIds());
        $systemConfigRepository->delete($ids, Context::createDefaultContext());

        //Dropping database tables
        $tables = [
            NotificationEntityDefinition::ENTITY_NAME,
            PaymentStateDataEntityDefinition::ENTITY_NAME,
            PaymentResponseEntityDefinition::ENTITY_NAME,
            AdyenPaymentEntityDefinition::ENTITY_NAME,
            PaymentCaptureEntityDefinition::ENTITY_NAME,
            RefundEntityDefinition::ENTITY_NAME,
            PaypalPaymentAttemptEntityDefinition::ENTITY_NAME
        ];
        $connection = $this->container->get(Connection::class);
        foreach ($tables as $table) {
            $connection->executeStatement(\sprintf('DROP TABLE IF EXISTS `%s`', $table));
        }

        $this->removeMigrations();
    }

    private function updateTo120(UpdateContext $updateContext): void
    {
        //Version 1.2.0 introduces storedPaymentMethod
        $this->addPaymentMethod(
            new PaymentMethods\OneClickPaymentMethod,
            $updateContext->getContext()
        );
        $this->setPaymentMethodIsActive(
            true,
            $updateContext->getContext(),
            new PaymentMethods\OneClickPaymentMethod
        );
    }

    private function updateTo140(UpdateContext $updateContext): void
    {
        //Version 1.4.0 introduces giropay
        $this->addPaymentMethod(
            new PaymentMethods\GiroPayPaymentMethod,
            $updateContext->getContext()
        );
        $this->setPaymentMethodIsActive(
            true,
            $updateContext->getContext(),
            new PaymentMethods\GiroPayPaymentMethod
        );
    }

    private function updateTo160(UpdateContext $updateContext): void
    {
        //Version 1.6.0 introduces applepay, paywithgoogle, dotpay and bancontact
        foreach ([
                     new PaymentMethods\ApplePayPaymentMethod,
                     new PaymentMethods\GooglePayPaymentMethod,
                     new PaymentMethods\DotpayPaymentMethod,
                     new PaymentMethods\BancontactCardPaymentMethod
                 ] as $method) {
            $this->addPaymentMethod(
                $method,
                $updateContext->getContext()
            );
            $this->setPaymentMethodIsActive(
                true,
                $updateContext->getContext(),
                $method
            );
        }
    }

    private function updateTo200(UpdateContext $updateContext): void
    {
        //Version 2.0.0 introduces amazonpay, blik
        foreach ([
                     new PaymentMethods\AmazonPayPaymentMethod,
                     new PaymentMethods\BlikPaymentMethod,
                 ] as $method) {
            $this->addPaymentMethod(
                $method,
                $updateContext->getContext()
            );
            $this->setPaymentMethodIsActive(
                true,
                $updateContext->getContext(),
                $method
            );
        }
    }

    private function updateTo300(UpdateContext $updateContext): void
    {
        //Version 3.0.0 introduces the following payment methods
        foreach ([
                     new PaymentMethods\AfterpayDefaultPaymentMethod,
                     new PaymentMethods\AlipayPaymentMethod,
                     new PaymentMethods\AlipayHkPaymentMethod,
                     new PaymentMethods\ClearpayPaymentMethod,
                     new PaymentMethods\EpsPaymentMethod,
                     new PaymentMethods\Facilypay3xPaymentMethod,
                     new PaymentMethods\Facilypay4xPaymentMethod,
                     new PaymentMethods\Facilypay6xPaymentMethod,
                     new PaymentMethods\Facilypay10xPaymentMethod,
                     new PaymentMethods\Facilypay12xPaymentMethod,
                     new PaymentMethods\PaysafecardPaymentMethod,
                     new PaymentMethods\RatepayPaymentMethod,
                     new PaymentMethods\RatepayDirectdebitPaymentMethod,
                     new PaymentMethods\SwishPaymentMethod,
                     new PaymentMethods\TrustlyPaymentMethod,
                     new PaymentMethods\TwintPaymentMethod,
                 ] as $method) {
            $this->addPaymentMethod(
                $method,
                $updateContext->getContext()
            );
            $this->setPaymentMethodIsActive(
                true,
                $updateContext->getContext(),
                $method
            );
        }
    }

    /**
     * It will also remove all links of Savvy payment_method in sales_channel_payment_method and recreate these links
     * for the new payment method
     *
     * @param UpdateContext $updateContext
     */
    private function updateTo320(UpdateContext $updateContext): void
    {
        $paymentMethodHandler = 'Adyen\Shopware\Handlers\SavvyGiftCardPaymentMethodHandler';
        $this->deactivateAndRemovePaymentMethod($updateContext, $paymentMethodHandler);
    }

    private function updateTo350(UpdateContext $updateContext): void
    {
        //Version 3.5.0 introduces Bancontact mobile
        foreach ([
                     new PaymentMethods\BancontactMobilePaymentMethod()
                 ] as $method) {
            $this->addPaymentMethod(
                $method,
                $updateContext->getContext()
            );
            $this->setPaymentMethodIsActive(
                true,
                $updateContext->getContext(),
                $method
            );
        }
    }

    private function updateTo370(UpdateContext $updateContext): void
    {
        /*
         * Version 3.7.0 introduces following payment methods.
         * MB Way, Multibanco, WeChat Pay, MobilePay, Vipps, Affirm & PayBright
         */
        foreach ([
                     new PaymentMethods\MbwayPaymentMethod(),
                     new PaymentMethods\MultibancoPaymentMethod(),
                     new PaymentMethods\WechatpayqrPaymentMethod(),
                     new PaymentMethods\WechatpaywebPaymentMethod(),
                     new PaymentMethods\MobilePayPaymentMethod(),
                     new PaymentMethods\VippsPaymentMethod(),
                     new PaymentMethods\AffirmPaymentMethod(),
                     new PaymentMethods\PayBrightPaymentMethod()
                 ] as $method) {
            $this->addPaymentMethod(
                $method,
                $updateContext->getContext()
            );
            $this->setPaymentMethodIsActive(
                true,
                $updateContext->getContext(),
                $method
            );
        }
    }

    private function updateTo3100(UpdateContext $updateContext): void
    {
        /*
         * Version 3.10.0 introduces following payment methods.
         * Open Banking / Pay by Bank
         */
        foreach ([
                     new PaymentMethods\OpenBankingPaymentMethod(),
                 ] as $method) {
            $this->addPaymentMethod(
                $method,
                $updateContext->getContext()
            );
            $this->setPaymentMethodIsActive(
                true,
                $updateContext->getContext(),
                $method
            );
        }
    }

    private function updateTo3150(UpdateContext $updateContext): void
    {
        //Version 3.15.0 introduces MultiGiftcards
        $this->addPaymentMethod(
            new PaymentMethods\GiftCardPaymentMethod(),
            $updateContext->getContext()
        );
        $this->setPaymentMethodIsActive(
            true,
            $updateContext->getContext(),
            new PaymentMethods\GiftcardPaymentMethod()
        );

        $deprecatedGiftcardMethods = [
            'Adyen\Shopware\Handlers\AlbelliGiftCardPaymentMethodHandler',
            'Adyen\Shopware\Handlers\BeautyGiftCardPaymentMethodHandler',
            'Adyen\Shopware\Handlers\BijenkorfGiftCardPaymentMethodHandler',
            'Adyen\Shopware\Handlers\DeCadeaukaartGiftCardPaymentMethodHandler',
            'Adyen\Shopware\Handlers\FashionChequeGiftCardPaymentMethodHandler',
            'Adyen\Shopware\Handlers\GallGallGiftCardPaymentMethodHandler',
            'Adyen\Shopware\Handlers\GenericGiftCardPaymentMethodHandler',
            'Adyen\Shopware\Handlers\GivexGiftCardPaymentMethodHandler',
            'Adyen\Shopware\Handlers\HunkemollerLingerieGiftCardPaymentMethodHandler',
            'Adyen\Shopware\Handlers\KadowereldGiftCardPaymentMethodHandler',
            'Adyen\Shopware\Handlers\SVSGiftCardPaymentMethodHandler',
            'Adyen\Shopware\Handlers\TCSTestGiftCardPaymentMethodHandler',
            'Adyen\Shopware\Handlers\VVVGiftCardPaymentMethodHandler',
            'Adyen\Shopware\Handlers\WebshopGiftCardPaymentMethodHandler'
        ];

        // Disable deprecated gift card payment methods
        foreach ($deprecatedGiftcardMethods as $deprecatedGiftcardMethod) {
            $description = '@deprecated DO NOT ACTIVATE, use GiftCard instead';
            $this->deactivateAndRemovePaymentMethod($updateContext, $deprecatedGiftcardMethod, $description);
        }
    }

    private function updateTo3160(UpdateContext $updateContext): void
    {
        /* Version 3.16.0 introduces following payment method.
       * Billie
       */
        $this->addPaymentMethod(
            new PaymentMethods\BilliePaymentMethod(),
            $updateContext->getContext()
        );
        $this->setPaymentMethodIsActive(
            true,
            $updateContext->getContext(),
            new PaymentMethods\BilliePaymentMethod()
        );
    }

    private function updateTo3170(UpdateContext $updateContext): void
    {
        // Version 3.17.0 introduces Online Banking Finland and Online Banking Poland
        $paymentMethods = [
            new PaymentMethods\OnlineBankingFinlandPaymentMethod(),
            new PaymentMethods\OnlineBankingPolandPaymentMethod(),
        ];

        foreach ($paymentMethods as $method) {
            $this->addPaymentMethod(
                $method,
                $updateContext->getContext()
            );

            $this->setPaymentMethodIsActive(
                true,
                $updateContext->getContext(),
                $method
            );
        }

        // Version 3.17.0 removes Dotpay
        $paymentMethodHandler = 'Adyen\Shopware\Handlers\DotpayPaymentMethodHandler';
        $this->deactivateAndRemovePaymentMethod($updateContext, $paymentMethodHandler);

        // Version 3.17.0 replaces Sofort with Klarna Debit Risk
        $paymentRepository = $this->container->get('payment_method.repository');
        $paymentMethodId = $this->getPaymentMethodId(self::SOFORT);
        $klarnaDebitRisktMethodId = $this->getPaymentMethodId(
            'Adyen\Shopware\Handlers\KlarnaDebitRiskPaymentMethodHandler'
        );

        // If Sofort does not exist, return
        if (!$paymentMethodId) {
            return;
        }

        if ($klarnaDebitRisktMethodId !== null) {
            // Klarna Debit Risk exists, deactivate Sofort and skip renaming
            $this->deactivateAndRemovePaymentMethod(
                $updateContext,
                self::SOFORT
            );

            return;
        }

        // Update Sofort to Klarna Debit Risk
        $method = new PaymentMethods\KlarnaDebitRiskPaymentMethod();

        $paymentMethodData = [
            'id' => $paymentMethodId,
            'handlerIdentifier' => $method->getPaymentHandler(),
            'name' => $method->getName(),
            'description' => $method->getDescription(),
        ];

        $paymentRepository->update([$paymentMethodData], $updateContext->getContext());
    }

    private function updateTo3210(UpdateContext $updateContext): void
    {
        // Rename Klarna Account to Klarna Pay Over Time
        $paymentRepository = $this->container->get('payment_method.repository');
        $paymentMethodId = $this->getPaymentMethodId(self::KLARNA_ACCOUNT);

        if (!$paymentMethodId) {
            return;
        }

        $method = new PaymentMethods\KlarnaPayOverTimePaymentMethod();

        $paymentMethodData = [
            'id' => $paymentMethodId,
            'handlerIdentifier' => $method->getPaymentHandler(),
            'name' => $method->getName(),
            'description' => $method->getDescription(),
        ];

        $paymentRepository->update([$paymentMethodData], $updateContext->getContext());
    }

    /**
     * @param UpdateContext $updateContext
     *
     * @return void
     */
    private function updateTo3217(UpdateContext $updateContext): void
    {
        // Version 3.21.7 introduces the Riverty payment methods
        $paymentMethods = [
            new PaymentMethods\RivertyPaymentMethod(),
            new PaymentMethods\SepadirectdebitRivertyPaymentMethod(),
        ];

        foreach ($paymentMethods as $method) {
            $this->addPaymentMethod($method, $updateContext->getContext());
            $this->setPaymentMethodIsActive(true, $updateContext->getContext(), $method);
        }
    }

    /**
     * Version 3.22.0 makes the express checkout placement configurable per payment method.
     *
     * @param UpdateContext $updateContext
     *
     * @return void
     */
    private function updateTo3220(UpdateContext $updateContext): void
    {
        $this->initializeExpressCheckoutPages($updateContext->getContext());
    }

    private function updateTo3221(UpdateContext $updateContext): void
    {
        // Version 3.22.1 removes Amazon Pay
        $paymentMethodHandler = 'Adyen\Shopware\Handlers\AmazonPayPaymentMethodHandler';
        $this->deactivateAndRemovePaymentMethod($updateContext, $paymentMethodHandler);
    }

    /**
     * @param UpdateContext $updateContext
     *
     * @return void
     */
    private function updateTo3230(UpdateContext $updateContext): void
    {
        // Version 3.23.0 introduces the Afterpay and Cash App Afterpay payment methods
        $paymentMethods = [
            new PaymentMethods\AfterpayTouchPaymentMethod(),
            new PaymentMethods\AfterpayTouchUsPaymentMethod(),
        ];

        foreach ($paymentMethods as $method) {
            $this->addPaymentMethod($method, $updateContext->getContext());
            $this->setPaymentMethodIsActive(true, $updateContext->getContext(), $method);
        }
    }

    /**
     * Below Shopware 6.5 the themes are compiled on PluginPreUpdateEvent, before update() copies the storefront
     * build for that version, so the compiled theme would contain the 6.5 build shipped in the plugin package.
     * The themes are compiled again here, after the correct build is in place.
     *
     * @param UpdateContext $updateContext
     *
     * @return void
     */
    private function recompileThemesBelowShopware65(UpdateContext $updateContext): void
    {
        if (\version_compare($updateContext->getCurrentShopwareVersion(), '6.5.0.0', '>=')
            || !$this->isActive()
            || $updateContext->getContext()->hasState(PluginLifecycleService::STATE_SKIP_ASSET_BUILDING)
        ) {
            return;
        }

        try {
            // The theme services are private, the console command loader is the public entry point to them
            /** @var CommandLoaderInterface $commandLoader */
            $commandLoader = $this->container->get('console.command_loader');
            if (!$commandLoader->has('theme:compile')) {
                return;
            }

            $commandLoader->get('theme:compile')->run(new ArrayInput([]), new NullOutput());
        } catch (\Throwable $e) {
            // The update itself succeeded, the themes can still be compiled with `bin/console theme:compile`
        }
    }

    private function safeCopyAsset($source, $destination): bool
    {
        try {
            return copy($source, $destination);
        } catch (\Exception $e) {
            return false;
        }
    }

    /**
     * Stores the express checkout placement each method effectively had, so the storefront does not change on update:
     * an enabled method gets the product and cart pages, a disabled one gets no page. The off-canvas cart
     * is never selected here, it is always an explicit merchant choice.
     *
     * The enable setting is sales channel scoped, so the placement is written for the default scope and for
     * every sales channel with its own enable value. Other sales channels keep inheriting both settings.
     * On a fresh installation every method is disabled, so the default scope gets no page.
     *
     * @param Context $context
     *
     * @return void
     */
    private function initializeExpressCheckoutPages(Context $context): void
    {
        /** @var SystemConfigService $systemConfigService */
        $systemConfigService = $this->container->get(SystemConfigService::class);
        /** @var EntityRepository $salesChannelRepository */
        $salesChannelRepository = $this->container->get('sales_channel.repository');

        $salesChannelIds = $salesChannelRepository
            ->searchIds(new Criteria(), $context)
            ->getIds();
        $scopes = array_merge([null], $salesChannelIds);
        $configPrefix = ConfigurationService::BUNDLE_NAME . '.config.';

        foreach ($scopes as $salesChannelId) {
            $scopeConfig = $systemConfigService->getDomain($configPrefix, $salesChannelId);

            foreach (ConfigurationService::EXPRESS_CHECKOUT_METHODS as $method) {
                $enabledKey = $configPrefix . $method . ConfigurationService::EXPRESS_CHECKOUT_ENABLED_KEY_SUFFIX;
                $pagesKey = $configPrefix . $method . ConfigurationService::EXPRESS_CHECKOUT_PAGES_KEY_SUFFIX;

                // Keep the merchant's selection if the update already ran for this scope
                if (isset($scopeConfig[$pagesKey])) {
                    continue;
                }

                // Sales channels without their own enable value inherit the placement from the default scope
                if ($salesChannelId !== null && !isset($scopeConfig[$enabledKey])) {
                    continue;
                }

                $pages = !empty($scopeConfig[$enabledKey])
                    ? ConfigurationService::DEFAULT_EXPRESS_CHECKOUT_PAGES
                    : [];
                $systemConfigService->set($pagesKey, $pages, $salesChannelId);
            }
        }
    }

    /**
     * @param UpdateContext $updateContext
     * @param string $paymentMethodHandler
     * @param string|null $description
     * @return void
     */
    private function deactivateAndRemovePaymentMethod(
        UpdateContext $updateContext,
        string $paymentMethodHandler,
        string $description = null
    ): void {
        /** @var EntityRepository $paymentRepository */
        $paymentRepository = $this->container->get('payment_method.repository');
        /** @var EntityRepository $salesChannelPaymentRepository */
        $salesChannelPaymentRepository = $this->container->get('sales_channel_payment_method.repository');

        $paymentMethodId = $this->getPaymentMethodId($paymentMethodHandler);
        // If payment method is not found, return
        if (!$paymentMethodId) {
            return;
        }
        $paymentMethodData = [
            'id' => $paymentMethodId,
            'active' => false
        ];

        // Update description as deprecation message
        if (isset($description)) {
            $paymentMethodData['description'] = $description;
        }

        // Set the payment method to inactive
        $paymentRepository->update([$paymentMethodData], $updateContext->getContext());

        $criteria = new Criteria();
        $criteria->addFilter(new EqualsFilter('id', $paymentMethodId));
        $criteria->addAssociation('salesChannels');

        /** @var PaymentMethodEntity $paymentMethod */
        $paymentMethod = $paymentRepository->search($criteria, $updateContext->getContext())->first();
        $salesChannels = $paymentMethod->getSalesChannels();

        if (count($salesChannels) > 0) {
            /** @var SalesChannelEntity $savvySalesChannel */
            foreach ($paymentMethod->getSalesChannels() as $savvySalesChannel) {
                $salesChannelPaymentRepository->delete([
                    [
                        'salesChannelId' => $savvySalesChannel->getId(),
                        'paymentMethodId' => $paymentMethodId
                    ]
                ], $updateContext->getContext());
            }
        }
    }
}

$pluginPath = realpath(__DIR__ . '/..');
$bundledAutoloader = __DIR__ . '/../vendor/autoload.php';

$isManualInstallation = $pluginPath !== false
    && str_contains(
        $pluginPath,
        DIRECTORY_SEPARATOR . 'custom'
        . DIRECTORY_SEPARATOR . 'plugins'
        . DIRECTORY_SEPARATOR
    );

if ($isManualInstallation  && file_exists($bundledAutoloader)) {
    require_once $bundledAutoloader;
}
