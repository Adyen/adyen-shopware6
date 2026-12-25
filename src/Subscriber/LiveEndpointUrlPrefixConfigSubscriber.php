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
use Shopware\Core\System\SystemConfig\Event\BeforeSystemConfigChangedEvent;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * Rejects an invalid live endpoint URL prefix on every save, also through the Admin API and the console, which the
 * check of the configuration page does not cover. Shopware 6.4 and 6.5 dispatch the event for each key before that
 * key is written, so the invalid prefix is never saved.
 */
class LiveEndpointUrlPrefixConfigSubscriber implements EventSubscriberInterface
{
    private const KEY = ConfigurationService::BUNDLE_NAME . '.config.liveEndpointUrlPrefix';

    public static function getSubscribedEvents(): array
    {
        return [BeforeSystemConfigChangedEvent::class => 'validate'];
    }

    public function validate(BeforeSystemConfigChangedEvent $event): void
    {
        // SystemConfigService trims the key before this event.
        if ($event->getKey() !== self::KEY) {
            return;
        }

        if (!LiveEndpointUrlPrefix::isValid(LiveEndpointUrlPrefix::normalize($event->getValue()))) {
            throw new InvalidLiveEndpointUrlPrefixException();
        }
    }
}
