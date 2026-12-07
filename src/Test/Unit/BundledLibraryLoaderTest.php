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
 * Copyright (c) 2026 Adyen B.V.
 * This file is open source and available under the MIT license.
 * See the LICENSE file for more info.
 *
 * Author: Adyen <shopware@adyen.com>
 */

namespace Adyen\Shopware\Test\Unit;

use Adyen\Shopware\Util\BundledLibraryLoader;
use PHPUnit\Framework\TestCase;

class BundledLibraryLoaderTest extends TestCase
{
    private string $vendorDir;
    private string $namespace;
    private ?\Closure $registeredLoader = null;

    protected function setUp(): void
    {
        $this->vendorDir = sys_get_temp_dir() . '/adyen-bundled-loader-' . bin2hex(random_bytes(6));
        $this->namespace = 'BundledLoaderFixture' . bin2hex(random_bytes(6));
    }

    protected function tearDown(): void
    {
        if ($this->registeredLoader !== null) {
            spl_autoload_unregister($this->registeredLoader);
        }

        $this->removeDirectory($this->vendorDir);
    }

    public function testLoadsClassesOfMissingLibraryFromItsDirectory(): void
    {
        $this->writeClass('api/src', 'Client');

        $this->registeredLoader = (new BundledLibraryLoader([
            $this->namespace . '\\' => [
                'probeClass' => $this->namespace . '\\Client',
                'directory' => $this->vendorDir . '/api/src/',
            ],
        ]))->register();

        static::assertNotNull($this->registeredLoader);
        static::assertTrue(class_exists($this->namespace . '\\Client'));
    }

    public function testDoesNotRegisterWhenEveryLibraryIsAlreadyLoadable(): void
    {
        $this->writeClass('api/src', 'Client');

        $loader = new BundledLibraryLoader([
            'Adyen\\Shopware\\Util\\' => [
                'probeClass' => BundledLibraryLoader::class,
                'directory' => $this->vendorDir . '/api/src/',
            ],
        ]);

        static::assertNull($loader->register());
    }

    public function testLoadsMissingWebhookLibraryWhenApiLibraryIsAlreadyLoadable(): void
    {
        $this->writeClass('webhook/src', 'Notification', 'Webhook');

        $this->registeredLoader = (new BundledLibraryLoader([
            'Adyen\\Shopware\\Util\\' => [
                'probeClass' => BundledLibraryLoader::class,
                'directory' => $this->vendorDir . '/api/src/',
            ],
            $this->namespace . '\\Webhook\\' => [
                'probeClass' => $this->namespace . '\\Webhook\\Notification',
                'directory' => $this->vendorDir . '/webhook/src/',
            ],
        ]))->register();

        static::assertNotNull($this->registeredLoader);
        static::assertTrue(class_exists($this->namespace . '\\Webhook\\Notification'));
    }

    public function testSkipsLibraryWhoseDirectoryDoesNotExist(): void
    {
        $loader = new BundledLibraryLoader([
            $this->namespace . '\\' => [
                'probeClass' => $this->namespace . '\\Client',
                'directory' => $this->vendorDir . '/missing/src/',
            ],
        ]);

        static::assertNull($loader->register());
    }

    public function testLongerPrefixWinsRegardlessOfConfigurationOrder(): void
    {
        $this->writeClass('api/src', 'Client');
        $this->writeClass('webhook/src', 'Notification', 'Webhook');

        $this->registeredLoader = (new BundledLibraryLoader([
            $this->namespace . '\\' => [
                'probeClass' => $this->namespace . '\\Client',
                'directory' => $this->vendorDir . '/api/src/',
            ],
            $this->namespace . '\\Webhook\\' => [
                'probeClass' => $this->namespace . '\\Webhook\\Notification',
                'directory' => $this->vendorDir . '/webhook/src/',
            ],
        ]))->register();

        static::assertTrue(class_exists($this->namespace . '\\Webhook\\Notification'));
    }

    public function testIgnoresClassWithoutFileInLibraryDirectory(): void
    {
        $this->writeClass('api/src', 'Client');

        $this->registeredLoader = (new BundledLibraryLoader([
            $this->namespace . '\\' => [
                'probeClass' => $this->namespace . '\\Client',
                'directory' => $this->vendorDir . '/api/src/',
            ],
        ]))->register();

        static::assertFalse(class_exists($this->namespace . '\\DoesNotExist'));
    }

    public function testAdyenLibrariesAreNotRegisteredWhenTheProjectProvidesThem(): void
    {
        mkdir($this->vendorDir . '/php-webhook-module/src', 0777, true);
        mkdir($this->vendorDir . '/php-api-library/src/Adyen', 0777, true);

        static::assertNull(BundledLibraryLoader::forAdyenLibraries($this->vendorDir)->register());
    }

    private function writeClass(string $directory, string $className, string $subNamespace = ''): void
    {
        $namespace = $subNamespace === '' ? $this->namespace : $this->namespace . '\\' . $subNamespace;
        $path = $this->vendorDir . '/' . $directory;

        if (!is_dir($path)) {
            mkdir($path, 0777, true);
        }

        file_put_contents(
            $path . '/' . $className . '.php',
            sprintf("<?php\nnamespace %s;\nclass %s {}\n", $namespace, $className)
        );
    }

    private function removeDirectory(string $directory): void
    {
        if (!is_dir($directory)) {
            return;
        }

        $items = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );

        foreach ($items as $item) {
            $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
        }

        rmdir($directory);
    }
}
