# TaxID eTIMS for WooCommerce

WordPress plugin that sends paid WooCommerce orders to KRA eTIMS through TaxID, built on the
PHP SDK in [`../php`](../php). The merchant-facing description is in
[`taxid-etims-for-woocommerce/readme.txt`](taxid-etims-for-woocommerce/readme.txt).

## How an order is fiscalised

1. On Processing (or Completed), the order is queued once and an Action Scheduler job starts.
2. The job maps the order to an invoice (`class-order-mapper.php`): each line is rebuilt from
   its VAT-inclusive totals so the receipt equals what was paid, to the cent.
3. The exact JSON body, reference (`PREFIX-ORDERID`) and idempotency key are stored on the
   order **before** the first send. Retries replay those bytes.
4. The outcome decides what happens next, from the SDK's flags:
   - signed: receipt fields saved, note added;
   - pending: status polled with backoff, or updated by webhook;
   - ambiguous: the original is looked up by reference; it is resent (same bytes, same key)
     only when TaxID says it does not exist;
   - retryable: resent later, same bytes, same key;
   - definitive failure: recorded; an administrator can start a new attempt, which uses a new
     reference (`PREFIX-ORDERID-R2`) and key on purpose.

Refunds become credit notes (`PREFIX-ORDERID-CN<refund id>`): a full refund reverses the
receipt, an item refund returns the matching lines. Webhooks at
`/wp-json/taxid-etims/v1/webhook` are verified with the SDK over the raw body.

## Development

```sh
php woocommerce/tests/run.php   # plugin logic against WordPress stand-ins; SDK and plugin code are real
woocommerce/build.sh            # dist/taxid-etims-for-woocommerce-<version>.zip with the SDK under lib/
```

The tests replace `wp_remote_request` and a few WordPress functions; they do not run
WordPress or WooCommerce. Test in a real store against the TaxID sandbox before release.
