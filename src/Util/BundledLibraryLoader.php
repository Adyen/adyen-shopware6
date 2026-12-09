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

namespace Adyen\Shopware\Util;

final class BundledLibraryLoader
{
    /**
     * @param array<string, array{probeClass: string, directory: string}> $libraries keyed by PSR-4 namespace prefix
     */
    public function __construct(private readonly array $libraries)
    {
    }

    public static function forAdyenLibraries(string $vendorDir): self
    {
        return new self([
            'Adyen\\Webhook\\' => [
                'probeClass' => \Adyen\Webhook\Notification::class,
                'directory' => $vendorDir . '/php-webhook-module/src/',
            ],
            'Adyen\\' => [
                'probeClass' => \Adyen\Client::class,
                'directory' => $vendorDir . '/php-api-library/src/Adyen/',
            ],
        ]);
    }

    public function register(): ?\Closure
    {
        $directories = $this->directoriesOfMissingLibraries();
        if ($directories === []) {
            return null;
        }

        $loader = static function (string $class) use ($directories): void {
            foreach ($directories as $prefix => $directory) {
                if (!str_starts_with($class, $prefix)) {
                    continue;
                }

                $file = $directory . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
                if (is_file($file)) {
                    require_once $file;
                }

                return;
            }
        };

        spl_autoload_register($loader);

        return $loader;
    }

    /**
     * @return array<string, string>
     */
    private function directoriesOfMissingLibraries(): array
    {
        $directories = [];
        foreach ($this->libraries as $prefix => $library) {
            if (class_exists($library['probeClass']) || !is_dir($library['directory'])) {
                continue;
            }

            $directories[$prefix] = $library['directory'];
        }

        uksort($directories, static fn (string $a, string $b): int => strlen($b) <=> strlen($a));

        return $directories;
    }
}
