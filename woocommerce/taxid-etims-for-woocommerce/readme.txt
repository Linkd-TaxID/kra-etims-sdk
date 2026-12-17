=== TaxID eTIMS for WooCommerce ===
Contributors: linkdtaxid
Tags: kra, etims, kenya, tax invoice, woocommerce
Requires at least: 6.4
Tested up to: 6.7
Requires PHP: 8.1
WC requires at least: 8.6
WC tested up to: 9.6
Stable tag: 0.1.0
License: Proprietary

Send paid WooCommerce orders to KRA eTIMS through TaxID and keep the signed tax receipt on every order.

== Description ==

Kenyan businesses must issue an eTIMS tax invoice for every sale. This plugin does it for your online store:

* Each paid order is sent to KRA eTIMS through your TaxID workspace in the background, so checkout never waits.
* The signed receipt (CU invoice number, control unit, signature and verification data) is saved on the order and shown to the customer on the order page and in emails.
* Refunds become KRA credit notes: full refunds reverse the receipt, item refunds return the matching receipt lines.
* Business buyers can enter their KRA PIN at checkout (classic and block checkout) to get a receipt in their name.
* Every amount is exact to the cent. The receipt total equals what the customer paid, and VAT is split with KRA's rules.

= Safe by design =

The exact request and its idempotency key are saved on the order before the first send. Every retry repeats those bytes with that key, so a network failure can never create two KRA receipts for one order. When the outcome of a send is unknown, the plugin asks TaxID what happened before doing anything else.

= What you need =

* A TaxID workspace and a branch API key (https://taxid.co.ke).
* Your business KRA PIN, and KRA item classification codes for your products.

== Installation ==

1. Upload the plugin zip under Plugins > Add New > Upload, then activate it. WooCommerce must be active.
2. Go to WooCommerce > Settings > TaxID eTIMS. Enter your API key, API address and business KRA PIN, and turn on "Fiscalise orders". You can put the key in wp-config.php instead: `define( 'TAXID_ETIMS_API_KEY', '...' );`
3. Set the default tax band and item classification code, and the shipping band and code.
4. On each product's General tab, set its KRA tax band and classification code where they differ from the defaults.
5. Click "Check connection to TaxID".
6. Optional but recommended: register the webhook URL shown on the settings page in your TaxID workspace and paste the signing secret, so delayed receipts update orders straight away.

== Frequently Asked Questions ==

= When is an order sent? =

When it becomes Processing (paid), or Completed if you choose that. Each order is sent once; later status changes do not resend it.

= What happens if TaxID or KRA is down? =

The order waits and is retried with the same request. A receipt that KRA has not signed yet is checked on a schedule, or updated as soon as the webhook arrives.

= An order shows "Needs attention". What do I do? =

Open the order and read its KRA eTIMS box: it says what went wrong. Fix the cause (for example a missing classification code), then choose "Start a new KRA eTIMS attempt" from the order actions. That option only appears when KRA definitely did not sign the sale.

= Can I refund part of an order? =

Yes, by item quantity, and the credit note returns those lines. A refund of an amount without items cannot be matched to receipt lines; the plugin flags it so you can issue that credit note from your TaxID workspace.

= Does it work with High-Performance Order Storage and the block checkout? =

Yes, both.

== Changelog ==

= 0.1.0 =
* First release: order fiscalisation, receipt display, refunds as credit notes, buyer KRA PIN at checkout, webhooks.
