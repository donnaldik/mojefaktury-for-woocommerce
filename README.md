# MojeFaktury.sk for WooCommerce

[![CI](https://github.com/donnaldik/mojefaktury-for-woocommerce/actions/workflows/ci.yml/badge.svg)](https://github.com/donnaldik/mojefaktury-for-woocommerce/actions/workflows/ci.yml)
![PHP 7.4+](https://img.shields.io/badge/PHP-7.4%2B-777bb4)
![WooCommerce 7.0+](https://img.shields.io/badge/WooCommerce-7.0%2B-96588a)
![License GPL-2.0-or-later](https://img.shields.io/badge/license-GPL--2.0--or--later-blue)

A WooCommerce plugin that turns orders into Slovak invoices. When an order reaches a status you choose, the plugin creates an invoice or proforma invoice in [MojeFaktury.sk](https://mojefaktury.sk), marks it paid when the order is paid, and attaches the PDF to the WooCommerce customer email.

The code went through the WordPress.org plugin review (see the 0.7.0 changelog).

## What it does

- **Status rules** - create an invoice or a proforma invoice automatically when an order moves to a given status (for example proforma on "On hold", invoice on "Completed").
- **Paid orders** - if the order is already paid, the invoice is marked paid with the payment date and method.
- **PDF in emails** - the invoice PDF is downloaded and attached to WooCommerce customer emails. Temporary files live in an unguessable folder and are cleaned up after about an hour.
- **Company fields at checkout** - IČO, DIČ and IČ DPH (Slovak company ID, tax ID and VAT ID) on the classic checkout.
- **VAT mapping** - WooCommerce tax rates are matched to the VAT rates of the MojeFaktury.sk organization; a notice warns when the two configurations do not match.
- **Number sequences and billing profiles** - pick the invoice number sequence, or let a billing profile decide sequence and template.
- **Variable symbol** - invoice number or WooCommerce order number, useful for matching Stripe or bank payouts.
- **Order screen** - invoice meta box, manual "create invoice" button and an invoice column in the orders list.
- **HPOS** - works with High-Performance Order Storage and with classic post-based orders.

## How it is built

```
mojefaktury-sk-for-woocommerce.php     bootstrap, HPOS compatibility declaration, WooCommerce check
includes/
  class-mojefowo-api-client.php        REST client (wp_remote_request), cached connection settings
  class-mojefowo-invoice-handler.php   status hooks, invoice payload, VAT matching, PDF attachments
  class-mojefowo-checkout-fields.php   IČO / DIČ / IČ DPH checkout fields
  class-mojefowo-order-meta.php        meta box and orders list column (HPOS and legacy screens)
  class-mojefowo-settings.php          settings page, AJAX endpoints with nonces and capability checks
uninstall.php                          removes options, transients, cron event and temp files
```

Design choices worth noting:

- Every function, class, option, order meta key, hook and script uses the unique `mojefowo` prefix, as the WordPress.org guidelines require.
- All admin AJAX endpoints verify a nonce and the `manage_woocommerce` capability.
- Nothing is sent to the external service until an API key is entered. The readme documents exactly what data is sent and when (WordPress.org "External services" rule).
- Connection settings are cached for 5 minutes, so order screens do not call the API on every page load.
- Plain functions and singletons, no build step, PHP 7.4 compatible.

## Requirements

- WordPress 5.8+ (tested up to 7.1)
- WooCommerce 7.0+ (tested up to 11.2)
- PHP 7.4+
- A MojeFaktury.sk account with an e-shop connection (Tools > E-shop connections gives you the API key)

## Installation

1. Download this repository as a ZIP, or clone it into `wp-content/plugins/mojefaktury-sk-for-woocommerce`.
2. Activate the plugin (WooCommerce must be active).
3. Go to **WooCommerce > MojeFaktury.sk**, paste the API key and click **Test connection**.
4. Set the invoicing rules for order statuses.

The plugin admin UI is in Slovak, because the service is built for Slovak businesses.

## Development

```bash
composer install
composer lint        # PHPCS: WordPress security, DB, i18n and PHP 7.4+ compatibility sniffs
```

CI runs `php -l` on PHP 7.4 to 8.4 and the PHPCS ruleset in `phpcs.xml.dist` on every push and pull request.

## Related

- [mojefaktury-for-prestashop](https://github.com/donnaldik/mojefaktury-for-prestashop) - the same integration for PrestaShop
- [readme.txt](readme.txt) - WordPress.org readme with the full changelog

## Author

Lukáš Davidovič ([@donnaldik](https://github.com/donnaldik)) - PHP developer with 20+ years of experience, 15 of them in WordPress, Košice, Slovakia.

## License

GPL-2.0-or-later, see [LICENSE](LICENSE).
