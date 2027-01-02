=== PAYGENT for WooCommerce ===
Contributors: artisan-workshop-1, shohei.tanaka
Donate link: https://www.paypal.com/cgi-bin/webscr?cmd=_xclick&business=info@artws.info&item_name=Donation+for+Artisan&currency_code=JPY
Tags: woocommerce, payment Gateway, japan
Requires at least: 5.0
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 3.0.3
License: GPLv3
License URI: http://www.gnu.org/licenses/gpl-3.0.html

PAYGENT Payment Gateway plugin provides all popular online payment methods for your Woocommerce webshop in Japan.

== Description ==

By contracting with PAYGENT, this plugin can introduce major payment methods in Japan to WooCommerce.

Note! : When performing a major or other update such as from version 1.2 to 2.0, version 2.1 to 2.2, or version 2.4 to 3.0, be sure to check the operation on the staging site before using it in the production environment. We cannot guarantee anything if something goes wrong.

1. Credit Payment (include Subscriptions)
2. Convenience Store Payment
3. Multi Currency Credit Card Payment
4. Bank Net Payment
5. ATM Payment
6. Carrier Payment
7. Paidy Payment
8. PayPay Payment
9. Rakuten Payment

== Frequently Asked Questions ==

Q: Do I need anything to use this plugin?<br />
A: Just testing in a test environment requires a contract with Paygent. If you want to check the display, we provide a demo environment. <a herf="https://wc.artws.info/payment-demo-apply/" target="_blank">Please apply from here.</a><br />
<br />
Q: I don't know how to set up. Can you support me?<br />
A: We support with paid support. <a herf="https://wc.artws.info/product/payment-support/" target="_blank">Please use from here if necessary.</a><br />
<br />
Q: Is the uploaded client certificate protected from direct web access?<br />
A: On Apache, the plugin writes an .htaccess file into wp-content/uploads/wc-paygent/ that denies all web access (created or refreshed when you save the Paygent settings). On nginx, .htaccess has no effect, so add a rule such as <code>location ^~ /wp-content/uploads/wc-paygent/ { deny all; }</code> to your server configuration.<br />


== Screenshots ==

1. General setting
2. Environmental setting
3. Paygent Payment setting
4. Credit Card setting
5. Convenience Store Payment setting

== Changelog ==

= 3.0.3 - 2027-01-04 =
* Fixed - Stores behind a CDN, a firewall or a load balancer receive payment notices again. Since 3.0.0 such notices were refused, so orders could stay on hold after the customer had paid. Please check the orders placed since the update to 3.0.0 in Paygent Online.
* Fixed - A partial refund of a carrier payment could return the wrong amount, because the amount to refund was sent as the amount that stays charged. Such refunds are now stopped before anything is sent to Paygent. Please make them in Paygent Online, and check there the carrier payments that you partially refunded since the update to 3.0.0. (#71)
* Security - A payment notice that does not come directly from Paygent changes an order only after Paygent has confirmed the payment. We recommend that all stores update.
* Removed - The filter paygent_allow_x_forwarded_for_ip_check, which is no longer needed.
* Removed - Details of refused notices are no longer mailed to the developer. They are only written to the WooCommerce log of the store. (#68)
* Changed - PHP 7.4 or later is now listed as a requirement. The plugin has needed it since 3.0.0.
* Note - Updating from 2.4.8 or earlier changes the following. Completing an order captures the payment of d-Payment, SoftBank and Rakuten Pay orders. A full refund of a Carrier Payment or Rakuten Pay order cancels the payment at Paygent. A new card of a customer is saved only when the customer ticks the box.
* Note - When you update from 2.4.8 or earlier, please check the setting "Accept No 3D Secure Card". Before 3.0.0 it worked the opposite way. (#54)

= 3.0.2 - 2026-12-30 =
* Security - Confirm the payment with Paygent before an order moves on when the customer returns to the store (Carrier Payment, PayPay, Rakuten Pay, Paidy and Bank Net), and remove unused 3D Secure code from Credit Card and Multi-Currency Credit Card. We recommend that all stores update.
* Security - Accept a Paidy payment notice only when the payment method and the amount match the order.
* Fixed - Bank Net orders no longer become failed when the customer returns to the store after paying.
* Fixed - Completing a Paidy order now confirms the sale at Paygent. Orders that were completed with 3.0.1 or older are not confirmed afterwards, so please check them in Paygent Online before the authorization expires.
* Fixed - A partial refund of a Paidy order refunds only the requested amount instead of the full amount. (#65)
* Fixed - Completing an automatic renewal order of Carrier Payment no longer sends a sales request to Paygent. (#51)
* Fixed - Carrier Payment refuses to refund a renewal order when it cannot tell which payment belongs to the order, so that another order's payment is not cancelled. Refund renewal orders that customers paid themselves with 3.0.1 or older in Paygent Online. (#55)
* Updated - Tested with WordPress 7.2 and WooCommerce 11.4.1.

= 3.0.1 - 2026-10-23 =
* Added - Show administrators a dialog on admin screens when the site runs a PHP version affected by the critical PHP2Shell vulnerabilities (CVE-2026-109618 / CVE-2026-109619). The fix is in PHP 8.2.35, 8.3.36, 8.4.27 and 8.5.12; PHP 8.1 and older have no fixed release. "Don't show again" hides it for that user until the PHP version changes. (#44)
* Fixed - Exclude development files (Paygent specification PDFs, tests, documentation and CI settings) from the plugin package. Version 3.0.0 included them by mistake. (#42)
* Updated - Tested with WordPress 7.1.3 and WooCommerce 11.2.1.

= 3.0.0 - 2026-09-03 =
* Security - Block direct web access to the client certificate upload directory (wp-content/uploads/wc-paygent/) with an .htaccess and index.html. nginx users should add an equivalent deny rule to the server configuration.
* Added - WooCommerce Block Checkout (Cart and Checkout blocks) support for all payment methods.
* Added - Native saved card (payment token) support on Block Checkout for Credit Card and Multi-Currency Credit Card.
* Added - Japanese user manual with step-by-step setup instructions.
* Fixed - Show 3D Secure 2.0 challenge failure notices on Block Checkout.
* Fixed - Surface Paygent error messages to customers on Block Checkout when a payment fails.
* Fixed - Resolve carrier payment capture and cancellation issues found in sandbox testing.
* Fixed - Send the stored trading ID on PayPay refunds and captures.
* Fixed - Enforce trading ID resolution for subsequent telegrams and restrict the order prefix to alphabetic characters.
* Fixed - Resolve saved card issues for Multi-Currency Credit Card payment.
* Updated - Complete Japanese translations and load block JSON translations.
* Updated - Recommend enabling the telegram hash check in the settings screen to detect tampering of the communication with Paygent.
* Updated - Tested with WordPress 7.1 and WooCommerce 11.0.1.

= 2.4.8 - 2026-02-05 =
* Fixed - Refactor next payment date calculation for subscriptions to use a dedicated method.
* Fixed - Handle expired authorization status in Paygent webhook response.
* Fixed - Add allowed redirect hosts for Paygent payment gateway and improve IP address permission checks.
* Fixed - Enhance error handling by including detailed response information in order notes.

= 2.4.7 - 2026-01-06 =
* Security - Improved IP address acquisition reliability by prioritizing REMOTE_ADDR to prevent IP spoofing. HTTP headers (X-Forwarded-For, X-Real-IP) are now used only as fallback methods.

= 2.4.6 - 2026-01-05 =
* Fixed - Implement countermeasures for double display in 3D Secure redirection.
* Fixed - Fix 3D Secure handling and prevent duplicate actions in Paygent payment gateway.

= 2.4.5 - 2026-01-05 =
* Fixed - Fixed descriptions display.
* Fixed - Mobile Payment Subscriptions HPOS admin screen bugs.
* Fixed - Fixed paygent End Point.

= 2.4.4 - 2025-12-18 =
* Add - Add wordfence-vendor.txt for Security verification.
* Fixed - Convenience Store Payment's Lawson and Ministop text.
* Fixed - Function _load_textdomain_just_in_time bug.
* Fixed - Paidy deprication bug.
* Fixed - Multi Currency Credit Card Payment bugs.

= 2.4.3 - 2025-12-18 =
* Fixed - Minor bug fixes.

= 2.4.2 - 2025-08-06 =
* Fixed - 3DS 2.0 Credit Card bugs.

= 2.4.1 - 2025-07-30 =
* Fixed - Update crt file and pem file bugs.

= 2.4.0 - 2025-07-16 =
* Fixed - Compliant with WordPress PHP coding standards.
* Fixed - Registering a credit card when there is no purchase history.
* Fixed - Endpoint bug fixed.
* Dev - Preparation for checkout & cart block support for the upcoming major version (3.0).

== Upgrade Notice ==

Please do Back Up DB and plugin File, etc.
If you do a major update, be sure to test it on the staging site before applying it to your production environment. Please note that no warranty or support is provided free of charge.

= 3.0.3 =
Restores payment notices behind a CDN, firewall or load balancer, stops partial refunds of carrier payments (the amount could be wrong), and includes a security fix. Please check in Paygent Online: orders still on hold since 3.0.0, and carrier payments you partially refunded.
