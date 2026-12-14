/**
 * MojeFaktury.sk WooCommerce Order Page JS
 */
(function($) {
    'use strict';

    $(document).on('click', '.mojefowo-create-invoice', function(e) {
        e.preventDefault();

        var $btn = $(this);
        var orderId = $btn.data('order');
        var type = $btn.data('type');
        var originalText = $btn.text();

        $btn.prop('disabled', true).text('Vystavujem...');

        $.post(mojefowoData.ajaxUrl, {
            action: 'mojefowo_create_invoice',
            nonce: mojefowoData.nonce,
            order_id: orderId,
            invoice_type: type
        }, function(response) {
            if (response.success) {
                $btn.text(response.data.message).css('color', 'green');
                // Reload after 1.5s to show updated meta box
                setTimeout(function() {
                    location.reload();
                }, 1500);
            } else {
                $btn.text(response.data.message).css('color', 'red');
                setTimeout(function() {
                    $btn.prop('disabled', false).text(originalText).css('color', '');
                }, 3000);
            }
        }).fail(function() {
            $btn.text('Chyba pripojenia').css('color', 'red');
            setTimeout(function() {
                $btn.prop('disabled', false).text(originalText).css('color', '');
            }, 3000);
        });
    });

})(jQuery);
