/*
 * Adyen plugin for Shopware 6
 *
 * Copyright (c) 2026 Adyen B.V.
 * This file is open source and available under the MIT license.
 * See the LICENSE file for more info.
 */

/**
 * The same rule as on the server (WebhookHmacSignatureValidator::isValidKey).
 *
 * @param {*} value
 * @returns {boolean} True for a hexadecimal key of an even length.
 */
export function isValidHmacKey(value) {
    return typeof value === 'string' && /^([0-9a-fA-F]{2})+$/.test(value);
}
