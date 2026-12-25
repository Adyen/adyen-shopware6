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

use Adyen\Shopware\Controller\StoreApi\Donate\DonateController;
use Adyen\Shopware\Controller\StoreApi\Payment\PaymentController;
use Adyen\Shopware\Storefront\Controller\FrontendProxyController;
use Adyen\Shopware\Storefront\Controller\NotificationReceiverController;
use PHPUnit\Framework\TestCase;
use Shopware\Core\PlatformRequest;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Any shopper can call a Store API route with the public access key of the sales channel. A route that takes an
 * order ID therefore requires a logged-in shopper or guest and loads the order through OrderAccessService, which
 * returns only an order of that shopper. Every other route is listed in ROUTES_WITHOUT_ORDER_ID with the reason
 * it needs no order check, so that a new route fails this test until it is classified.
 */
class StoreApiRouteAccessTest extends TestCase
{
    /**
     * Routes that read or change the order of the order ID in the request, with the method that checks the order.
     */
    private const ORDER_ROUTES = [
        'store-api.action.adyen.payment-details' => [PaymentController::class, 'handlePaymentDetails'],
        'store-api.action.adyen.payment-status' => [PaymentController::class, 'handlePaymentStatus'],
        'store-api.action.adyen.set-payment' => [PaymentController::class, 'updatePaymentMethod'],
        'store-api.action.adyen.donate' => [DonateController::class, 'handleDonation'],
    ];

    /**
     * Routes without an order ID, and why they need no order check.
     */
    private const ROUTES_WITHOUT_ORDER_ID = [
        'store-api.action.adyen.payment-methods' => 'Payment methods for the cart of the context token.',
        'store-api.action.adyen.payment-methods.balance' => 'Gift card balance of the card data in the request.',
        'store-api.action.adyen.orders.cancel' => 'Cancels the Adyen partial order of the orderData and pspReference '
            . 'that only the shopper who created it received.',
        'store-api.action.adyen.giftcard' => 'Gift card state data of the cart of the context token.',
        'store-api.action.adyen.giftcard.remove' => 'Removes state data only of the context token.',
        'store-api.action.adyen.giftcard.fetch' => 'Gift cards of the cart of the context token.',
        'store-api.adyen.notification' => 'Adyen webhook, authenticated by the source IP check, Basic auth and HMAC.',
    ];

    /**
     * Storefront routes that take an order or transaction ID and load the order themselves.
     */
    private const STOREFRONT_ORDER_ROUTES = [
        'payment.adyen.proxy-finalize-transaction' => [FrontendProxyController::class, 'finalizeTransaction'],
        'payment.adyen.proxy-handle-payment' => [FrontendProxyController::class, 'handlePayment'],
        'payment.adyen.proxy-handle-payment-express-product' => [
            FrontendProxyController::class,
            'handlePaymentExpressProduct',
        ],
    ];

    /**
     * Storefront routes that pass the request with its order ID to the method that loads the order.
     */
    private const STOREFRONT_DELEGATING_ROUTES = [
        'payment.adyen.proxy-payment-status' => ['paymentStatus', 'handlePaymentStatus'],
        'payment.adyen.proxy-payment-details' => ['paymentDetails', 'handlePaymentDetails'],
        'payment.adyen.proxy-set-payment' => ['setPaymentMethod', 'updatePaymentMethod'],
        'payment.adyen.proxy-donate' => ['donate', 'handleDonation'],
    ];

    /**
     * Storefront routes that need no order check of the plugin, and why.
     */
    private const STOREFRONT_ROUTES_WITHOUT_ORDER_CHECK = [
        'payment.adyen.proxy-checkout-order' => 'Creates an order from the cart of the context token.',
        'payment.adyen.proxy-checkout-order-express-product' => 'Creates an order from the express cart of the '
            . 'session.',
        'payment.adyen.proxy-payment-methods' => 'Payment methods for the cart of the context token.',
        'payment.adyen.proxy-cancel-adyen-order' => 'Cancels the Adyen partial order of the orderData and '
            . 'pspReference that only the shopper who created it received.',
        'payment.adyen.proxy-check-balance' => 'Gift card balance of the card data in the request.',
        'payment.adyen.proxy-store-giftcard-state-data' => 'Gift card state data of the cart of the context token.',
        'payment.adyen.proxy-remove-giftcard-state-data' => 'Removes state data only of the context token.',
        'payment.adyen.proxy-fetch-redeemed-giftcards' => 'Gift cards of the cart of the context token.',
        'payment.adyen.proxy-express-checkout-config' => 'Express checkout configuration of the product or cart.',
        'payment.adyen.proxy-express-checkout-update-paypal-order' => 'Updates the PayPal order of the express cart '
            . 'of the session.',
        'payment.adyen.proxy-paypal-order' => 'Creates a PayPal order from the cart of the context token.',
        'payment.adyen.proxy-paypal-order-finalize' => 'Creates the order from the cart of the context token.',
        'payment.adyen.proxy-paypal-express-order' => 'Creates a PayPal order from the express cart of the session.',
        'payment.adyen.proxy-paypal-express-order-finalize' => 'Creates the order from the express cart of the '
            . 'session.',
        'payment.adyen.notification' => 'Adyen webhook, authenticated by the source IP check, Basic auth and HMAC.',
    ];

    public function testEveryStoreApiRouteIsClassified(): void
    {
        $routes = self::storeApiRoutes();
        self::assertNotEmpty($routes);

        foreach ($routes as $name => $route) {
            self::assertTrue(
                isset(self::ORDER_ROUTES[$name]) || isset(self::ROUTES_WITHOUT_ORDER_ID[$name]),
                sprintf(
                    'The Store API route %s (%s) is not classified. A route that takes an order ID belongs in '
                    . 'ORDER_ROUTES, any other route in ROUTES_WITHOUT_ORDER_ID with the reason it needs no order '
                    . 'check.',
                    $name,
                    $route->getPath()
                )
            );
        }

        foreach (array_keys(self::ORDER_ROUTES + self::ROUTES_WITHOUT_ORDER_ID) as $name) {
            self::assertArrayHasKey($name, $routes, sprintf('The classified route %s does not exist.', $name));
        }
    }

    public function testOrderRoutesRequireALoggedInShopperOrGuest(): void
    {
        $routes = self::storeApiRoutes();

        foreach (array_keys(self::ORDER_ROUTES) as $name) {
            $defaults = $routes[$name]->getDefaults();
            self::assertTrue($defaults[PlatformRequest::ATTRIBUTE_LOGIN_REQUIRED] ?? false, $name);
            self::assertTrue($defaults[PlatformRequest::ATTRIBUTE_LOGIN_REQUIRED_ALLOW_GUEST] ?? false, $name);
        }
    }

    public function testOrderRoutesLoadTheOrderOfTheShopper(): void
    {
        foreach (self::ORDER_ROUTES + self::STOREFRONT_ORDER_ROUTES as $name => [$class, $method]) {
            $source = self::methodSource($class, $method);
            if ($class === FrontendProxyController::class && str_contains($source, '$this->canPayOrder(')) {
                continue;
            }

            self::assertMatchesRegularExpression(
                '/\$this->orderAccessService->findOrder(Transaction)?\(/',
                $source,
                sprintf('The route %s does not load the order through OrderAccessService.', $name)
            );
        }
    }

    public function testPaymentProxiesCheckTheOrderBeforeTheCoreRoute(): void
    {
        self::assertStringContainsString(
            '$this->orderAccessService->findOrder(',
            self::methodSource(FrontendProxyController::class, 'canPayOrder')
        );

        foreach (['handlePayment', 'handlePaymentExpressProduct'] as $method) {
            $source = self::methodSource(FrontendProxyController::class, $method);
            $check = strpos($source, 'if (!$this->canPayOrder(');
            $load = strpos($source, '$this->handlePaymentMethodRoute->load(');

            self::assertNotFalse($check, $method);
            self::assertNotFalse($load, $method);
            self::assertLessThan($load, $check, $method);
        }
    }

    public function testEveryStorefrontRouteIsClassified(): void
    {
        $routes = self::storefrontRoutes();
        self::assertNotEmpty($routes);
        $classified = self::STOREFRONT_ORDER_ROUTES + self::STOREFRONT_DELEGATING_ROUTES
            + self::STOREFRONT_ROUTES_WITHOUT_ORDER_CHECK;

        foreach ($routes as $name => $path) {
            self::assertArrayHasKey(
                $name,
                $classified,
                sprintf(
                    'The storefront route %s (%s) is not classified. A route that takes an order ID belongs in '
                    . 'STOREFRONT_ORDER_ROUTES or STOREFRONT_DELEGATING_ROUTES, any other route in '
                    . 'STOREFRONT_ROUTES_WITHOUT_ORDER_CHECK with the reason it needs no order check.',
                    $name,
                    $path
                )
            );
        }

        foreach (array_keys($classified) as $name) {
            self::assertArrayHasKey($name, $routes, sprintf('The classified route %s does not exist.', $name));
        }
    }

    public function testDelegatingStorefrontRoutesPassTheRequestToAMethodThatLoadsTheOrder(): void
    {
        $checkingMethods = array_column(self::ORDER_ROUTES, 1);

        foreach (self::STOREFRONT_DELEGATING_ROUTES as $name => [$action, $delegate]) {
            self::assertContains($delegate, $checkingMethods, $name);
            self::assertMatchesRegularExpression(
                '/->' . $delegate . '\(\s*\$request,/',
                self::methodSource(FrontendProxyController::class, $action),
                sprintf('The route %s does not pass the request to %s.', $name, $delegate)
            );
        }
    }

    /**
     * Symfony fills a route action argument from a request attribute of the same name. The express checkout
     * customer of the storefront session gives access to an order, so no Store API action takes it.
     */
    public function testNoStoreApiRouteTakesTheExpressCheckoutCustomer(): void
    {
        foreach (self::storeApiRouteMethods() as $name => $method) {
            foreach ($method->getParameters() as $parameter) {
                self::assertNotSame(
                    'expressCustomerId',
                    $parameter->getName(),
                    sprintf('The Store API route %s takes the express checkout customer as an argument.', $name)
                );
            }
        }
    }

    /**
     * @return array<string, Route> Routes of the Store API controllers, keyed by route name.
     */
    private static function storeApiRoutes(): array
    {
        return array_map(
            static fn(\ReflectionMethod $method): Route => self::routeOf($method),
            self::storeApiRouteMethods()
        );
    }

    private static function routeOf(\ReflectionMethod $method): Route
    {
        foreach ($method->getAttributes(Route::class) as $attribute) {
            $route = $attribute->newInstance();
            if (str_starts_with((string)$route->getPath(), '/store-api/')) {
                return $route;
            }
        }

        throw new \LogicException($method->getName() . ' has no Store API route.');
    }

    /**
     * @return array<string, \ReflectionMethod> Action methods of the Store API routes, keyed by route name.
     */
    private static function storeApiRouteMethods(): array
    {
        $directory = dirname(__DIR__, 2) . '/Controller/StoreApi';
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($directory));
        $routes = [];

        foreach ($iterator as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }

            $class = 'Adyen\\Shopware\\Controller\\StoreApi\\'
                . str_replace('/', '\\', substr($file->getPathname(), strlen($directory) + 1, -4));
            foreach ((new \ReflectionClass($class))->getMethods() as $method) {
                foreach ($method->getAttributes(Route::class) as $attribute) {
                    $route = $attribute->newInstance();
                    if (str_starts_with((string)$route->getPath(), '/store-api/')) {
                        $routes[$route->getName()] = $method;
                    }
                }
            }
        }

        return $routes;
    }

    /**
     * @return array<string, string> Paths of the storefront routes, keyed by route name.
     */
    private static function storefrontRoutes(): array
    {
        $routes = [];
        foreach ([FrontendProxyController::class, NotificationReceiverController::class] as $class) {
            foreach ((new \ReflectionClass($class))->getMethods() as $method) {
                foreach ($method->getAttributes(Route::class) as $attribute) {
                    $route = $attribute->newInstance();
                    if ($route->getName() !== null) {
                        $routes[$route->getName()] = (string)$route->getPath();
                    }
                }
            }
        }

        return $routes;
    }

    private static function methodSource(string $class, string $method): string
    {
        $reflection = new \ReflectionMethod($class, $method);
        $lines = file((string)$reflection->getFileName());

        return implode('', array_slice(
            $lines,
            $reflection->getStartLine() - 1,
            $reflection->getEndLine() - $reflection->getStartLine() + 1
        ));
    }
}
