/*
 * Adyen plugin for Shopware 6
 *
 * Copyright (c) 2026 Adyen B.V.
 * This file is open source and available under the MIT license.
 * See the LICENSE file for more info.
 */

// The characters PHP trim() removes, so the page accepts exactly what the server accepts.
const TRIM_CHARS = [' ', '\t', '\n', '\r', String.fromCharCode(0), String.fromCharCode(11)];

function phpTrim(value) {
    let start = 0;
    let end = value.length;

    while (start < end && TRIM_CHARS.includes(value[start])) {
        start += 1;
    }

    while (end > start && TRIM_CHARS.includes(value[end - 1])) {
        end -= 1;
    }

    return value.slice(start, end);
}

/**
 * The same rule as on the server (LiveEndpointUrlPrefix::isValid): the prefix is the start of the host name
 * [prefix]-checkout-live.adyenpayments.com, so only letters, digits and inner hyphens are valid.
 *
 * @param {*} value
 * @returns {boolean} True for an empty prefix or a prefix of Adyen.
 */
export function isValidLiveEndpointUrlPrefix(value) {
    const prefix = typeof value === 'string' ? phpTrim(value) : '';

    return prefix === '' || /^[A-Za-z0-9]+(?:-[A-Za-z0-9]+)*$/.test(prefix);
}
