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
 * Copyright (c) 2021 Adyen B.V.
 * This file is open source and available under the MIT license.
 * See the LICENSE file for more info.
 *
 * Author: Adyen <shopware@adyen.com>
 */

namespace Adyen\Shopware\Test\Unit;

use Adyen\Shopware\Controller\AdminController;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Shopware checks the privileges of the Admin API caller only for routes with an _acl default. Without it, every
 * admin user and integration can call the route, whatever its role.
 */
class AdminControllerAclTest extends TestCase
{
    public function testEveryAdminRouteRequiresAPrivilege(): void
    {
        $routes = self::routes();
        $this->assertNotEmpty($routes);

        foreach ($routes as $name => $route) {
            $this->assertNotEmpty(
                $route->getDefaults()['_acl'] ?? null,
                sprintf('The route %s (%s) has no _acl privilege.', $name, $route->getPath())
            );
        }
    }

    #[DataProvider('routesThatChangePayments')]
    public function testRoutesThatChangePaymentsRequireTheOrderEditor(string $routeName, array $expectedAcl): void
    {
        $this->assertSame($expectedAcl, self::routes()[$routeName]->getDefaults()['_acl']);
    }

    public static function routesThatChangePayments(): array
    {
        return [
            'refund' => ['api.adyen_refund.post', ['order.editor']],
            'capture' => ['api.adyen_payment_capture.post', ['order.editor']],
            'reschedule notification' => ['admin.action.adyen.reschedule-notification', ['order.editor']],
            'verify credentials' => ['api.action.adyen.verify', ['system.plugin_maintain']],
        ];
    }

    /**
     * @return array<string, Route> keyed by route name
     */
    private static function routes(): array
    {
        $routes = [];
        foreach ((new \ReflectionClass(AdminController::class))->getMethods() as $method) {
            foreach ($method->getAttributes(Route::class) as $attribute) {
                $route = $attribute->newInstance();
                $routes[$route->getName()] = $route;
            }
        }

        return $routes;
    }
}
