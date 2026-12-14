/**
 * MojeFaktury.sk WooCommerce Admin JS
 */
(function($) {
    'use strict';

    // Test connection button
    $('#mojefowo-test-connection').on('click', function() {
        var $btn = $(this);
        var $result = $('#mojefowo-test-result');

        $btn.prop('disabled', true).text('Testujem...');
        $result.html('').removeClass('success error');

        $.post(mojefowoData.ajaxUrl, {
            action: 'mojefowo_test_connection',
            nonce: mojefowoData.nonce
        }, function(response) {
            // .text() - organization name and error messages come from the API, never render them as HTML
            if (response.success) {
                var message = '✓ ' + response.data.message;
                if (response.data.organization) {
                    message += ' - ' + response.data.organization;
                }
                $result.addClass('success').text(message);
            } else {
                $result.addClass('error').text('✗ ' + response.data.message);
            }
        }).fail(function() {
            $result.addClass('error').text('✗ Chyba pripojenia k serveru.');
        }).always(function() {
            $btn.prop('disabled', false).text('Otestovať pripojenie');
        });
    });

    // Intercept form submit - save status rules via AJAX first, then submit form
    $('#mojefowo-settings-form').on('submit', function(e) {
        var $form = $(this);
        var $selects = $('select[data-rule-status]');
        var $submitBtn = $form.find('button[type="submit"]');
        var $notice = $('#mojefowo-rules-notice');

        // If no status rule selects exist, just submit normally
        if (!$selects.length) {
            return true;
        }

        // Prevent double submission
        if ($form.data('rules-saved')) {
            return true;
        }

        e.preventDefault();
        $submitBtn.prop('disabled', true).text('Ukladám...');
        $notice.hide().removeClass('success error');

        var rules = {};
        $selects.each(function() {
            var status = $(this).data('rule-status');
            var value = $(this).val();
            if (value) {
                rules[status] = value;
            }
        });

        // Sent as status_rules[<status>]=<type>; empty rules are simply omitted
        var ajaxData = {
            action: 'mojefowo_save_status_rules',
            nonce: mojefowoData.nonce,
            status_rules: rules
        };

        // Include number sequence if the select exists (hidden when billing profile is set)
        var $seqSelect = $('#mojefowo_number_sequence_id');
        if ($seqSelect.length) {
            ajaxData.number_sequence_id = $seqSelect.val();
        }

        var $vsSelect = $('#mojefowo_variable_symbol_source');
        if ($vsSelect.length) {
            ajaxData.variable_symbol_source = $vsSelect.val();
        }

        $.post(mojefowoData.ajaxUrl, ajaxData, function(response) {
            if (response.success) {
                // Rules synced, now submit the form for WP settings
                $form.data('rules-saved', true);
                $form.submit();
            } else {
                $notice.addClass('error').text(response.data.message).show();
                $submitBtn.prop('disabled', false).text('Uložiť nastavenia');
            }
        }).fail(function() {
            $notice.addClass('error').text('Chyba pripojenia k serveru.').show();
            $submitBtn.prop('disabled', false).text('Uložiť nastavenia');
        });
    });

    // Auto-fade success notice after settings save
    $('.mojefowo-save-notice.success').delay(4000).fadeOut();

})(jQuery);
