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
        'billieData',
        'bankAccount'
    ];

    /**
     * Keys of riskData that the Adyen web components send. Other keys of riskData, such as fraudOffset and
     * profileReference, change the risk scoring of the merchant and must never come from the storefront.
     */
    protected array $riskDataKeys = [
        'clientData'
    ];

    /**
     * Keys of bankAccount that the Ratepay Direct Debit component sends.
     */
    protected array $bankAccountKeys = [
        'iban',
        'ownerName',
        'countryCode'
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

        $stateData = $this->keepApprovedNestedKeys($stateData, 'riskData', $this->riskDataKeys);

        return $this->keepApprovedNestedKeys($stateData, 'bankAccount', $this->bankAccountKeys);
    }

    private function keepApprovedNestedKeys(array $stateData, string $rootKey, array $approvedKeys): array
    {
        if (!isset($stateData[$rootKey])) {
            return $stateData;
        }

        // The approved nested values are text; anything else could only make Adyen reject the request.
        $nested = is_array($stateData[$rootKey]) ?
            array_filter(
                DataArrayValidator::getArrayOnlyWithApprovedKeys($stateData[$rootKey], $approvedKeys),
                'is_string'
            ) :
            [];

        if (empty($nested)) {
            unset($stateData[$rootKey]);
        } else {
            $stateData[$rootKey] = $nested;
        }

        return $stateData;
    }
}
