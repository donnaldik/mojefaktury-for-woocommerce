/**
 * MojeFaktury.sk WooCommerce Checkout JS
 * Shows IČO / DIČ / IČ DPH fields only when "Chcem faktúru na firmu" is checked.
 */
(function($) {
    'use strict';

    $(function() {
        var $companyCheckbox = $('#mojefowo_billing_wants_company_invoice');
        if (!$companyCheckbox.length) {
            return;
        }

        var toggleCompanyFields = function() {
            $('.mojefowo-company-field').toggle($companyCheckbox.is(':checked'));
        };
        toggleCompanyFields();
        $companyCheckbox.on('change', toggleCompanyFields);
    });

})(jQuery);
