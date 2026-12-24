/**
 * UQPAY Admin Settings JS
 *
 * Toggles visibility of test vs. live credential fields based on test mode checkbox.
 * Merchant only sees the relevant fields for their current mode.
 */
(function ($) {
    'use strict';

    $(function () {
        var $testmodeCheckbox = $('#woocommerce_uqpay_card_testmode');

        // Field rows to toggle.
        var testFields = [
            '#woocommerce_uqpay_card_test_client_id',
            '#woocommerce_uqpay_card_test_client_secret',
            '#woocommerce_uqpay_card_test_account_id',
            '#woocommerce_uqpay_card_test_webhook_secret',
        ];

        var liveFields = [
            '#woocommerce_uqpay_card_live_client_id',
            '#woocommerce_uqpay_card_live_client_secret',
            '#woocommerce_uqpay_card_live_account_id',
            '#woocommerce_uqpay_card_live_webhook_secret',
        ];

        function toggleFields() {
            var isTestMode = $testmodeCheckbox.is(':checked');

            testFields.forEach(function (selector) {
                $(selector).closest('tr').toggle(isTestMode);
            });

            liveFields.forEach(function (selector) {
                $(selector).closest('tr').toggle(!isTestMode);
            });
        }

        // Only run on the card settings page.
        if ($testmodeCheckbox.length) {
            toggleFields();
            $testmodeCheckbox.on('change', toggleFields);
        }
    });
})(jQuery);
