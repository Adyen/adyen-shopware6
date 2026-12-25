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

namespace Adyen\Shopware\Test\Common;

use Doctrine\Common\Annotations\DocParser;
use Symfony\Component\Routing\Annotation\Route;

/**
 * Reads the route annotations of the controllers, as Shopware 6.4 and 6.5 do: on this plugin line the routes are
 * defined with annotations, which PHP 7.4 cannot read as attributes.
 */
final class RouteAnnotationReader
{
    /**
     * @param \ReflectionClass $class
     *
     * @return array<int, array{0: \ReflectionMethod, 1: Route}> Routes of the methods the class declares itself.
     */
    public static function routesOf(\ReflectionClass $class): array
    {
        $routes = [];
        foreach ($class->getMethods() as $method) {
            if ($method->getDeclaringClass()->getName() !== $class->getName()) {
                continue;
            }

            $annotations = self::parser()->parse(
                (string)$method->getDocComment(),
                'method ' . $class->getName() . '::' . $method->getName() . '()'
            );
            foreach ($annotations as $annotation) {
                if ($annotation instanceof Route) {
                    $routes[] = [$method, $annotation];
                }
            }
        }

        return $routes;
    }

    /**
     * Only @Route is read. The other annotations, such as the OpenAPI documentation, are skipped, so that the test
     * does not depend on their libraries.
     */
    private static function parser(): DocParser
    {
        $parser = new DocParser();
        $parser->setImports(['route' => Route::class]);
        $parser->setIgnoreNotImportedAnnotations(true);

        return $parser;
    }
}
