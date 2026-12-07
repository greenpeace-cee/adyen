# Adyen Payment Processor

[![Run unit tests](https://github.com/greenpeace-cee/adyen/actions/workflows/unit-tests.yml/badge.svg)](https://github.com/greenpeace-cee/adyen/actions/workflows/unit-tests.yml)

CiviCRM payment processor for integration with [Adyen](https://www.adyen.com/). It charges recurring contributions
with stored Adyen payment tokens, processes Adyen webhooks and imports settlement reports. It doesn't take payments
through CiviCRM forms.

The extension is licensed under [AGPL-3.0](LICENSE.txt).

## Installation

Requires CiviCRM 6.21+, PHP 8.5+ and [Payment Shared](https://lab.civicrm.org/extensions/mjwshared) 1.8.0+, which
queues the payment webhooks.

Learn more about installing CiviCRM extensions in the [CiviCRM Sysadmin Guide](https://docs.civicrm.org/sysadmin/en/latest/customize/extensions/).

## Setup

In CiviCRM add a new payment processor with type "Adyen".
Configure the Merchant Account, X-API-Key.
Then you need to add a JSON-formatted configuration for the other parameters:
```json
{
  "urlPrefix": "",
  "hmacKeys": {
    "0": "key1",
    "1": "key2"
  },
  "retryPolicy": [ "+1 day", ... ],
  "unmatchedContributionBehaviour": "create",
  "failedContributionStatus": "Failed",
  "invoicePrefix": "CiviCRM"
}
```

- The hmacKeys are used to validate webhooks. Keys that aren't hexadecimal are ignored.
- The URL prefix is only required for the live payment processor.
- The `retryPolicy` is an array of the following strings to determine when and if failed payment attempts should be retried.
   - `+<N> <period>` e.g. `+1 day` or `+2 weeks`: when to retry, relative to the last attempt
   - `"skip"` means do not re-attempt this payment, wait for next cycle.
   - `"fail"` means mark the recurring contribution Failed; no further attempts will be made now or in the future.
- `unmatchedContributionBehaviour` (optional) is used to change the behaviour when receiving webhooks for contributions that do not exist:
   - `create` (default) will create a new contribution (and find or create the corresponding contact)
   - `retry` will add the webhook back to the queue and retry processing at a later point; this is useful if payments are
     primarily collected outside of CiviCRM and sent to CiviCRM later on.
- `failedContributionStatus` (optional, defaults to "Failed") is the contribution status that is used when a payment failed.
  Don't use "Pending": the next run would retry the same contribution, and Adyen would return the cached refusal.
- `invoicePrefix` (optional, defaults to "CiviCRM") is the prefix used when generating invoice IDs

## Recurring payments

`ContributionRecur.processAdyen` (API4) creates a pending contribution for each due recurring contribution of an
active Adyen processor and charges it with the recurring contribution's payment token. Run it once a day, e.g. as a
scheduled job with API entity `ContributionRecur`, action `processAdyen` and parameters `version=4` and
`checkPermissions=0`.

## Settlement reports

Settlement detail reports (`settlement_detail_report_batch_<N>.csv`) update the matching contributions (by invoice ID or
transaction ID): status, total and fee amounts. Other reports are ignored. The custom fields
`contribution_information.refund_amount` and `contribution_information.cancellation_costs` must exist; refunds and
chargebacks fill them. Lines without a matching contribution, or with a status change CiviCRM doesn't allow, stay
pending and are processed again on the next run.

1. Add a webhook for the `REPORT_AVAILABLE` event with the URL `https://example.org/civicrm/adyen/notification`.
2. Configure the report user and the webhook's HMAC keys per merchant account in the setting `adyen_merchant_config`:
   ```json
   {
     "MerchantAccount": {
       "reportUserName": "report@Company.MerchantAccount",
       "reportUserPassword": "secret",
       "hmacKeys": ["key1"]
     }
   }
   ```
3. Enable the scheduled job "Adyen: Process Settlement Detail Reports", which the extension adds.

## Entities

- `AdyenNotification`: report notifications received from Adyen.
- `AdyenReportLine`: lines of settlement detail reports.
- Option groups `adyen_notification_event_code`, `adyen_notification_status`, `adyen_report_line_status`.

Both entities can be managed through API4.

## Reference

See https://docs.adyen.com/account/manage-payments

## Setup Adyen Webhook notifications

You have to setup the webhook manually.

1. Add a "standard notification" with a CiviCRM webhook URL (eg. https://example.org/civicrm/payment/ipn/26) where 26 is your payment processor ID in CiviCRM.
2. Set "Merchant Accounts" to include only the merchant account you are interested in processing (setup a separate payment processor in CiviCRM for each merchant account).
3. Set "default events enabled".
4. Setup HMAC key and put in the JSON config per "Setup" above.
5. In additional settings->Card enable "Include Shopper Details" otherwise we will not be able to identify the contact when receiving an AUTHORISATION webhook.

Payment Shared's scheduled job "Process PaymentProcessor Webhooks" processes the queued webhooks. Only
`AUTHORISATION` webhooks are processed, others are ignored.

## Development

Run the tests with `CIVICRM_UF=UnitTests phpunit9`.
