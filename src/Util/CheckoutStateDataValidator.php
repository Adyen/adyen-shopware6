<?php

namespace Adyen\Shopware\Util;

class CheckoutStateDataValidator
{
    protected array $stateDataRootKeys = [
        'paymentMethod',
        'billingAddress',
        'deliveryAddress',
        'riskData',
        'shopperName',
        'dateOfBirth',
        'telephoneNumber',
        'shopperEmail',
        'countryCode',
        'socialSecurityNumber',
        'browserInfo',
        'installments',
        'storePaymentMethod',
        'conversionId',
        'paymentData',
        'details',
        'origin',
        'billieData'
    ];

    /**
     * Keys of riskData that the Adyen web components send. Other keys of riskData, such as fraudOffset and
     * profileReference, change the risk scoring of the merchant and must never come from the storefront.
     */
    protected array $riskDataKeys = [
        'clientData'
    ];

    /**
     * @param array $stateData
     *
     * @return array
     */
    public function getValidatedAdditionalData(array $stateData): array
    {
        // Get validated state data array
        if (!empty($stateData)) {
            $stateData = DataArrayValidator::getArrayOnlyWithApprovedKeys($stateData, $this->stateDataRootKeys);
        }

        if (isset($stateData['riskData'])) {
            $riskData = is_array($stateData['riskData']) ?
                DataArrayValidator::getArrayOnlyWithApprovedKeys($stateData['riskData'], $this->riskDataKeys) :
                [];

            if (empty($riskData)) {
                unset($stateData['riskData']);
            } else {
                $stateData['riskData'] = $riskData;
            }
        }

        return $stateData;
    }
}
