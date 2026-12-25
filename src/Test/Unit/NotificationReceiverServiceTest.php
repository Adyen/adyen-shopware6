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
 * Copyright (c) 2021 Adyen B.V.
 * This file is open source and available under the MIT license.
 * See the LICENSE file for more info.
 *
 * Author: Adyen <shopware@adyen.com>
 */

namespace Adyen\Shopware\Test\Unit;

use Adyen\Shopware\Service\ConfigurationService;
use Adyen\Shopware\Service\NotificationReceiverService;
use Adyen\Shopware\Service\NotificationService;
use Adyen\Shopware\Service\WebhookHmacSignatureValidator;
use Adyen\Shopware\Service\WebhookSourceValidator;
use Adyen\Shopware\Test\Common\AdyenTestCase;
use Adyen\Shopware\Test\Common\PersonalDataTestTrait;
use Adyen\Shopware\Test\Common\RecordingLogger;
use Adyen\Webhook\Receiver\NotificationReceiver;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Symfony\Component\HttpFoundation\Request;

class NotificationReceiverServiceTest extends AdyenTestCase
{
    use PersonalDataTestTrait;

    public function testReceivedWebhookIsLoggedWithoutPersonalData(): void
    {
        $configurationService = $this->getSimpleMock(ConfigurationService::class);
        $configurationService->method('getNotificationUsername')->willReturn('user');
        $configurationService->method('getNotificationPassword')->willReturn('password');
        $configurationService->method('getMerchantAccount')->willReturn('MerchantECOM');
        $configurationService->method('getHmacKey')->willReturn('44782DEF');
        $configurationService->method('isWebhookSourceValidationEnabled')->willReturn(true);
        $hmacSignatureValidator = $this->getSimpleMock(WebhookHmacSignatureValidator::class);
        $hmacSignatureValidator->method('isValidKey')->willReturn(true);
        $hmacSignatureValidator->method('isValid')->willReturn(true);
        $sourceValidator = $this->getSimpleMock(WebhookSourceValidator::class);
        $sourceValidator->method('isAdyenAddress')->willReturn(true);

        $notificationReceiver = $this->getSimpleMock(NotificationReceiver::class);
        $notificationReceiver->method('isAuthenticated')->willReturn(true);
        $notificationReceiver->method('validateHmac')->willReturn(true);
        $notificationReceiver->method('isTestNotification')->willReturn(false);

        $notificationService = $this->getSimpleMock(NotificationService::class);
        $notificationService->method('isDuplicateNotification')->willReturn(false);
        $notificationService->expects($this->once())->method('insertNotification');

        $logger = new RecordingLogger();
        $service = new NotificationReceiverService(
            $configurationService,
            $notificationService,
            $notificationReceiver,
            $this->getSimpleMock(EntityRepository::class),
            $hmacSignatureValidator,
            $sourceValidator,
            $logger
        );

        $service->process(
            new Request([], [
                'live' => 'false',
                'notificationItems' => [['NotificationRequestItem' => self::webhookItemWithPersonalData()]],
            ]),
            'sales-channel-1'
        );

        $this->assertNoPersonalDataLogged($logger);
        $this->assertStringContainsString('"pspReference":"PSP123"', $logger->dump());
        $this->assertStringContainsString('"eventCode":"AUTHORISATION"', $logger->dump());
    }
}
