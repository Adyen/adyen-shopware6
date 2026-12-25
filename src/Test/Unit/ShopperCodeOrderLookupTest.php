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

use PHPUnit\Framework\TestCase;

/**
 * Static check of C-1: code that runs for a shopper request (Store API and storefront controllers, subscribers and
 * payment handlers) loads orders, transactions and payment responses only through OrderAccessService, from an
 * order it returned, or from an order or transaction ID that Shopware core already checked. The lookups below take a
 * raw ID and search every order; the call sites that may use them are in ALLOWED_CALLS, with the source of
 * their ID.
 */
class ShopperCodeOrderLookupTest extends TestCase
{
    private const SHOPPER_CODE = ['Controller/StoreApi', 'Storefront', 'Subscriber', 'Handlers'];

    /**
     * Methods that load or change order data by a raw ID without checking the shopper.
     */
    private const UNSCOPED_LOOKUPS = [
        'getWithOrderId',
        'getWithId',
        'getWithPspreference',
        'getPaymentTransactionStruct',
        'getFirstAdyenOrderTransaction',
        'getFirstAdyenOrderTransactionByStates',
        'getAdyenOrderTransactionsByStates',
        'getOrder',
        'getOrderById',
        'getOrderByOrderNumber',
        'getOrderByCriteria',
        'getAdyenPayments',
        'getAdyenPayment',
        'getAdyenPaymentsByOrderTransaction',
        'getRefundsByOrderId',
        'getRefundForOrderByPspReference',
        'getCaptureRequestsByOrderId',
        'getAllNotificationsByOrderNumber',
        'getPaymentStateDataFromId',
        'doCapture',
        'getRequiredCaptureAmount',
    ];

    /**
     * Repositories of order data, and their methods that read or write by ID.
     */
    private const ORDER_DATA_REPOSITORY = '/^(order|orderTransaction|adyenPaymentResponse|paymentResponse|'
        . 'adyenOrderTransaction|adyenPayment)Repository$/i';
    private const REPOSITORY_METHODS = ['search', 'searchIds', 'aggregate', 'update', 'upsert', 'create', 'delete'];

    /**
     * Allowed call sites (file::method object->call) and the source of their ID.
     */
    private const ALLOWED_CALLS = [
        'Controller/StoreApi/Payment/PaymentController.php::handlePaymentDetails orderTransactionRepository->update'
            => 'Transaction of the payment response of the order that OrderAccessService returned.',
        'Controller/StoreApi/Donate/DonateController.php::handleDonation orderTransactionRepository->update'
            => 'Transaction of the order that OrderAccessService returned.',
        'Handlers/PaymentResponseHandler.php::handleShopwareApis orderTransactionRepository->update'
            => 'Transaction of the payment transaction struct that Shopware core passes to the payment handler.',
    ];

    public function testShopperCodeHasNoUnscopedOrderLookup(): void
    {
        $violations = [];
        foreach ($this->shopperFiles() as $file) {
            foreach ($this->findings((string)file_get_contents($file)) as [$line, $site]) {
                $key = $this->relative($file) . '::' . $site;
                if (!isset(self::ALLOWED_CALLS[$key])) {
                    $violations[] = sprintf('%s (line %d)', $key, $line);
                }
            }
        }

        self::assertSame([], $violations, 'Shopper code must load order data through OrderAccessService.');
    }

    public function testEveryAllowedCallIsStillUsed(): void
    {
        $sites = [];
        foreach ($this->shopperFiles() as $file) {
            foreach ($this->findings((string)file_get_contents($file)) as [, $site]) {
                $sites[] = $this->relative($file) . '::' . $site;
            }
        }

        foreach (array_keys(self::ALLOWED_CALLS) as $key) {
            self::assertContains($key, $sites, 'Stale allowed call ' . $key);
        }
    }

    public function testTheCheckSeesTheLookupsOfTheSource(): void
    {
        $findings = $this->findings('<?php class A {
            public function a() { $this->paymentResponseService->getWithOrderId($id); }
            public function b() { $this->orderRepository->search($c, $x); fn() => $this->x->getOrder($id); }
            public function c() { $repository = $this->orderTransactionRepository; $repository->search($c, $x); }
            public function d() { $this->orderRepository->update([], $x); $this->cartService->getCart($t); }
        }');

        self::assertSame(
            [
                [2, 'a paymentResponseService->getWithOrderId'],
                [3, 'b orderRepository->search'],
                [3, 'b x->getOrder'],
                [4, 'c alias of orderTransactionRepository'],
                [5, 'd orderRepository->update'],
            ],
            $findings
        );
    }

    /**
     * @return string[]
     */
    private function shopperFiles(): array
    {
        $files = [];
        foreach (self::SHOPPER_CODE as $directory) {
            $iterator = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator(dirname(__DIR__, 2) . '/' . $directory)
            );
            foreach ($iterator as $file) {
                if ($file->isFile() && $file->getExtension() === 'php') {
                    $files[] = $file->getPathname();
                }
            }
        }
        self::assertNotEmpty($files);
        sort($files);

        return $files;
    }

    /**
     * @return array<array{int, string}> Line and "method object->call" of every unscoped lookup, and of every copy
     * of an order data repository into a variable, which would hide its calls from this check.
     */
    private function findings(string $source): array
    {
        $tokens = $this->tokens($source);
        $findings = [];
        $function = '';
        $count = count($tokens);
        for ($i = 0; $i < $count; $i++) {
            if ($tokens[$i]['id'] === T_FUNCTION && isset($tokens[$i + 1]) && $tokens[$i + 1]['id'] === T_STRING) {
                $function = $tokens[$i + 1]['text'];
            }
            if ($tokens[$i]['text'] !== '$this' || $i + 2 >= $count
                || !$this->isObjectOperator($tokens[$i + 1])
                || $tokens[$i + 2]['id'] !== T_STRING) {
                continue;
            }

            $object = $tokens[$i + 2]['text'];
            $isRepository = preg_match(self::ORDER_DATA_REPOSITORY, $object) === 1;
            $isCall = isset($tokens[$i + 3]) && $this->isObjectOperator($tokens[$i + 3]);
            if ($isRepository && !$isCall && $i > 0 && $tokens[$i - 1]['text'] === '=') {
                $findings[] = [$tokens[$i]['line'], $function . ' alias of ' . $object];
                continue;
            }
            if ($i + 5 >= $count || !$this->isObjectOperator($tokens[$i + 3])
                || $tokens[$i + 4]['id'] !== T_STRING || $tokens[$i + 5]['text'] !== '(') {
                continue;
            }

            $method = $tokens[$i + 4]['text'];
            if (in_array($method, self::UNSCOPED_LOOKUPS, true)
                || ($isRepository && in_array($method, self::REPOSITORY_METHODS, true))) {
                $findings[] = [$tokens[$i]['line'], $function . ' ' . $object . '->' . $method];
            }
        }

        return $findings;
    }

    /**
     * Tokens without whitespace and comments. token_get_all instead of PhpToken, which needs PHP 8.
     *
     * @return array<int, array{id: int|null, text: string, line: int}>
     */
    private function tokens(string $source): array
    {
        $tokens = [];
        // A character token has no line; it is on the line of the token before it.
        $line = 1;
        foreach (token_get_all($source) as $token) {
            if (is_array($token)) {
                [$id, $text, $line] = $token;
            } else {
                $id = null;
                $text = $token;
            }

            if (!in_array($id, [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
                $tokens[] = ['id' => $id, 'text' => $text, 'line' => $line];
            }
        }

        return $tokens;
    }

    private function isObjectOperator(array $token): bool
    {
        return $token['id'] === T_OBJECT_OPERATOR
            || (defined('T_NULLSAFE_OBJECT_OPERATOR') && $token['id'] === constant('T_NULLSAFE_OBJECT_OPERATOR'));
    }

    private function relative(string $file): string
    {
        return substr($file, strlen(dirname(__DIR__, 2)) + 1);
    }
}
