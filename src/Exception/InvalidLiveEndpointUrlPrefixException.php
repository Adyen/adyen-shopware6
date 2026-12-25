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

namespace Adyen\Shopware\Exception;

use Shopware\Core\Framework\ShopwareHttpException;
use Symfony\Component\HttpFoundation\Response;

/**
 * Extends ShopwareHttpException, as HttpException is not available on every supported Shopware 6.4 version.
 */
class InvalidLiveEndpointUrlPrefixException extends ShopwareHttpException
{
    public function __construct()
    {
        parent::__construct(
            'The live endpoint URL prefix is invalid: it can contain only letters, digits and hyphens. Copy it from '
                . 'your live Customer Area > Developers > API URLs > Prefix.'
        );
    }

    public function getErrorCode(): string
    {
        return 'ADYEN__INVALID_LIVE_ENDPOINT_URL_PREFIX';
    }

    public function getStatusCode(): int
    {
        return Response::HTTP_BAD_REQUEST;
    }
}
