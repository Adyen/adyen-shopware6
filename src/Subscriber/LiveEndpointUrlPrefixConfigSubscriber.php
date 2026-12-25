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

namespace Adyen\Shopware\Subscriber;

use Adyen\Shopware\Exception\InvalidLiveEndpointUrlPrefixException;
use Adyen\Shopware\Service\ConfigurationService;
use Adyen\Shopware\Service\LiveEndpointUrlPrefix;
use Shopware\Core\System\SystemConfig\Event\BeforeSystemConfigMultipleChangedEvent;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * Rejects an invalid live endpoint URL prefix on every save, also through the Admin API and the console, which the
 * check of the configuration page does not cover. The event comes before anything of the call is written.
 */
class LiveEndpointUrlPrefixConfigSubscriber implements EventSubscriberInterface
{
    private const KEY = ConfigurationService::BUNDLE_NAME . '.config.liveEndpointUrlPrefix';

    public static function getSubscribedEvents(): array
    {
        return [BeforeSystemConfigMultipleChangedEvent::class => 'validate'];
    }

    public function validate(BeforeSystemConfigMultipleChangedEvent $event): void
    {
        foreach ($event->getConfig() as $key => $value) {
            // SystemConfigService trims the key only after this event.
            if (trim((string)$key) !== self::KEY) {
                continue;
            }

            if (!LiveEndpointUrlPrefix::isValid(LiveEndpointUrlPrefix::normalize($value))) {
                throw new InvalidLiveEndpointUrlPrefixException();
            }
        }
    }
}
