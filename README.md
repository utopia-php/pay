# Utopia Pay

> [!IMPORTANT]
> This repository is a read-only mirror of `packages/pay` in Appwrite's private Cloud repository (appwrite-labs/cloud). Development happens there, so pull requests and issues opened here are closed automatically.

Payment processor adapters (Stripe) and typed payment objects for PHP, maintained by the [Appwrite team](https://appwrite.io).

## Getting started

```bash
composer require utopia-php/pay
```

```php
use Utopia\Pay\Adapter\Stripe;
use Utopia\Pay\Adapter\Stripe\Currency;

$pay = new Stripe('SECRET_KEY', currency: Currency::USD);

$customer = $pay->createCustomer('Customer One', 'customer@example.com');
$purchase = $pay->purchase(5000, $customer->id, $paymentMethodId);
```

`authorize()` holds funds that `capture()` charges or `cancelAuthorization()` releases; customers, payment methods, refunds, future payments (setup intents) and disputes have their own methods on `Pay`.

`Pay` is the abstract processor contract; `Adapter\Stripe` implements it directly. Initialize Stripe at the application boundary and type consumers against `Pay`. The forwarding wrapper and the separate `Adapter` base class have been removed. Custom processors now extend `Pay`; direct Stripe callers use `listFuturePayment()` to match the existing Pay contract.

Configuration is supplied in constructors. Request and result objects are readonly. Catch `Utopia\Pay\Exception` for any Pay failure, or its specific subtypes for handling decisions. The legacy `$exception->type` processor code and `$exception->error` diagnostics remain readonly; `$exception->requestId` identifies an HTTP failure at the processor.

Payment methods use `CardDetails`, addresses use `Address`, and card setup mandates use `CardMandate`. Charge and retry options use `Payment\Options`:

```php
use Utopia\Pay\Payment\Options;
use Utopia\Pay\Payment\Status;

$payment = $pay->purchase(5000, $customer->id, $paymentMethodId,
    new Options(offSession: false, confirm: false, metadata: ['invoiceId' => 'invoice_1']));

if ($payment->status === Status::RequiresConfirmation) {
    $clientSecret = $payment->clientSecret;
}
```

`Options(idempotencyKey: ...)` sets the request's idempotency key. Without one, each Stripe request gets a random key, which only makes the adapter's own resend after a timeout safe. Derive the key from state saved before the call, so repeating the same charge sends the same key and the processor returns the first result instead of charging again. Stripe keeps a key for 24 hours and rejects one reused with different parameters, which Pay raises as `Conflict`.

Processor methods expose the fields Pay uses through readonly payment, customer, payment-method, setup-intent, mandate or refund objects. List methods return lists of objects. Processor statuses are backed enums. Processor JSON is validated on entry. Stripe constructor configuration uses `Adapter\Stripe\Currency`, backed by Stripe’s lowercase presentment currency codes. Currency availability still depends on the Stripe account and payment method. Shared Pay contracts and result objects keep currency codes as strings; decline codes, IDs and metadata keys also remain strings.

This replaces the raw array API: use object properties instead of array offsets, typed request objects instead of arbitrary processor parameter bags, and `$exception->error?->payment` or `paymentId` instead of error metadata arrays. The supported card request fields are explicit in `CardDetails`. Shared `CardMandate` holds readonly reference, amount, currency, start date and description fields; it no longer has `toArray()`. `Adapter\Stripe\CardMandate` translates that data into Stripe’s maximum-amount, sporadic India mandate policy and lowercase currency. Cloud continues to construct the shared mandate.

The unused `Credit` and `Discount` models and their enums have been removed. Invoice calculation stays in the consuming application; Pay owns the invoice's lifecycle (below).

Stripe request vocabularies live under `Adapter\Stripe`: `PaymentMethodType`, `CaptureMethod`, `ErrorType` and `CardMandate\{AmountType, Interval, SupportedType}`. Direct Stripe setup callers can pass `PaymentMethodType` cases; the abstract Pay contract retains string payment-method names, which Stripe validates and translates at its boundary.

## Invoice lifecycle

An `Invoice` holds its `Invoice\State`, and its state changes only through `apply()`. The caller says what happened as an `Invoice\Cause`; `apply()` checks it against the transition table, moves the invoice and returns an `Invoice\Transition` (from, to, cause). It's a fact for the caller to save and react to, not an event: Pay stores nothing and notifies no one. A cause the table doesn't allow from the current state raises `Exception\IllegalTransition` (409) and leaves the state unchanged.

```php
use Utopia\Pay\Invoice;
use Utopia\Pay\Invoice\Cause;
use Utopia\Pay\Invoice\State;

$invoice = new Invoice($id, State::from($stored['status']));
$transition = $invoice->apply(Cause::Fail);    // due → failed
// save $invoice->state, then act on $transition->to
```

| Cause | To | From |
|---|---|---|
| `Finalize` | `due` | `pending`, `trial` |
| `Charge` (outcome pending at the processor) | `processing` | `pending`, `trial`, `due`, `requires_authentication`, `failed` |
| `Succeed` | `succeeded` | `pending`, `trial`, `due`, `processing`, `requires_authentication`, `failed` |
| `Fail` (declined or not chargeable; `failed` again records another failed attempt) | `failed` | `pending`, `trial`, `due`, `processing`, `requires_authentication`, `failed` |
| `RequireAuthentication` (the customer must confirm the payment) | `requires_authentication` | `pending`, `trial`, `due`, `processing`, `requires_authentication`, `failed` |
| `Waive` (nothing to charge) | `succeeded` | `pending`, `trial`, `due`, `requires_authentication`, `failed` |
| `Cancel` (nothing is owed) | `cancelled` | `pending`, `trial`, `due`, `requires_authentication`, `failed` |
| `Abandon` (written off) | `abandoned` | `pending`, `due`, `failed` |
| `Dispute` | `disputed` | `succeeded` |
| `Refund` (in full) | `refunded` | `succeeded` |
| `Reopen` (a draft again, to be repriced and charged anew) | `pending` | `pending`, `requires_authentication`, `failed` |

`succeeded`, `cancelled`, `abandoned` and `refunded` are final: nothing leaves them except a chargeback or full refund of a paid invoice. A charge in flight (`processing`) is never cancelled or written off directly; it fails first. `authorized` and `disputed` have no exits yet.

The states keep the values already persisted. Renaming them (`draft`, `open`, `paid`, …), a next action with its time, attempts and charges are later additions.

## Failures

The exception hierarchy lives entirely in Pay:

```text
Utopia\Pay\Exception
├── AuthenticationRequired
├── Declined
├── IllegalTransition
├── InvalidRequest
│   ├── PermissionDenied
│   ├── NotFound
│   └── Conflict
└── ProcessorFailure
    ├── RateLimited
    ├── TransportFailure
    └── InvalidResponse
```

Catch a leaf for a specific action or a parent for a group of failures. Authentication challenges are separate from declines. HTTP status takes precedence over Stripe error type for permission, resource, conflict, rate-limit and server failures. Unknown Stripe error types fall back to the root exception, preserving their raw type and codes in `error`; future decline codes still produce `Declined`. Malformed processor data raises `InvalidResponse`. `IllegalTransition` is the one failure that never involves the processor: it carries the invoice id, its state and the refused cause.

`getCode()` retains the processor HTTP status for HTTP error responses, uses 502 for invalid successful responses, and 0 when transport fails before a response. Locally rejected Stripe request values use 400. `getPrevious()` retains transport and parsing causes. Existing broad catches and processor-code comparisons keep working.

These classes describe failures, not retry policy. A transport failure, malformed response or server error can leave a charge’s outcome unknown. The adapter does not retry automatically; reconcile the payment or use a stable idempotency key before repeating a charge. The HTTP error envelope retains `requestId`; validation failures while hydrating successful result objects currently have no request ID.

`listCharges()` and `listPayments()` read one page of charges or payments created in a window, newest first, and are the one exception: they only ever send a `GET`, so a `RateLimited` answer is sent again after waits of 1, 2, 4 and 8 seconds before it is thrown. Pass `$page->next()` as `startingAfter` for the following page; it is `null` on the last one. Each `Charge` carries its status, amount, creation time, payment and payment method, `failureCode`, its `metadata` (Stripe copies the payment's metadata onto each charge when it is made) and its `Outcome`: the type (`authorized`, `issuer_declined`, `blocked`, …), the reason (a decline code, or a Radar reason such as `highest_risk_level` or `previously_declined_do_not_retry`), the network status, the risk level, the advice code and the Radar rule. A restricted key with read access to charges and payment intents is enough for both.

## Results, declines and webhooks

A `Result` is the outcome of a payment, whichever path reported it: a `Result\Status` (`Paid`, `Processing`, `RequiresAuthentication` or `Declined`), the payment, its amount, currency and card, and for a declined payment its `Decline`. A `Decline` holds a `Decline\Reason` with the codes it was classified from:

| Reason | Means | From Stripe |
|---|---|---|
| `Soft` | The issuer may accept a later attempt | Any other decline, such as `insufficient_funds` or `generic_decline` |
| `Hard` | Never charge this card again | Advice `do_not_try_again` or `confirm_card_data`; decline `fraudulent`, `stolen_card`, `lost_card`, `pickup_card`, `restricted_card`, `security_violation`, `revocation_of_authorization`, `revocation_of_all_authorizations`, `stop_payment_order`, `incorrect_number`, `invalid_account`, `expired_card`, `incorrect_cvc` or `card_not_supported` |
| `Fraud` | Stripe blocked the charge before the network | The charge's outcome type is `blocked`: a Radar risk level or rule, or Stripe's `previously_declined_do_not_retry` |
| `Authentication` | The issuer wants the customer to authenticate | `authentication_required` |

A blocked charge is `Fraud` whatever its codes, and a hard code outranks `authentication_required`.

`Stripe::decline($error, $charge)` classifies a `PaymentError` and, when it was read, the `Charge` behind it. Pass the charge where you have it: a Radar block reads as a plain `generic_decline` on the payment, and only the charge's `Outcome` shows it. `Stripe::mandateApplies($mandate, $paymentMethodId)` is the rule the adapter applies before it sends a mandate: the mandate is active and was issued for the card being charged, since Stripe rejects a mandate for any other card.

`parseWebhook($payload, $signature, $secret)` verifies the `Stripe-Signature` header with the endpoint's secret (HMAC-SHA256 of `{t}.{body}`, any `v1` signature may match, the timestamp must be within five minutes, and an empty secret never verifies) and returns a `Webhook`: the event ID, its `Webhook\Type`, when it was created and the object's metadata, with a `Result` for `PaymentSucceeded` and `PaymentFailed`, a `Dispute` for `DisputeOpened` and a `Mandate` for `MandateUpdated`. It never throws. A forged or stale signature, a body Pay can't read and an event type Pay doesn't parse each return a `Webhook\Refusal` whose `Refusal\Reason` is `Unverified`, `Expired`, `Malformed` or `Unsupported`; once the signature is verified the refusal keeps the event's ID and type.

`Payment\Request` describes a charge to make: the amount, customer and card, whether the customer is present to authenticate, and a required idempotency key derived from state saved before the charge.

`charge($request)` makes it and returns a `Result`. On Stripe it creates the PaymentIntent unconfirmed (with the request's statement descriptor, description and metadata), or reuses `paymentId` while that payment still awaits a card, confirmation or action, updating its metadata and then its amount and card where they differ. It then confirms the payment with `off_session` unless the customer is present, the mandate only when `mandateApplies()`, and the request's key as the confirm's `Idempotency-Key`. The confirm is the only request that can move money; the others keep a key of their own. A `paymentId` that already received money, or is `succeeded`, `processing` or `requires_capture`, is reported and not confirmed again; a cancelled one is replaced by a new payment.

| Stripe | `Result\Status` |
|---|---|
| `succeeded` | `Paid` |
| `processing`, `requires_capture`, or any unsettled payment that has received money | `Processing` |
| `requires_action` | `RequiresAuthentication` |
| a card error (`402`), or the payment left `requires_payment_method` or `canceled` | `Declined`, with the `Decline` from `decline()`, given the charge when the payment Stripe returns embeds it |

A decline is never thrown and never retried. `charge()` throws only what Stripe or the transport refuses: `TransportFailure`, `InvalidResponse`, `ProcessorFailure`, `PermissionDenied` and `InvalidRequest`. When Stripe refuses the key, reused with other parameters (`idempotency_error`) or still in flight (`409`), it raises `Conflict`. As for any refused update or confirm, `charge()` reads the payment once: a payment cancelled meanwhile is `Declined`; otherwise the `Conflict` is thrown and nothing is sent again. The first request's outcome is still Stripe's, so read it later, from the payment or its webhook, rather than charging again.

Pay is checked at PHPStan's maximum level over source and tests, with no baseline or ignored errors. Package checks also enforce Rector's PHP 8.5 modernization, code quality, dead code, type declaration, style and PHPUnit suites through `rector.php`.

## Tests

```bash
composer test                                       # unit tier, no network
STRIPE_SECRET=sk_test_... phpunit --group stripe    # calls Stripe's test mode
```

## License

[MIT](LICENSE)
