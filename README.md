# Iyzico Payment Module v1.0

**Developer:** 7byte.dev  
**Release:** 1.0.0  
**WHMCS module IDs:** `sevenbyteiyzico` (gateway), `sevenbyteiyzico_admin` (admin addon)
**Supported invoice currencies:** TRY, USD, EUR, GBP (no conversion — the merchant's iyzico account must be enabled for the currency; installments are TRY-only, all others charge single-pay)

### Build notes
- HTTPS System-URL check hardened (regex delimiter fix; the earlier build threw `WHMCS System URL must be configured with HTTPS` even on a valid HTTPS URL).
- Redesigned admin UI (7byte.dev branding, environment badge, colour-coded status pills, active-tab state, installment chips, currency-split dashboard).
- GBP added to the supported-currency allow-list.

> Release status: implementation candidate. Do not enable production charging until the staging checklist is complete. This workspace has no WHMCS license/runtime, merchant credentials, public callback host, or PHP executable; no sandbox transaction or WHMCS compatibility test was run here.

## Screenshots

Admin addon (WHMCS → Addons → Iyzico Payment Module). Sample data; sandbox environment.

| Dashboard | Gateway Settings | Transaction detail |
|---|---|---|
| ![Dashboard](docs/screenshots/01-dashboard.png) | ![Gateway Settings](docs/screenshots/02-gateway-settings.png) | ![Transaction detail](docs/screenshots/03-transaction-detail.png) |

## Integration flow and verified capabilities

The gateway uses iyzico Checkout Form (hosted checkout): it creates the checkout session on the server, redirects the customer to iyzico, then queries the Checkout Form Retrieve API using the returned token. The browser callback is only a signal to retrieve the result; it does not itself settle the invoice. Checkout Form is the chosen flow because card details remain on iyzico’s hosted page. The current initialize API does not document an explicit `force3DS` request parameter. The merchant must enforce 3DS and disable non-card payment methods in the iyzico merchant panel, then verify the resulting customer flow with the merchant account before production. The addon displays this dependency.

Checkout Form accepts allowed installment counts and lets iyzico determine the final eligible choice inside hosted checkout. This module sends only one installment for USD, EUR and GBP invoices. TRY offers are limited to counts selected by the admin and the provider’s checkout page. Commission settings are estimates for reporting; they are never added to the WHMCS invoice. Provider `paidPrice` and the invoice settlement amount are stored separately.

Checkout Form’s short-lived token is used only to retrieve that checkout result. It is not a reusable card reference. iyzico documents Card Storage separately and says merchants who need stored cards through Checkout Form must request the capability from iyzico. Saved cards, WHMCS Pay Methods, unattended renewals, and saved-card removal are **not implemented or verified** in this release candidate. Do not treat these as available.

The merchant’s identity custom field is configurable. iyzico Checkout Form documents `identityNumber` as a required buyer field, so checkout is blocked until the admin maps an appropriate WHMCS client custom field and the client has supplied a value. No sample or fabricated identity number is inserted.

## Compatibility and test matrix

| Target | WHMCS versions | PHP target | Result |
|---|---|---|---|
| WHMCS 8 | 8.13 | 8.2 or 8.3 | Intended; not run |
| WHMCS 9 | 9.0 and 9.1 | 8.2, 8.3, or 8.4 as supported by that minor | Intended; not run |
| Earlier WHMCS 8.x | 8.0–8.12 | Version-specific PHP matrix | Not claimed; not run |

The current WHMCS supported releases are 8.13, 9.0, and 9.1. WHMCS 8.13 supports PHP versions including 7.2–7.4 and 8.1–8.3, while WHMCS 9.1 supports PHP 8.2–8.4. This candidate targets their common current PHP range (8.2–8.3) and WHMCS 9.1’s PHP 8.4. It has not been run against any WHMCS release. The iyzico PHP SDK is not bundled: the gateway uses a small cURL client implementing iyzico’s documented IYZWSv2 request authentication and response signatures. No Composer install is needed.

Required PHP extensions for this module: cURL, JSON, OpenSSL, and PDO/MySQL as required by WHMCS. Set WHMCS `System URL` to the public HTTPS base URL. The module refuses checkout if it is not HTTPS. WHMCS `configuration.php` must provide the normal `$cc_encryption_hash`; the addon encrypts API keys and secrets with AES-256-GCM using a key derived from it. Back up WHMCS configuration and the database together. Rotating `$cc_encryption_hash` makes saved module credentials undecryptable; re-enter credentials after such a rotation.

## Install

1. Back up the WHMCS database and files.
2. Extract the release ZIP into the WHMCS root, preserving its `modules/` directories.
3. In **Configuration > System Settings > Payment Gateways**, activate **Pay with iyzico / iyzico ile Öde**.
4. In **Configuration > System Settings > Addon Modules**, activate **Iyzico Payment Module v1.0**. Restrict addon access to trusted administrator roles.
5. In the addon’s configuration page, enter sandbox API key and secret, choose sandbox, set the custom field ID for required customer identity, configure allowed installment counts and commission estimates, and save.
6. Run the addon’s non-charging connection test. It queries iyzico’s installment service; it does not prove that payment, 3DS, currency, or refund permissions work.
7. Configure the iyzico merchant panel to require 3DS for card payments and disable other methods unless separately verified. Confirm the callback URL shown by the addon is reachable via public HTTPS.
8. Use a dedicated WHMCS staging instance and sandbox invoices for the acceptance runbook below.

The first activation creates versioned `mod_sevenbyteiyzico_*` tables. Deactivation and upgrade do not delete payment, attempt, or reversal records. The initial migration marker is `1.0.0` in `mod_sevenbyteiyzico_migrations`.

## Environments and live activation

The addon starts in sandbox mode and live charging is off. Store sandbox and production credentials separately by selecting the credential environment in settings. Production is enabled only when an authorized credential manager explicitly checks **I explicitly enable LIVE charging** and saves. Enabling live disables sandbox for new attempts; attempts already stored remain bound to their original environment. Verify the account’s 3DS, currencies, card eligibility, and support permissions before enabling this switch. This module does not enable live mode automatically.

## URLs and callback behavior

The addon shows both URLs, derived from WHMCS `System URL` (including a subdirectory):

- iyzico Checkout Form callback: `/modules/gateways/sevenbyteiyzico/callback.php`
- WHMCS gateway callback route: `/modules/gateways/callback/sevenbyteiyzico.php`

Checkout attempts persist invoice/client IDs, environment, currency, expected outstanding amount, conversation reference, and provider token. Outstanding amount is obtained server side from the invoice, including a partial balance. Open or uncertain attempts block another charge. On callback, the module retrieves the result from iyzico, verifies the documented signature, conversation/token, currency, expected price, final payment state, and fraud status. It records a single provider transaction and applies the invoice payment through WHMCS `addInvoicePayment`. Fraud review stays pending. If the invoice balance changes after initialization, the provider payment is retained for reconciliation and is not credited.

Timeouts, unresolved checkout, balance mismatch, or failed local accounting are marked for reconciliation and block another attempt. No automated reconciliation worker or iyzico webhook receiver is included yet. Resolve such a case against the iyzico merchant panel and WHMCS transaction ledger before taking another payment.

## Refunds and cancellations

The gateway defines WHMCS’s native gateway refund callback and uses iyzico’s documented amount-based refund endpoint. It verifies the response signature and maps provider refund amounts proportionally to the WHMCS invoice amount, so a provider installment price difference does not become invoice credit. Repeated or concurrent requests reserve their amounts in the module’s reversal table; uncertain outcomes remain reserved for reconciliation. Use WHMCS’s normal invoice transaction refund action.

Addon-initiated cancel/refund controls are intentionally disabled. WHMCS documents the gateway refund callback but this build did not verify a supported addon API for applying a refund to the WHMCS ledger. Cancellation from the addon and reconciliation of a provider-success/local-ledger-failure need WHMCS staging verification and a supported accounting path before they can be exposed safely.

## Tests and sandbox runbook

Run independent checks with `php tests/run.php`. They cover money normalization, encrypted credential integrity, and iyzico Checkout Form signature validation. This workspace has no PHP executable, so these checks have **not been run** here. They are unit checks, not real sandbox payments.

Sandbox acceptance must use official iyzico sandbox credentials/cards supplied privately and a dedicated licensed WHMCS staging system:

1. Record exact WHMCS patch version, PHP version, extensions, and module build.
2. Verify activation, addon access roles, invoice pay button, subdirectory callback URL, and HTTPS.
3. Test TRY success with required 3DS; failed/abandoned 3DS; customer return delay; and the merchant-panel enforcement setting.
4. Replay callbacks and deliver concurrent callbacks. Confirm one WHMCS invoice payment and one transaction row.
5. Alter callback token, signature, amount, currency, and conversation in fixtures; verify no invoice credit.
6. Test partial invoices and change the balance while checkout is open; verify reconciliation-required and no duplicate charge.
7. Test TRY, USD, EUR, GBP with merchant-enabled credentials; note unsupported currency/account combinations. Verify only single-pay appears for USD/EUR/GBP.
8. Verify the installment page for each allowed TRY count and a card/currency where a count is ineligible.
9. Test native full and partial refund, repeated request, amount over the remaining provider balance, and a timeout after provider acceptance. Reconcile the WHMCS and provider ledgers.
10. Saved-card consent/reuse/removal and unattended renewal are not supported by this release candidate and must be recorded as **Not run**.
11. Repeat the supported subset on WHMCS 8.13/PHP 8.2 and WHMCS 9.1/PHP 8.2 before claiming compatibility.

Never use production credentials or live invoices for acceptance. Do not report mocked/unit fixtures as sandbox transactions.

## Troubleshooting

- **Identity field required:** set its WHMCS custom field ID and ensure the client has supplied a real required value.
- **Unsupported currency:** verify the merchant account and enablement with iyzico. The module does not convert currencies.
- **Connection test fails:** confirm environment selection, credentials, outbound HTTPS/cURL, and that the account has API access. The connection test is only an installment inquiry.
- **Payment pending or reconciliation required:** do not start another attempt. Compare the attempt reference and provider payment in iyzico, then confirm WHMCS transaction and invoice records.
- **Cannot decrypt credentials:** re-enter credentials if the WHMCS encryption hash changed; do not copy ciphertext between installations.
- **No gateway display:** check module file placement, gateway activation, WHMCS PHP error logs, and that the invoice has an outstanding balance.

## Official references consulted

- [WHMCS gateway callback files](https://developers.whmcs.com/payment-gateways/callbacks)
- [WHMCS gateway refunds](https://developers.whmcs.com/payment-gateways/refunds)
- [WHMCS addon modules](https://developers.whmcs.com/addon-modules)
- [WHMCS 8.13 system requirements](https://docs.whmcs.com/8-13/installation-guide/system-requirements/)
- [WHMCS 9.1 system requirements](https://docs.whmcs.com/9-1/installation-guide/system-requirements/)
- [iyzico Checkout Form implementation](https://docs.iyzico.com/en/payment-methods/checkoutform/cf-implementation)
- [iyzico Checkout Form initialize](https://docs.iyzico.com/en/payment-methods/checkoutform/cf-implementation/cf-initialize)
- [iyzico Checkout Form retrieve](https://docs.iyzico.com/en/payment-methods/checkoutform/cf-implementation/cf-retrieve)
- [iyzico HMACSHA256 authentication](https://docs.iyzico.com/en/getting-started/preliminaries/authentication/hmacsha256-auth)
- [iyzico response signature validation](https://docs.iyzico.com/en/advanced/response-signature-validation)
- [iyzico card storage](https://docs.iyzico.com/en/advanced/card-storage)
- [iyzico refunds and cancellation](https://docs.iyzico.com/en/advanced/refund-and-cancel)
- [Official iyzico PHP SDK](https://github.com/iyzico/iyzipay-php)
