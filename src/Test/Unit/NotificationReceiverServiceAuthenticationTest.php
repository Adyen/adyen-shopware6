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

use Adyen\Shopware\Service\ConfigurationService;
use Adyen\Shopware\Service\NotificationReceiverService;
use Adyen\Shopware\Service\NotificationService;
use Adyen\Shopware\Service\WebhookHmacSignatureValidator;
use Adyen\Shopware\Service\WebhookSourceValidator;
use Adyen\Shopware\Test\Common\AdyenTestCase;
use Adyen\Shopware\Test\Common\RecordingLogger;
use Adyen\Webhook\Exception\AuthenticationException;
use Adyen\Webhook\Receiver\NotificationReceiver;
use PHPUnit\Framework\MockObject\MockObject;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Symfony\Component\HttpFoundation\Request;

/**
 * A webhook changes the payment state of an order, so it is processed only when it comes from an address of Adyen,
 * passes basic authentication and every item carries a valid HMAC signature.
 */
class NotificationReceiverServiceAuthenticationTest extends AdyenTestCase
{
    private const SALES_CHANNEL_ID = 'sales-channel-1';
    private const HMAC_KEY = '44782DEF547AAA06C910C43932B1EB0C71FC68D9D0C057550C48EC2ACF6BA056';
    private const ADYEN_IP = '82.199.90.162';

    private ConfigurationService&MockObject $configurationService;
    private NotificationReceiver&MockObject $notificationReceiver;
    private NotificationService&MockObject $notificationService;
    private WebhookSourceValidator&MockObject $sourceValidator;
    private RecordingLogger $logger;

    protected function setUp(): void
    {
        parent::setUp();

        $this->configurationService = $this->getSimpleMock(ConfigurationService::class);
        $this->configurationService->method('getNotificationUsername')->willReturn('user');
        $this->configurationService->method('getNotificationPassword')->willReturn('password');
        $this->configurationService->method('getMerchantAccount')->willReturn('TestMerchant');
        $this->notificationReceiver = $this->getSimpleMock(NotificationReceiver::class);
        $this->notificationReceiver->method('isTestNotification')->willReturn(false);
        $this->notificationService = $this->getSimpleMock(NotificationService::class);
        $this->notificationService->method('isDuplicateNotification')->willReturn(false);
        $this->sourceValidator = $this->getSimpleMock(WebhookSourceValidator::class);
        $this->logger = new RecordingLogger();
    }

    public function testProcessesASignedWebhookOfAdyen(): void
    {
        $this->givenTrustedSender();
        $this->notificationService->expects(self::exactly(2))->method('insertNotification');

        $response = $this->createService()->process(
            $this->createRequest([self::item(), self::item()]),
            self::SALES_CHANNEL_ID
        );

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('[accepted]', json_decode((string)$response->getContent()));
    }

    public function testRejectsAWebhookFromAnotherAddress(): void
    {
        $this->configurationService->method('isWebhookSourceValidationEnabled')->willReturn(true);
        $this->configurationService->method('getHmacKey')->willReturn(self::HMAC_KEY);
        $this->sourceValidator->method('isAdyenAddress')->with('10.0.0.1')->willReturn(false);
        $this->notificationReceiver->expects(self::never())->method('isAuthenticated');

        $this->assertRejected($this->createRequest([self::item()], '10.0.0.1'));
        self::assertStringContainsString('10.0.0.1', $this->logger->dump());
    }

    public function testDoesNotCheckTheAddressWhenTheMerchantDisabledTheCheck(): void
    {
        $this->configurationService->method('isWebhookSourceValidationEnabled')->willReturn(false);
        $this->configurationService->method('getHmacKey')->willReturn(self::HMAC_KEY);
        $this->notificationReceiver->method('isAuthenticated')->willReturn(true);
        $this->sourceValidator->expects(self::never())->method('isAdyenAddress');
        $this->notificationService->expects(self::once())->method('insertNotification');

        $response = $this->createService()->process(
            $this->createRequest([self::item()], '10.0.0.1'),
            self::SALES_CHANNEL_ID
        );

        self::assertSame(200, $response->getStatusCode());
    }

    public function testRejectsWrongBasicAuthentication(): void
    {
        $this->givenTrustedSender();
        $this->notificationReceiver = $this->getSimpleMock(NotificationReceiver::class);
        $this->notificationReceiver->method('isAuthenticated')->willReturn(false);

        $this->assertRejected($this->createRequest([self::item()]));
    }

    public function testRejectsWrongBasicAuthenticationOfATestWebhook(): void
    {
        $this->givenTrustedSender();
        $this->notificationReceiver = $this->getSimpleMock(NotificationReceiver::class);
        $this->notificationReceiver->method('isAuthenticated')
            ->willThrowException(new AuthenticationException('username and/or password are not the same'));

        $this->assertRejected($this->createRequest([self::item()]));
    }

    /**
     * @dataProvider provideUnusableKeys
     */
    public function testRejectsEveryWebhookWithoutAnHmacKey(mixed $key): void
    {
        $this->sourceValidator->method('isAdyenAddress')->willReturn(true);
        $this->configurationService->method('isWebhookSourceValidationEnabled')->willReturn(true);
        $this->configurationService->method('getHmacKey')->willReturn($key);
        $this->notificationReceiver->method('isAuthenticated')->willReturn(true);

        $this->assertRejected($this->createRequest([self::item()]));
    }

    public static function provideUnusableKeys(): iterable
    {
        yield 'not configured' => [null];
        yield 'empty' => [''];
        yield 'not hexadecimal' => ['not-a-key'];
    }

    public function testRejectsTheWholeWebhookWhenOneItemIsNotSigned(): void
    {
        $this->givenTrustedSender();
        $unsigned = array_diff_key(self::item(), ['additionalData' => true]);

        $this->assertRejected($this->createRequest([self::item(), $unsigned]));
    }

    public function testRejectsAChangedItem(): void
    {
        $this->givenTrustedSender();

        $this->assertRejected($this->createRequest([array_replace(self::item(), ['success' => 'false'])]));
        self::assertStringNotContainsString(self::HMAC_KEY, $this->logger->dump());
    }

    private function givenTrustedSender(): void
    {
        $this->configurationService->method('isWebhookSourceValidationEnabled')->willReturn(true);
        $this->configurationService->method('getHmacKey')->willReturn(self::HMAC_KEY);
        $this->sourceValidator->method('isAdyenAddress')->with(self::ADYEN_IP)->willReturn(true);
        $this->notificationReceiver->method('isAuthenticated')->willReturn(true);
    }

    private function assertRejected(Request $request): void
    {
        $this->notificationService->expects(self::never())->method('insertNotification');

        $response = $this->createService()->process($request, self::SALES_CHANNEL_ID);

        self::assertSame(401, $response->getStatusCode());
        self::assertSame(
            ['success' => false, 'message' => 'Unauthorized'],
            json_decode((string)$response->getContent(), true)
        );
    }

    private function createService(): NotificationReceiverService
    {
        return new NotificationReceiverService(
            $this->configurationService,
            $this->notificationService,
            $this->notificationReceiver,
            $this->getSimpleMock(EntityRepository::class),
            new WebhookHmacSignatureValidator(),
            $this->sourceValidator,
            $this->logger
        );
    }

    private function createRequest(array $items, string $clientIp = self::ADYEN_IP): Request
    {
        return new Request([], [
            'live' => 'false',
            'notificationItems' => array_map(static fn(array $item) => ['NotificationRequestItem' => $item], $items),
        ], [], [], [], ['REMOTE_ADDR' => $clientIp]);
    }

    /**
     * The example of https://docs.adyen.com/development-resources/webhooks/secure-webhooks/verify-hmac-signatures
     */
    private static function item(): array
    {
        return [
            'additionalData' => ['hmacSignature' => 'coqCmt/IZ4E3CzPvMY8zTjQVL5hYJUiBRg8UU+iCWo0='],
            'amount' => ['value' => 1130, 'currency' => 'EUR'],
            'pspReference' => '7914073381342284',
            'eventCode' => 'AUTHORISATION',
            'merchantAccountCode' => 'TestMerchant',
            'merchantReference' => 'TestPayment-1407325143704',
            'paymentMethod' => 'visa',
            'success' => 'true',
        ];
    }
}
