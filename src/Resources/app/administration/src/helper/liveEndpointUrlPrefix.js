/*
 * Adyen plugin for Shopware 6
 *
 * Copyright (c) 2026 Adyen B.V.
 * This file is open source and available under the MIT license.
 * See the LICENSE file for more info.
 */

/**
 * The same rule as on the server (LiveEndpointUrlPrefix::isValid): the prefix is the start of the host name
 * [prefix]-checkout-live.adyenpayments.com, so only letters, digits and inner hyphens are valid.
 *
 * @param {*} value
 * @returns {boolean} True for an empty prefix or a prefix of Adyen.
 */
export function isValidLiveEndpointUrlPrefix(value) {
    // The characters PHP trim() removes, so that the page accepts exactly what the server accepts.
    const prefix = typeof value === 'string' ? value.replace(/^[ \t\n\r\0\x0B]+|[ \t\n\r\0\x0B]+$/g, '') : '';

    return prefix === '' || /^[A-Za-z0-9]+(?:-[A-Za-z0-9]+)*$/.test(prefix);
}
