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

namespace Adyen\Shopware\Service;

use Adyen\Environment;
use Shopware\Core\Content\Media\DataAbstractionLayer\MediaRepositoryDecorator;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\System\SystemConfig\SystemConfigService;

class ConfigurationService
{
    const BUNDLE_NAME = 'AdyenPaymentShopware6';

    /**
     * Prefix of the per payment method capture configuration keys:
     * AdyenPaymentShopware6.captureConfiguration.<paymentMethodId>.<field>
     * The keys are outside the plugin configuration domain, so the plugin configuration page never saves them.
     */
    public const CAPTURE_CONFIGURATION_PREFIX = self::BUNDLE_NAME . '.captureConfiguration.';
    public const CAPTURE_CONFIGURATION_FIELD_MODE = 'mode';
    public const CAPTURE_CONFIGURATION_FIELD_DELAY_DAYS = 'delayDays';
    public const CAPTURE_CONFIGURATION_FIELD_ORDER_STATE = 'orderState';
    public const CAPTURE_CONFIGURATION_FIELD_RETRY_INTERVAL = 'retryInterval';

    /**
     * Capture behavior of the plugin version before the capture configuration, written once by the migration:
     * AdyenPaymentShopware6.captureConfiguration.legacy.<field>
     * It applies to the transactions created before the migration, which have no stored capture configuration.
     */
    public const CAPTURE_LEGACY_PREFIX = self::CAPTURE_CONFIGURATION_PREFIX . 'legacy.';
    public const CAPTURE_LEGACY_FIELD_MODE = 'mode';
    public const CAPTURE_LEGACY_FIELD_OPEN_INVOICE_MODE = 'openInvoiceMode';
    public const CAPTURE_LEGACY_FIELD_ORDER_STATE = 'orderState';
    public const CAPTURE_LEGACY_FIELD_RETRY_INTERVAL = 'retryInterval';
    public const CAPTURE_LEGACY_FIELD_MIGRATED_AT = 'migratedAt';

    public const EXPRESS_CHECKOUT_PAGE_PRODUCT = 'product';
    public const EXPRESS_CHECKOUT_PAGE_CART = 'cart';
    public const EXPRESS_CHECKOUT_PAGE_OFFCANVAS = 'offcanvas';
    public const EXPRESS_CHECKOUT_PAGES = [
        self::EXPRESS_CHECKOUT_PAGE_PRODUCT,
        self::EXPRESS_CHECKOUT_PAGE_CART,
        self::EXPRESS_CHECKOUT_PAGE_OFFCANVAS,
    ];

    public const EXPRESS_CHECKOUT_METHOD_APPLE_PAY = 'applePay';
    public const EXPRESS_CHECKOUT_METHOD_GOOGLE_PAY = 'googlePay';
    public const EXPRESS_CHECKOUT_METHOD_PAYPAL = 'payPal';
    public const EXPRESS_CHECKOUT_METHODS = [
        self::EXPRESS_CHECKOUT_METHOD_APPLE_PAY,
        self::EXPRESS_CHECKOUT_METHOD_GOOGLE_PAY,
        self::EXPRESS_CHECKOUT_METHOD_PAYPAL,
    ];

    /**
     * Suffixes of the per method express checkout config keys, e.g. "applePay" . EXPRESS_CHECKOUT_PAGES_KEY_SUFFIX.
     */
    public const EXPRESS_CHECKOUT_ENABLED_KEY_SUFFIX = 'ExpressCheckoutEnabled';
    public const EXPRESS_CHECKOUT_PAGES_KEY_SUFFIX = 'ExpressCheckoutPages';

    /**
     * Pages on which express checkout was rendered before the placement became configurable.
     */
    public const DEFAULT_EXPRESS_CHECKOUT_PAGES = [
        self::EXPRESS_CHECKOUT_PAGE_PRODUCT,
        self::EXPRESS_CHECKOUT_PAGE_CART,
    ];

    /**
     * @var SystemConfigService
     */
    private SystemConfigService $systemConfigService;

    /**
     * @var EntityRepository|MediaRepositoryDecorator $mediaRepository
     */
    private mixed $mediaRepository;

    /**
     * ConfigurationService constructor.
     *
     * @param SystemConfigService $systemConfigService
     * @param mixed $mediaRepository
     *
     * @note `media.repository` service is decorated in Shopware 6.4 and does not return EntityRepository object
     */
    public function __construct(SystemConfigService $systemConfigService, $mediaRepository)
    {
        $this->systemConfigService = $systemConfigService;
        $this->mediaRepository = $mediaRepository;
    }

    /**
     * @param string|null $salesChannelId
     *
     * @return array|mixed|null
     */
    public function getMerchantAccount(?string $salesChannelId = null): mixed
    {
        return $this->systemConfigService->get(self::BUNDLE_NAME . '.config.merchantAccount', $salesChannelId);
    }

    /**
     * @param string $salesChannelId
     *
     * @return array|mixed|null
     */
    public function getApiKeyTest(string $salesChannelId): mixed
    {
        return $this->systemConfigService->get(self::BUNDLE_NAME . '.config.apiKeyTest', $salesChannelId);
    }

    /**
     * @param string $salesChannelId
     *
     * @return array|mixed|null
     */
    public function getApiKeyLive(string $salesChannelId): mixed
    {
        return $this->systemConfigService->get(self::BUNDLE_NAME . '.config.apiKeyLive', $salesChannelId);
    }

    /**
     * @param string $salesChannelId
     *
     * @return array|mixed|null
     */
    private function getClientKeyTest(string $salesChannelId): mixed
    {
        return $this->systemConfigService->get(self::BUNDLE_NAME . '.config.clientKeyTest', $salesChannelId);
    }

    /**
     * @param string $salesChannelId
     *
     * @return array|mixed|null
     */
    private function getClientKeyLive(string $salesChannelId): mixed
    {
        return $this->systemConfigService->get(self::BUNDLE_NAME . '.config.clientKeyLive', $salesChannelId);
    }

    /**
     * @param string|null $salesChannelId
     *
     * @return string
     */
    public function getEnvironment(?string $salesChannelId = null): string
    {
        return $this->systemConfigService->get(self::BUNDLE_NAME . '.config.environment', $salesChannelId) ?
            Environment::LIVE : Environment::TEST;
    }

    /**
     * @param string $salesChannelId
     *
     * @return array|mixed|null
     */
    public function getLiveEndpointUrlPrefix(string $salesChannelId): mixed
    {
        return $this->systemConfigService->get(
            self::BUNDLE_NAME . '.config.liveEndpointUrlPrefix',
            $salesChannelId
        );
    }

    /**
     * @param string|null $salesChannelId
     *
     * @return array|mixed|null
     */
    public function getNotificationUsername(?string $salesChannelId = null): mixed
    {
        return $this->systemConfigService->get(
            self::BUNDLE_NAME . '.config.notificationUsername',
            $salesChannelId
        );
    }

    /**
     * @param string|null $salesChannelId
     *
     * @return array|mixed|null
     */
    public function getNotificationPassword(?string $salesChannelId = null): mixed
    {
        return $this->systemConfigService->get(
            self::BUNDLE_NAME . '.config.notificationPassword',
            $salesChannelId
        );
    }

    /**
     * @param string $salesChannelId
     *
     * @return array|mixed|null
     */
    public function getHmacTest(string $salesChannelId): mixed
    {
        return $this->systemConfigService->get(self::BUNDLE_NAME . '.config.hmacTest', $salesChannelId);
    }

    /**
     * @param string $salesChannelId
     *
     * @return array|mixed|null
     */
    public function getHmacLive(string $salesChannelId): mixed
    {
        return $this->systemConfigService->get(self::BUNDLE_NAME . '.config.hmacLive', $salesChannelId);
    }

    /**
     * The merchant can disable the check, for example when the network checks the sender of webhooks.
     *
     * @param string $salesChannelId
     *
     * @return bool
     */
    public function isWebhookSourceValidationEnabled(string $salesChannelId): bool
    {
        return !$this->systemConfigService->getBool(
            self::BUNDLE_NAME . '.config.disableWebhookSourceValidation',
            $salesChannelId
        );
    }

    /**
     * Returns HMAC Key based on the configured environment
     *
     * @param string $salesChannelId
     *
     * @return array|mixed|null
     */
    public function getHmacKey(string $salesChannelId): mixed
    {
        if ($this->getEnvironment($salesChannelId) === Environment::LIVE) {
            return $this->getHmacLive($salesChannelId);
        }

        return $this->getHmacTest($salesChannelId);
    }

    /**
     * @param string $salesChannelId
     *
     * @return array|mixed|null
     */
    public function getApiKey(string $salesChannelId): mixed
    {
        if ($this->getEnvironment($salesChannelId) === Environment::LIVE) {
            return $this->getApiKeyLive($salesChannelId);
        }

        return $this->getApiKeyTest($salesChannelId);
    }

    /**
     * @param string $salesChannelId
     *
     * @return array|mixed|null
     */
    public function getClientKey(string $salesChannelId): mixed
    {
        if ($this->getEnvironment($salesChannelId) === Environment::LIVE) {
            return $this->getClientKeyLive($salesChannelId);
        }

        return $this->getClientKeyTest($salesChannelId);
    }

    /**
     * @param string|null $salesChannelId
     *
     * @return array|bool|float|int|string|null
     */
    public function getRescheduleTime(?string $salesChannelId = null): float|array|bool|int|string|null
    {
        return $this->systemConfigService->get(self::BUNDLE_NAME . '.config.rescheduleTime', $salesChannelId);
    }

    /**
     * @param string|null $salesChannelId
     *
     * @return array|bool|float|int|string|null
     */
    public function getOrderState(?string $salesChannelId = null): float|array|bool|int|string|null
    {
        return $this->systemConfigService->get(self::BUNDLE_NAME . '.config.orderState', $salesChannelId);
    }

    /**
     * Global capture mode (see CaptureMode).
     *
     * @param string|null $salesChannelId
     *
     * @return string|null
     */
    public function getCaptureMode(?string $salesChannelId = null): ?string
    {
        $value = $this->systemConfigService->get(self::BUNDLE_NAME . '.config.captureMode', $salesChannelId);

        return is_string($value) && $value !== '' ? $value : null;
    }

    /**
     * Global capture delay in days, used by the delayed capture mode.
     *
     * @param string|null $salesChannelId
     *
     * @return int|null
     */
    public function getCaptureDelayDays(?string $salesChannelId = null): ?int
    {
        $value = $this->systemConfigService->get(self::BUNDLE_NAME . '.config.captureDelayDays', $salesChannelId);

        return is_numeric($value) ? (int)$value : null;
    }

    /**
     * Capture configuration value of one payment method.
     *
     * @param string $paymentMethodId
     * @param string $field One of the CAPTURE_CONFIGURATION_FIELD_* constants.
     * @param string|null $salesChannelId
     *
     * @return mixed
     */
    public function getPaymentMethodCaptureValue(
        string $paymentMethodId,
        string $field,
        ?string $salesChannelId = null
    ): mixed {
        return $this->systemConfigService->get(
            self::getPaymentMethodCaptureKey($paymentMethodId, $field),
            $salesChannelId
        );
    }

    /**
     * Capture behavior of the plugin version before the capture configuration.
     *
     * @param string $field One of the CAPTURE_LEGACY_FIELD_* constants.
     * @param string|null $salesChannelId
     *
     * @return mixed
     */
    public function getLegacyCaptureValue(string $field, ?string $salesChannelId = null): mixed
    {
        return $this->systemConfigService->get(self::CAPTURE_LEGACY_PREFIX . $field, $salesChannelId);
    }

    /**
     * @param string $paymentMethodId
     * @param string $field One of the CAPTURE_CONFIGURATION_FIELD_* constants.
     *
     * @return string
     */
    public static function getPaymentMethodCaptureKey(string $paymentMethodId, string $field): string
    {
        return self::CAPTURE_CONFIGURATION_PREFIX . $paymentMethodId . '.' . $field;
    }

    /**
     * @param string|null $salesChannelId
     *
     * @return array|mixed|null
     */
    public function getDeviceFingerprintSnippetId(?string $salesChannelId = null): mixed
    {
        return $this->systemConfigService->get(
            self::BUNDLE_NAME . '.config.deviceFingerprintSnippetId',
            $salesChannelId
        );
    }

    /**
     * @param string|null $salesChannelId
     *
     * @return array|mixed|null
     */
    public function getRivertyProfileTrackingShopId(?string $salesChannelId = null): mixed
    {
        return $this->systemConfigService->get(
            self::BUNDLE_NAME . '.config.rivertyProfileTrackingShopId',
            $salesChannelId
        );
    }

    /**
     * @param string|null $salesChannelId
     *
     * @return array|mixed|null
     */
    public function getRivertyProfileTrackingSubdomain(?string $salesChannelId = null): mixed
    {
        return $this->systemConfigService->get(
            self::BUNDLE_NAME . '.config.rivertyProfileTrackingSubdomain',
            $salesChannelId
        );
    }

    /**
     * @param string|null $salesChannelId
     *
     * @return bool
     */
    public function isBillingAddressReadOnly(?string $salesChannelId = null): bool
    {
        return (bool)$this->systemConfigService->get(
            self::BUNDLE_NAME . '.config.billingAddressReadOnly',
            $salesChannelId
        );
    }

    /**
     * @param string|null $salesChannelId
     *
     * @return bool
     */
    public function isShippingAddressReadOnly(?string $salesChannelId = null): bool
    {
        return (bool)$this->systemConfigService->get(
            self::BUNDLE_NAME . '.config.shippingAddressReadOnly',
            $salesChannelId
        );
    }

    /**
     * @param string|null $salesChannelId
     *
     * @return bool
     */
    public function isApplePayExpressCheckoutEnabled(?string $salesChannelId = null): bool
    {
        return (bool)$this->systemConfigService->get(
            self::BUNDLE_NAME . '.config.applePayExpressCheckoutEnabled',
            $salesChannelId
        );
    }

    /**
     * @param string|null $salesChannelId
     *
     * @return mixed
     */
    public function getApplePayButtonType(?string $salesChannelId = null): mixed
    {
        return $this->systemConfigService->get(
            self::BUNDLE_NAME . '.config.applePayButtonType',
            $salesChannelId
        );
    }

    /**
     * @param string|null $salesChannelId
     *
     * @return mixed
     */
    public function getApplePayButtonColor(?string $salesChannelId = null): mixed
    {
        return $this->systemConfigService->get(
            self::BUNDLE_NAME . '.config.applePayButtonColor',
            $salesChannelId
        );
    }

    /**
     * @param string|null $salesChannelId
     *
     * @return bool
     */
    public function isGooglePayExpressCheckoutEnabled(?string $salesChannelId = null): bool
    {
        return (bool)$this->systemConfigService->get(
            self::BUNDLE_NAME . '.config.googlePayExpressCheckoutEnabled',
            $salesChannelId
        );
    }

    /**
     * @param string|null $salesChannelId
     *
     * @return array|mixed|null
     */
    public function getGooglePayMerchantId(?string $salesChannelId = null): mixed
    {
        return $this->systemConfigService->get(
            self::BUNDLE_NAME . '.config.googleMerchantId',
            $salesChannelId
        );
    }

    /**
     * @param string|null $salesChannelId
     *
     * @return mixed
     */
    public function getGooglePayButtonType(?string $salesChannelId = null): mixed
    {
        return $this->systemConfigService->get(
            self::BUNDLE_NAME . '.config.googlePayButtonType',
            $salesChannelId
        );
    }

    /**
     * @param string|null $salesChannelId
     *
     * @return mixed
     */
    public function getGooglePayButtonColor(?string $salesChannelId = null): mixed
    {
        return $this->systemConfigService->get(
            self::BUNDLE_NAME . '.config.googlePayButtonColor',
            $salesChannelId
        );
    }

    /**
     * @param string|null $salesChannelId
     *
     * @return mixed
     */
    public function getGooglePayButtonSize(?string $salesChannelId = null): mixed
    {
        return $this->systemConfigService->get(
            self::BUNDLE_NAME . '.config.googlePayButtonSize',
            $salesChannelId
        );
    }

    /**
     * @param string|null $salesChannelId
     *
     * @return bool
     */
    public function isPayPalExpressCheckoutEnabled(?string $salesChannelId = null): bool
    {
        return (bool)$this->systemConfigService->get(
            self::BUNDLE_NAME . '.config.payPalExpressCheckoutEnabled',
            $salesChannelId
        );
    }

    /**
     * @param string|null $salesChannelId
     *
     * @return mixed
     */
    public function getPayPalButtonColor(?string $salesChannelId = null): mixed
    {
        return $this->systemConfigService->get(
            self::BUNDLE_NAME . '.config.paypalButtonColor',
            $salesChannelId
        );
    }

    /**
     * @param string|null $salesChannelId
     *
     * @return mixed
     */
    public function getPayPalButtonShape(?string $salesChannelId = null): mixed
    {
        return $this->systemConfigService->get(
            self::BUNDLE_NAME . '.config.paypalButtonShape',
            $salesChannelId
        );
    }

    /**
     * @param string|null $salesChannelId
     *
     * @return mixed
     */
    public function getPayPalButtonLabel(?string $salesChannelId = null): mixed
    {
        return $this->systemConfigService->get(
            self::BUNDLE_NAME . '.config.paypalButtonLabel',
            $salesChannelId
        );
    }

    /**
     * @param string|null $salesChannelId
     *
     * @return mixed
     */
    public function getPayPalButtonNumberOfInstallmentsForMexico(?string $salesChannelId = null): mixed
    {
        return $this->systemConfigService->get(
            self::BUNDLE_NAME . '.config.paypalInstallmentsForMX',
            $salesChannelId
        );
    }

    /**
     * @param string|null $salesChannelId
     *
     * @return mixed
     */
    public function getPayPalButtonNumberOfInstallmentsForBrazil(?string $salesChannelId = null): mixed
    {
        return $this->systemConfigService->get(
            self::BUNDLE_NAME . '.config.paypalInstallmentsForBR',
            $salesChannelId
        );
    }

    /**
     * @param string $salesChannelId
     *
     * @return array|mixed|null
     */
    public function isAdyenGivingEnabled(string $salesChannelId): mixed
    {
        return $this->systemConfigService->get(self::BUNDLE_NAME . '.config.adyenGivingEnabled', $salesChannelId);
    }

    /**
     * @param string $salesChannelId
     *
     * @return array|mixed|null
     */
    public function getAdyenGivingCharityMerchantAccount(string $salesChannelId): mixed
    {
        return $this->systemConfigService->get(
            self::BUNDLE_NAME . '.config.adyenGivingCharityMerchantAccount',
            $salesChannelId
        );
    }

    /**
     * @param string $salesChannelId
     *
     * @return array|mixed|null
     */
    public function getAdyenGivingDonationAmounts(string $salesChannelId): mixed
    {
        return $this->systemConfigService->get(
            self::BUNDLE_NAME . '.config.adyenGivingDonationAmounts',
            $salesChannelId
        );
    }

    /**
     * @param string $salesChannelId
     * @param Context $context
     *
     * @return array|mixed|null
     */
    public function getAdyenGivingBackgroundUrl(string $salesChannelId, Context $context): mixed
    {
        $backgroundImageMediaId = $this->systemConfigService->get(
            self::BUNDLE_NAME . '.config.adyenGivingBackgroundImage',
            $salesChannelId
        );

        if (!is_null($backgroundImageMediaId)) {
            $criteria = new Criteria([$backgroundImageMediaId]);
            $mediaCollection = $this->mediaRepository->search($criteria, $context);
            $backgroundMedia = $mediaCollection->get($backgroundImageMediaId);

            return $backgroundMedia->url;
        }

        return null;
    }

    /**
     * @param string $salesChannelId
     * @param Context $context
     *
     * @return array|mixed|null
     */
    public function getAdyenGivingCharityLogo(string $salesChannelId, Context $context): mixed
    {
        $charityLogoMediaId = $this->systemConfigService->get(
            self::BUNDLE_NAME . '.config.adyenGivingCharityLogo',
            $salesChannelId
        );

        if (!is_null($charityLogoMediaId)) {
            $criteria = new Criteria([$charityLogoMediaId]);
            $mediaCollection = $this->mediaRepository->search($criteria, $context);
            $charityLogoMedia = $mediaCollection->get($charityLogoMediaId);

            return $charityLogoMedia->url;
        }

        return null;
    }

    /**
     * @param string $salesChannelId
     *
     * @return array|mixed|null
     */
    public function getAdyenGivingCharityDescription(string $salesChannelId): mixed
    {
        return $this->systemConfigService->get(
            self::BUNDLE_NAME . '.config.adyenGivingCharityDescription',
            $salesChannelId
        );
    }

    /**
     * @param string $salesChannelId
     *
     * @return array|mixed|null
     */
    public function getAdyenGivingCharityName(string $salesChannelId): mixed
    {
        return $this->systemConfigService->get(
            self::BUNDLE_NAME . '.config.adyenGivingCharityName',
            $salesChannelId
        );
    }

    /**
     * @param string $salesChannelId
     *
     * @return array|mixed|null
     */
    public function getAdyenGivingCharityWebsite(string $salesChannelId): mixed
    {
        return $this->systemConfigService->get(
            self::BUNDLE_NAME . '.config.adyenGivingCharityWebsite',
            $salesChannelId
        );
    }

    /**
     * @param string $salesChannelId
     *
     * @return string|null
     */
    public function getDefaultDomainId(string $salesChannelId): ?string
    {
        return $this->systemConfigService->get(self::BUNDLE_NAME . '.config.defaultDomainId', $salesChannelId);
    }

    /**
     * @param string $salesChannelId
     *
     * @return null|bool
     */
    public function getIsOverrideDefaultDomainEnabled(string $salesChannelId): ?bool
    {
        return $this->systemConfigService->get(
            self::BUNDLE_NAME . '.config.enableOverrideDefaultDomain',
            $salesChannelId
        );
    }

    /**
     * Returns the refund strategy (FIFO, FILO or ratio) for gift card partial payments.
     *
     * @param string $salesChannelId
     *
     * @return string|null
     */
    public function getRefundStrategyForGiftcards(string $salesChannelId): ?string
    {
        return $this->systemConfigService->get(
            self::BUNDLE_NAME . '.config.refundStrategyGiftcard',
            $salesChannelId
        );
    }

    /**
     * @param string|null $salesChannelId
     *
     * @return string|null
     */
    public function getAdyenGivingTermsAndConditionsUrl(?string $salesChannelId = null): ?string
    {
        return $this->systemConfigService->get(
            self::BUNDLE_NAME . '.config.adyenGivingTermsAndConditions',
            $salesChannelId
        );
    }

    /**
     * @param string|null $salesChannelId
     *
     * @return string|null
     */
    public function getTosPageId(?string $salesChannelId = null): ?string
    {
        return $this->systemConfigService->get(
            'core.basicInformation.tosPage',
            $salesChannelId
        );
    }

    /**
     * @param string|null $salesChannelId
     *
     * @return string
     */
    public function getAddGiftCardOption(?string $salesChannelId = null): string
    {
        return $this->systemConfigService->get(
            self::BUNDLE_NAME . '.config.addGiftCardOption',
            $salesChannelId
        ) ?? 'showFields';
    }

    /**
     * @param string|null $salesChannelId
     *
     * @return string
     */
    public function getVoucherBlockPosition(?string $salesChannelId = null): string
    {
        return $this->systemConfigService->get(
            self::BUNDLE_NAME . '.config.voucherBlockPosition',
            $salesChannelId
        ) ?? 'belowOrderTotals';
    }

    /**
     * @param string|null $salesChannelId
     *
     * @return bool
     */
    public function getShowVouchersCheckout(?string $salesChannelId = null): bool
    {
        return (bool)$this->systemConfigService->get(
            self::BUNDLE_NAME . '.config.showVouchersCheckout',
            $salesChannelId
        );
    }

    /**
     * @param string|null $salesChannelId
     *
     * @return bool
     */
    public function getShowVouchersSeparately(?string $salesChannelId = null): bool
    {
        return (bool)$this->systemConfigService->get(
            self::BUNDLE_NAME . '.config.showVouchersSeparately',
            $salesChannelId
        );
    }

    /**
     * @param string|null $salesChannelId
     *
     * @return string[]
     */
    public function getApplePayExpressCheckoutPages(?string $salesChannelId = null): array
    {
        return $this->getExpressCheckoutPages(self::EXPRESS_CHECKOUT_METHOD_APPLE_PAY, $salesChannelId);
    }

    /**
     * @param string|null $salesChannelId
     *
     * @return string[]
     */
    public function getGooglePayExpressCheckoutPages(?string $salesChannelId = null): array
    {
        return $this->getExpressCheckoutPages(self::EXPRESS_CHECKOUT_METHOD_GOOGLE_PAY, $salesChannelId);
    }

    /**
     * @param string|null $salesChannelId
     *
     * @return string[]
     */
    public function getPayPalExpressCheckoutPages(?string $salesChannelId = null): array
    {
        return $this->getExpressCheckoutPages(self::EXPRESS_CHECKOUT_METHOD_PAYPAL, $salesChannelId);
    }

    /**
     * @param string $page
     * @param string|null $salesChannelId
     *
     * @return bool
     */
    public function isApplePayExpressCheckoutEnabledOnPage(string $page, ?string $salesChannelId = null): bool
    {
        return $this->isApplePayExpressCheckoutEnabled($salesChannelId)
            && in_array($page, $this->getApplePayExpressCheckoutPages($salesChannelId), true);
    }

    /**
     * @param string $page
     * @param string|null $salesChannelId
     *
     * @return bool
     */
    public function isGooglePayExpressCheckoutEnabledOnPage(string $page, ?string $salesChannelId = null): bool
    {
        return $this->isGooglePayExpressCheckoutEnabled($salesChannelId)
            && in_array($page, $this->getGooglePayExpressCheckoutPages($salesChannelId), true);
    }

    /**
     * @param string $page
     * @param string|null $salesChannelId
     *
     * @return bool
     */
    public function isPayPalExpressCheckoutEnabledOnPage(string $page, ?string $salesChannelId = null): bool
    {
        return $this->isPayPalExpressCheckoutEnabled($salesChannelId)
            && in_array($page, $this->getPayPalExpressCheckoutPages($salesChannelId), true);
    }

    /**
     * Returns the storefront pages selected for an express checkout payment method.
     * A setting that was never saved falls back to the pages express checkout was rendered on before
     * the placement became configurable. An empty selection is a merchant decision and is returned as is.
     *
     * @param string $method One of EXPRESS_CHECKOUT_METHODS
     * @param string|null $salesChannelId
     *
     * @return string[]
     */
    private function getExpressCheckoutPages(string $method, ?string $salesChannelId): array
    {
        $pages = $this->systemConfigService->get(
            self::BUNDLE_NAME . '.config.' . $method . self::EXPRESS_CHECKOUT_PAGES_KEY_SUFFIX,
            $salesChannelId
        );

        if (!is_array($pages)) {
            return self::DEFAULT_EXPRESS_CHECKOUT_PAGES;
        }

        return array_values(array_intersect($pages, self::EXPRESS_CHECKOUT_PAGES));
    }
}
