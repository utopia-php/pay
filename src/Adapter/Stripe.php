<?php

declare(strict_types=1);

namespace Utopia\Pay\Adapter;

use Psr\Http\Client\ClientExceptionInterface;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Client\NetworkExceptionInterface;
use Utopia\Client\Adapter\Curl\Client as Curl;
use Utopia\Client\Client;
use Utopia\Pay\Adapter\Stripe\CaptureMethod;
use Utopia\Pay\Adapter\Stripe\CardMandate as StripeCardMandate;
use Utopia\Pay\Adapter\Stripe\Currency;
use Utopia\Pay\Adapter\Stripe\ErrorType;
use Utopia\Pay\Adapter\Stripe\PaymentMethodType;
use Utopia\Pay\Address;
use Utopia\Pay\CardDetails;
use Utopia\Pay\CardMandate;
use Utopia\Pay\Charge;
use Utopia\Pay\Customer;
use Utopia\Pay\Decline;
use Utopia\Pay\Decline\Reason as DeclineReason;
use Utopia\Pay\Dispute;
use Utopia\Pay\Exception;
use Utopia\Pay\Exception\AuthenticationRequired;
use Utopia\Pay\Exception\Conflict;
use Utopia\Pay\Exception\Declined;
use Utopia\Pay\Exception\InvalidRequest;
use Utopia\Pay\Exception\InvalidResponse;
use Utopia\Pay\Exception\NotFound;
use Utopia\Pay\Exception\PermissionDenied;
use Utopia\Pay\Exception\ProcessorFailure;
use Utopia\Pay\Exception\RateLimited;
use Utopia\Pay\Exception\TransportFailure;
use Utopia\Pay\Mandate;
use Utopia\Pay\Mandate\Status as MandateStatus;
use Utopia\Pay\Page;
use Utopia\Pay\Pay;
use Utopia\Pay\Payload;
use Utopia\Pay\Payment;
use Utopia\Pay\Payment\Options;
use Utopia\Pay\Payment\Request;
use Utopia\Pay\Payment\Status as PaymentStatus;
use Utopia\Pay\PaymentError;
use Utopia\Pay\PaymentMethod;
use Utopia\Pay\Refund;
use Utopia\Pay\Refund\Reason;
use Utopia\Pay\Result;
use Utopia\Pay\Result\Status as ResultStatus;
use Utopia\Pay\SetupIntent;
use Utopia\Pay\Validator\Stripe\Webhook as WebhookValidator;
use Utopia\Pay\Webhook;
use Utopia\Pay\Webhook\Refusal;
use Utopia\Pay\Webhook\Refusal\Reason as RefusalReason;
use Utopia\Pay\Webhook\Type;
use Utopia\Psr7\Header;
use Utopia\Psr7\Method;
use Utopia\Psr7\Request\Factory as RequestFactory;

/** @phpstan-import-type CardOptions from StripeCardMandate
 * @phpstan-type Params array<string, scalar|null|CardOptions|array<array-key, scalar|null|array<string, scalar|null|list<string>>>> */
class Stripe extends Pay
{
    private const string BASE_URL = 'https://api.stripe.com/v1';

    /** Waits before each resend of a rate-limited read, in milliseconds. */
    private const array READ_BACKOFF = [1000, 2000, 4000, 8000];

    /** Advice codes that tell the merchant not to retry the card as it is. */
    private const array HARD_DECLINE_ADVICE = ['do_not_try_again', 'confirm_card_data'];

    /** Decline codes after which the card is not charged again: networks penalise retrying them, and Radar scores repeats as card testing. */
    private const array HARD_DECLINE_CODES = [
        'fraudulent',
        'stolen_card',
        'lost_card',
        'pickup_card',
        'restricted_card',
        'security_violation',
        'revocation_of_authorization',
        'revocation_of_all_authorizations',
        'stop_payment_order',
        'incorrect_number',
        'invalid_account',
        'expired_card',
        'incorrect_cvc',
        'card_not_supported',
    ];

    private readonly ClientInterface $client;

    private readonly RequestFactory $requestFactory;

    /** @var \Closure(int): void */
    private readonly \Closure $wait;

    /** The default client reuses its connection; inject a client to control transport or pooling.
     * @param (\Closure(int): void)|null $wait sleeps for the given milliseconds before a rate-limited read is sent again */
    public function __construct(private readonly string $secretKey, private readonly Currency $currency = Currency::USD, ?ClientInterface $client = null, ?\Closure $wait = null)
    {
        $this->wait = $wait ?? static function (int $milliseconds): void {
            usleep($milliseconds * 1000);
        };

        $this->client = $client ?? new Client(new Curl())
            ->withConnectionReuse()
            ->withHeaders([
                Header::USER_AGENT => php_uname('s').'-'.php_uname('r').':php-'.phpversion(),
            ]);

        $this->requestFactory = new RequestFactory();
    }

    public function purchase(int $amount, string $customerId, ?string $paymentMethodId = null, ?Options $options = null, ?string $currency = null): Payment
    {
        $path = '/payment_intents';
        $requestBody = [
            'amount' => $amount,
            'currency' => $this->currencyOf($currency),
            'customer' => $customerId,
            'payment_method' => $paymentMethodId,
            'off_session' => 'true',
            'confirm' => 'true',
        ];

        $requestBody = array_merge($requestBody, $options?->toArray() ?? []);
        // Stripe accepts off_session only when confirming, including false values.
        if ($requestBody['confirm'] === 'false') {
            unset($requestBody['off_session']);
        }
        $requestBody = $this->filterMandate($requestBody);

        $payload = $this->execute(Method::POST, $path, $requestBody, $options?->idempotencyKey);

        return Payment::fromPayload($payload);
    }

    public function authorize(int $amount, string $customerId, ?string $paymentMethodId = null, ?Options $options = null, ?string $currency = null): Payment
    {
        $path = '/payment_intents';
        $requestBody = [
            'amount' => $amount,
            'currency' => $this->currencyOf($currency),
            'customer' => $customerId,
            'payment_method' => $paymentMethodId,
            'capture_method' => CaptureMethod::Manual->value,
            'off_session' => 'true',
            'confirm' => 'true',
        ];

        $requestBody = $this->filterMandate(array_merge($requestBody, $options?->toArray() ?? []));

        $payload = $this->execute(Method::POST, $path, $requestBody, $options?->idempotencyKey);

        return Payment::fromPayload($payload);
    }

    public function capture(string $paymentId, ?int $amount = null, ?Options $options = null): Payment
    {
        $path = '/payment_intents/'.$this->reference($paymentId).'/capture';
        $requestBody = [];

        if ($amount !== null) {
            $requestBody['amount_to_capture'] = $amount;
        }

        $requestBody = array_merge($requestBody, $options?->toArray() ?? []);
        $payload = $this->execute(Method::POST, $path, $requestBody, $options?->idempotencyKey);

        return Payment::fromPayload($payload);
    }

    public function cancelAuthorization(string $paymentId, ?Options $options = null): Payment
    {
        $path = '/payment_intents/'.$this->reference($paymentId).'/cancel';
        $payload = $this->execute(Method::POST, $path, $options?->toArray() ?? [], $options?->idempotencyKey);

        return Payment::fromPayload($payload);
    }

    public function retryPurchase(string $paymentId, ?string $paymentMethodId = null, ?Options $options = null): Payment
    {
        $path = '/payment_intents/'.$this->reference($paymentId).'/confirm';
        $requestBody = [];
        if (! empty($paymentMethodId)) {
            $requestBody = [
                'payment_method' => $paymentMethodId,
            ];
        }

        $requestBody = $this->filterMandate(array_merge($requestBody, $options?->toArray() ?? []), $paymentId);
        $payload = $this->execute(Method::POST, $path, $requestBody, $options?->idempotencyKey);

        return Payment::fromPayload($payload);
    }

    public function refund(string $paymentId, ?int $amount = null, ?Reason $reason = null): Refund
    {
        $path = '/refunds';
        $requestBody = ['payment_intent' => $paymentId];
        if ($amount != null) {
            $requestBody['amount'] = $amount;
        }

        if ($reason != null) {
            $requestBody['reason'] = $reason->value;
        }

        return Refund::fromPayload($this->execute(Method::POST, $path, $requestBody));
    }

    public function getPayment(string $paymentId): Payment
    {
        $path = '/payment_intents/'.$this->reference($paymentId);

        return Payment::fromPayload($this->execute(Method::GET, $path));
    }

    public function updatePayment(string $paymentId, ?string $paymentMethodId = null, ?int $amount = null, ?string $currency = null, ?Options $options = null): Payment
    {
        $path = '/payment_intents/'.$this->reference($paymentId);
        $requestBody = [];
        if ($paymentMethodId != null) {
            $requestBody['payment_method'] = $paymentMethodId;
        }
        if ($amount != null) {
            $requestBody['amount'] = $amount;
        }

        if ($currency != null) {
            $requestBody['currency'] = $currency;
        }

        $requestBody = array_merge($requestBody, $options?->toArray() ?? []);

        return Payment::fromPayload($this->execute(Method::POST, $path, $requestBody, $options?->idempotencyKey));
    }

    public function createPaymentMethod(string $customerId, CardDetails $details): PaymentMethod
    {
        $path = '/payment_methods';

        $requestBody = [
            'type' => PaymentMethodType::Card->value,
            'card' => $details->toArray(),
        ];

        // Create payment method
        $payload = $this->execute(Method::POST, $path, $requestBody);
        $paymentMethodId = $payload->string('id');
        if ($paymentMethodId === null || $paymentMethodId === '') {
            throw new InvalidResponse(message: 'Missing payment method ID', code: 502);
        }

        // attach payment method to the customer
        $path .= '/'.$this->reference($paymentMethodId).'/attach';

        return PaymentMethod::fromPayload($this->execute(Method::POST, $path, ['customer' => $customerId]));
    }

    /** @return list<PaymentMethod> */
    public function listPaymentMethods(string $customerId): array
    {
        $path = '/customers/'.$this->reference($customerId).'/payment_methods';

        return array_map(PaymentMethod::fromPayload(...), $this->execute(Method::GET, $path)->objects('data'));
    }

    public function getPaymentMethod(string $customerId, string $paymentMethodId): PaymentMethod
    {
        $path = '/customers/'.$this->reference($customerId).'/payment_methods/'.$this->reference($paymentMethodId);

        return PaymentMethod::fromPayload($this->execute(Method::GET, $path));
    }

    public function updatePaymentMethodBillingDetails(string $paymentMethodId, ?string $name = null, ?string $email = null, ?string $phone = null, ?Address $address = null): PaymentMethod
    {
        $path = '/payment_methods/'.$this->reference($paymentMethodId);
        $requestBody = [];
        $requestBody['billing_details'] = [];
        if (! empty($name)) {
            $requestBody['billing_details']['name'] = $name;
        }
        if (! empty($email)) {
            $requestBody['billing_details']['email'] = $email;
        }
        if (! empty($phone)) {
            $requestBody['billing_details']['phone'] = $phone;
        }
        if (! is_null($address)) {
            $requestBody['billing_details']['address'] = $address->asArray();
        }

        return PaymentMethod::fromPayload($this->execute(Method::POST, $path, $requestBody));
    }

    public function updatePaymentMethod(string $paymentMethodId, CardDetails $details): PaymentMethod
    {
        $path = '/payment_methods/'.$this->reference($paymentMethodId);

        $requestBody = [
            'card' => $details->toArray(),
        ];

        return PaymentMethod::fromPayload($this->execute(Method::POST, $path, $requestBody));
    }

    public function deletePaymentMethod(string $paymentMethodId): bool
    {
        $path = '/payment_methods/'.$this->reference($paymentMethodId).'/detach';
        $this->execute(Method::POST, $path);

        return true;
    }

    public function createCustomer(string $name, string $email, ?Address $address = null, ?string $paymentMethod = null): Customer
    {
        $path = '/customers';
        $requestBody = [
            'name' => $name,
            'email' => $email,
        ];
        if (! empty($paymentMethod)) {
            $requestBody['payment_method'] = $paymentMethod;
        }
        if (! empty($address)) {
            $requestBody['address'] = $address->asArray();
        }
        $payload = $this->execute(Method::POST, $path, $requestBody);

        return Customer::fromPayload($payload);
    }

    /** @return list<Customer> */
    public function listCustomers(): array
    {
        return array_map(Customer::fromPayload(...), $this->execute(Method::GET, '/customers')->objects('data'));
    }

    public function getCustomer(string $customerId): Customer
    {
        $path = '/customers/'.$this->reference($customerId);
        $payload = $this->execute(Method::GET, $path);

        return Customer::fromPayload($payload);
    }

    public function updateCustomer(string $customerId, string $name, string $email, ?Address $address = null, ?string $paymentMethod = null): Customer
    {
        $path = '/customers/'.$this->reference($customerId);
        $requestBody = [
            'name' => $name,
            'email' => $email,
        ];
        if (! empty($paymentMethod)) {
            $requestBody['payment_method'] = $paymentMethod;
        }
        if (! is_null($address)) {
            $requestBody['address'] = $address->asArray();
        }

        return Customer::fromPayload($this->execute(Method::POST, $path, $requestBody));
    }

    public function deleteCustomer(string $customerId): bool
    {
        $path = '/customers/'.$this->reference($customerId);
        $payload = $this->execute(Method::DELETE, $path);

        return $payload->boolean('deleted') ?? false;
    }

    /** @param list<string|PaymentMethodType> $paymentMethodTypes */
    public function createFuturePayment(string $customerId, ?string $paymentMethod = null, array $paymentMethodTypes = [PaymentMethodType::Card], ?CardMandate $mandate = null, ?string $paymentMethodConfiguration = null): SetupIntent
    {
        $path = '/setup_intents';
        $requestBody = [
            'customer' => $customerId,
            'payment_method_types' => array_map(static function (string|PaymentMethodType $type): string {
                if (is_string($type)) {
                    $type = PaymentMethodType::tryFrom($type) ?? throw new InvalidRequest(message: 'Unsupported Stripe payment method type: '.$type, code: 400);
                }
                return $type->value;
            }, $paymentMethodTypes),
        ];

        if ($paymentMethod != null) {
            $requestBody['payment_method'] = $paymentMethod;
        }

        if ($paymentMethodConfiguration != null) {
            $requestBody['payment_method_configuration'] = $paymentMethodConfiguration;
            $requestBody['automatic_payment_methods'] = [
                'enabled' => 'true',
            ];
            unset($requestBody['payment_method_types']);
        }

        if (! empty($mandate)) {
            $requestBody['payment_method_options'] = new StripeCardMandate($mandate)->toArray();
        }

        $payload = $this->execute(Method::POST, $path, $requestBody);

        return SetupIntent::fromPayload($payload);
    }

    public function getFuturePayment(string $id): SetupIntent
    {
        $path = '/setup_intents/'.$this->reference($id);

        return SetupIntent::fromPayload($this->execute(Method::GET, $path));
    }

    /** @return list<SetupIntent> */
    public function listFuturePayment(?string $customerId = null, ?string $paymentMethodId = null): array
    {
        $path = '/setup_intents';
        $requestBody = [];
        if ($customerId != null) {
            $requestBody['customer'] = $customerId;
        }

        if ($paymentMethodId != null) {
            $requestBody['payment_method'] = $paymentMethodId;
        }
        $payload = $this->execute(Method::GET, $path, $requestBody);

        return array_map(SetupIntent::fromPayload(...), $payload->objects('data'));
    }

    public function updateFuturePayment(string $id, ?string $customerId = null, ?string $paymentMethod = null, ?CardMandate $mandate = null, ?string $paymentMethodConfiguration = null): SetupIntent
    {
        $path = '/setup_intents/'.$this->reference($id);
        $requestBody = [];
        if ($customerId != null) {
            $requestBody['customer'] = $customerId;
        }
        if ($paymentMethod != null) {
            $requestBody['payment_method'] = $paymentMethod;
        }
        if ($paymentMethodConfiguration != null) {
            $requestBody['payment_method_configuration'] = $paymentMethodConfiguration;
        }
        if (! empty($mandate)) {
            $requestBody['payment_method_options'] = new StripeCardMandate($mandate)->toArray();
        }

        return SetupIntent::fromPayload($this->execute(Method::POST, $path, $requestBody));
    }

    public function getMandate(string $id): Mandate
    {
        $path = '/mandates/'.$this->reference($id);

        return Mandate::fromPayload($this->execute(Method::GET, $path));
    }

    /** @return list<Dispute> */
    public function listDisputes(?int $limit = null, ?string $paymentIntentId = null, ?string $chargeId = null, ?int $createdAfter = null): array
    {
        $path = '/disputes';
        $requestBody = [];

        if ($limit !== null) {
            $requestBody['limit'] = $limit;
        }

        if ($paymentIntentId !== null) {
            $requestBody['payment_intent'] = $paymentIntentId;
        }
        if ($chargeId !== null) {
            $requestBody['charge'] = $chargeId;
        }
        if ($createdAfter !== null) {
            $requestBody['created'] = [
                'gte' => $createdAfter,
            ];
        }

        $payload = $this->execute(Method::GET, $path, $requestBody);

        return array_map(Dispute::fromPayload(...), $payload->objects('data'));
    }

    /** @return Page<Charge> */
    public function listCharges(int $createdFrom, int $createdBefore, ?string $startingAfter = null, int $limit = 100): Page
    {
        $payload = $this->read('/charges', $this->listQuery($createdFrom, $createdBefore, $startingAfter, $limit));

        return new Page(array_map(Charge::fromPayload(...), $payload->objects('data')), $payload->boolean('has_more') ?? false);
    }

    /** @return Page<Payment> */
    public function listPayments(int $createdFrom, int $createdBefore, ?string $startingAfter = null, int $limit = 100): Page
    {
        $payload = $this->read('/payment_intents', $this->listQuery($createdFrom, $createdBefore, $startingAfter, $limit));

        return new Page(array_map(Payment::fromPayload(...), $payload->objects('data')), $payload->boolean('has_more') ?? false);
    }

    public function parseWebhook(string $payload, string $signature, string $secret): Webhook|Refusal
    {
        $validator = new WebhookValidator();
        // A tolerance of 0 checks the signature alone, so a genuine but stale event is told apart from a forged one.
        if (!$validator->isValid($payload, $signature, $secret, 0)) {
            return new Refusal(RefusalReason::Unverified);
        }
        if (!$validator->isValid($payload, $signature, $secret, WebhookValidator::DEFAULT_TOLERANCE)) {
            return new Refusal(RefusalReason::Expired);
        }

        $id = null;
        $name = null;
        try {
            $decoded = json_decode($payload, flags: JSON_THROW_ON_ERROR);
            if (!$decoded instanceof \stdClass) {
                return new Refusal(RefusalReason::Malformed);
            }
            $event = new Payload($decoded);
            $id = $event->string('id');
            $name = $event->string('type');
            if ($id === null || $name === null) {
                return new Refusal(RefusalReason::Malformed, $id, $name);
            }
            $type = match ($name) {
                'payment_intent.succeeded' => Type::PaymentSucceeded,
                'payment_intent.payment_failed' => Type::PaymentFailed,
                'charge.dispute.created' => Type::DisputeOpened,
                'mandate.updated' => Type::MandateUpdated,
                default => null,
            };
            if (!$type instanceof Type) {
                return new Refusal(RefusalReason::Unsupported, $id, $name);
            }

            $created = $event->integer('created');
            $object = $event->object('data')?->object('object');
            $expected = match ($type) {
                Type::PaymentSucceeded, Type::PaymentFailed => 'payment_intent',
                Type::DisputeOpened => 'dispute',
                Type::MandateUpdated => 'mandate',
            };
            if ($created === null || !$object instanceof Payload || $object->string('object') !== $expected) {
                return new Refusal(RefusalReason::Malformed, $id, $name);
            }

            return match ($type) {
                Type::PaymentSucceeded, Type::PaymentFailed => new Webhook($id, $type, $created, result: $this->webhookResult($type, Payment::fromPayload($object)), metadata: $object->metadata()),
                Type::DisputeOpened => new Webhook($id, $type, $created, dispute: Dispute::fromPayload($object), metadata: $object->metadata()),
                Type::MandateUpdated => new Webhook($id, $type, $created, mandate: Mandate::fromPayload($object)),
            };
        } catch (\JsonException|InvalidResponse) {
            return new Refusal(RefusalReason::Malformed, $id, $name);
        }
    }

    /**
     * Classifies a refused charge from the payment's last error and, when it was read, the charge
     * itself. Only the charge's outcome shows that Stripe blocked it before the network: on the
     * payment, a Radar block reads as a plain generic_decline.
     */
    public function decline(?PaymentError $error = null, ?Charge $charge = null): Decline
    {
        $outcome = $charge?->outcome;
        $codes = [$error?->declineCode, $error?->code, $outcome?->reason, $charge?->failureCode];
        $adviceCodes = [$error?->adviceCode, $outcome?->adviceCode];

        $reason = match (true) {
            // Radar's rules and risk levels, and Stripe's own retry guard (previously_declined_do_not_retry).
            $outcome?->type === 'blocked' => DeclineReason::Fraud,
            array_any($adviceCodes, static fn (?string $code): bool => in_array($code, self::HARD_DECLINE_ADVICE, strict: true)),
            array_any($codes, static fn (?string $code): bool => in_array($code, self::HARD_DECLINE_CODES, strict: true)) => DeclineReason::Hard,
            in_array(Exception::AUTHENTICATION_REQUIRED, $codes, strict: true) => DeclineReason::Authentication,
            default => DeclineReason::Soft,
        };

        return new Decline(
            reason: $reason,
            code: $error->declineCode ?? $error->code ?? $outcome->reason ?? $charge?->failureCode,
            adviceCode: $error->adviceCode ?? $outcome?->adviceCode,
            paymentMethodId: $error->paymentMethodId ?? $charge?->paymentMethodId,
            message: $error?->message,
            outcome: $outcome,
        );
    }

    /** Stripe refuses a mandate issued for another card, so only an active mandate for the charged card applies. */
    public function mandateApplies(Mandate $mandate, ?string $paymentMethodId): bool
    {
        return $mandate->status === MandateStatus::Active && $paymentMethodId !== null && $mandate->paymentMethodId === $paymentMethodId;
    }

    /**
     * Creates the payment unconfirmed, or reuses the request's payment while it can still be
     * confirmed, then confirms it with the request's idempotency key. Only the confirm can move
     * money, so it is the one request the key protects. A payment that already took or is taking
     * money is reported, never confirmed again.
     *
     * A key Stripe refuses (reused with other parameters, or still in flight) raises Conflict,
     * like any request Stripe refuses: the payment is read, a cancelled one is reported as
     * declined, and otherwise the exception is thrown with nothing resent. The first request's
     * outcome is the caller's to read later.
     */
    public function charge(Request $request): Result
    {
        $payment = $request->paymentId === null ? null : $this->getPayment($request->paymentId);
        if ($payment instanceof Payment && ($payment->amountReceived > 0 || in_array($payment->status, [PaymentStatus::Succeeded, PaymentStatus::Processing, PaymentStatus::RequiresCapture], strict: true))) {
            return $this->chargeResult($payment);
        }

        try {
            if ($payment instanceof Payment && in_array($payment->status, [PaymentStatus::RequiresPaymentMethod, PaymentStatus::RequiresConfirmation, PaymentStatus::RequiresAction], strict: true)) {
                if ($request->metadata !== []) {
                    $payment = $this->updatePayment($payment->id, options: new Options(metadata: $request->metadata));
                }
            } else {
                $payment = $this->purchase($request->amount, $request->customerId, $request->paymentMethodId, new Options(
                    offSession: false,
                    confirm: false,
                    statementDescriptor: $request->statementDescriptor,
                    description: $request->description,
                    metadata: $request->metadata,
                ));
            }

            try {
                if ($payment->amount !== $request->amount || $payment->paymentMethodId !== $request->paymentMethodId) {
                    $payment = $this->updatePayment($payment->id, $request->paymentMethodId, $request->amount);
                }
                $payment = $this->retryPurchase($payment->id, $request->paymentMethodId, new Options(
                    offSession: !$request->customerPresent,
                    mandate: $request->mandateId,
                    idempotencyKey: $request->idempotencyKey,
                ));
            } catch (InvalidRequest $invalidRequest) {
                // A payment cancelled between creation and confirmation cannot capture.
                $current = $this->getPayment($payment->id);
                if ($current->status !== PaymentStatus::Canceled) {
                    throw $invalidRequest;
                }
                $payment = $current;
            }
        } catch (AuthenticationRequired|Declined $declined) {
            $paymentId = $declined->error->paymentId ?? $payment->id ?? throw $declined;

            return $this->chargeResult($declined->error->payment ?? $this->getPayment($paymentId), $declined->error ?? new PaymentError());
        }

        return $this->chargeResult($payment);
    }

    /** A refusal is classified from its error when Stripe raised one, otherwise from the payment's last error. */
    private function chargeResult(Payment $payment, ?PaymentError $error = null): Result
    {
        $status = $error instanceof PaymentError ? ResultStatus::Declined : match ($payment->status) {
            PaymentStatus::Succeeded => ResultStatus::Paid,
            PaymentStatus::Processing, PaymentStatus::RequiresCapture => ResultStatus::Processing,
            PaymentStatus::RequiresAction => ResultStatus::RequiresAuthentication,
            default => ResultStatus::Declined,
        };
        // Money received without settling is held for reconciliation, never a decline the caller would retry.
        if ($status === ResultStatus::Declined && $payment->amountReceived > 0) {
            $status = ResultStatus::Processing;
        }
        $decline = $status === ResultStatus::Declined ? $this->decline($error ?? $payment->lastPaymentError, $payment->charges[0] ?? null) : null;

        return new Result(
            status: $status,
            paymentId: $payment->id,
            amount: $payment->amount,
            currency: $payment->currency,
            paymentMethodId: $payment->paymentMethodId ?? $decline?->paymentMethodId,
            decline: $decline,
        );
    }

    /** Stripe nulls a declined payment's own payment method; the card that declined is on its last error. */
    private function webhookResult(Type $type, Payment $payment): Result
    {
        $decline = $type === Type::PaymentFailed ? $this->decline($payment->lastPaymentError, $payment->charges[0] ?? null) : null;

        return new Result(
            status: $decline instanceof Decline ? ResultStatus::Declined : ResultStatus::Paid,
            paymentId: $payment->id,
            amount: $payment->amount,
            currency: $payment->currency,
            paymentMethodId: $payment->paymentMethodId ?? $decline?->paymentMethodId,
            decline: $decline,
        );
    }

    /** @return Params */
    private function listQuery(int $createdFrom, int $createdBefore, ?string $startingAfter, int $limit): array
    {
        $query = [
            'created' => ['gte' => $createdFrom, 'lt' => $createdBefore],
            'limit' => max(1, min(100, $limit)),
        ];
        if ($startingAfter !== null) {
            $query['starting_after'] = $startingAfter;
        }

        return $query;
    }

    private function reference(string $id): string
    {
        if (preg_match('/^[A-Za-z0-9_-]+$/D', $id) !== 1) {
            throw new InvalidRequest(message: 'Invalid payment reference', code: 400);
        }

        return $id;
    }

    private function currencyOf(?string $currency): string
    {
        if ($currency === null) {
            return $this->currency->value;
        }

        return (Currency::tryFrom(strtolower($currency)) ?? throw new InvalidRequest(message: 'Unsupported Stripe currency', code: 400))->value;
    }

    /** A GET changes nothing, so a rate-limited one is sent again after a growing wait.
     * @param Params $query */
    private function read(string $path, array $query): Payload
    {
        foreach (self::READ_BACKOFF as $milliseconds) {
            try {
                return $this->execute(Method::GET, $path, $query);
            } catch (RateLimited) {
                ($this->wait)($milliseconds);
            }
        }

        return $this->execute(Method::GET, $path, $query);
    }

    /** A stale or unavailable mandate is omitted so it cannot prevent the charge.
     * @param Params $params
     * @return Params
     */
    private function filterMandate(array $params, ?string $paymentId = null): array
    {
        if (!is_string($params['mandate'] ?? null) || $params['mandate'] === '') {
            unset($params['mandate']);

            return $params;
        }

        try {
            $mandate = $this->getMandate($params['mandate']);
            $methodId = $params['payment_method'] ?? ($paymentId === null ? null : $this->getPayment($paymentId)->paymentMethodId);
            if ($this->mandateApplies($mandate, is_string($methodId) ? $methodId : null)) {
                return $params;
            }
        } catch (\Throwable) {
            // A failed lookup must not prevent a charge without a mandate.
        }

        unset($params['mandate']);

        return $params;
    }

    /** Stripe uses query filters for GET and form bodies with bracket notation otherwise.
     * @param Params $requestBody */
    private function execute(string $method, string $path, array $requestBody = [], ?string $idempotencyKey = null): Payload
    {
        $url = self::BASE_URL.$path;

        $request = $method === Method::GET
            ? $this->requestFactory->query($method, $url, $requestBody)
            : $this->requestFactory->form($method, $url, $requestBody);

        $request = $request->withHeader(Header::AUTHORIZATION, 'Bearer '.$this->secretKey);

        // One key per call, kept across the retry, so Stripe replays a POST it already applied instead of applying it twice.
        if ($method === Method::POST) {
            $request = $request->withHeader('Idempotency-Key', $idempotencyKey ?? bin2hex(random_bytes(16)));
        }

        try {
            try {
                $response = $this->client->sendRequest($request);
            } catch (NetworkExceptionInterface) {
                // A timeout or dropped connection leaves no response; the idempotency key makes resending safe.
                $response = $this->client->sendRequest($request);
            }
        } catch (ClientExceptionInterface $clientException) {
            throw new TransportFailure(message: $clientException->getMessage(), code: 0, previous: $clientException);
        }

        $body = (string) $response->getBody();
        try {
            $decoded = json_decode($body, flags: JSON_THROW_ON_ERROR);
            if (!$decoded instanceof \stdClass) {
                throw new \UnexpectedValueException('Expected a processor JSON object');
            }
            $payload = new Payload($decoded);
            if ($response->getStatusCode() >= 400) {
                $error = $payload->object('error');
                $details = $error === null ? new PaymentError() : PaymentError::fromPayload($error);
                $errorType = ErrorType::tryFrom($details->type ?? '');
                $processorCode = ($errorType === ErrorType::Card ? $details->declineCode : null) ?? $details->code ?? Exception::GENERAL_UNKNOWN;
                $failure = match (true) {
                    $response->getStatusCode() === 401, $response->getStatusCode() === 403 => PermissionDenied::class,
                    $response->getStatusCode() === 404 => NotFound::class,
                    $response->getStatusCode() === 409 => Conflict::class,
                    $response->getStatusCode() === 429 => RateLimited::class,
                    $response->getStatusCode() >= 500, $response->getStatusCode() === 424 => ProcessorFailure::class,
                    $errorType === ErrorType::Card => $processorCode === Exception::AUTHENTICATION_REQUIRED ? AuthenticationRequired::class : Declined::class,
                    $errorType === ErrorType::InvalidRequest => InvalidRequest::class,
                    $errorType === ErrorType::Idempotency => Conflict::class,
                    $errorType === ErrorType::Api => ProcessorFailure::class,
                    default => Exception::class,
                };
                throw new $failure(
                    type: $processorCode,
                    message: $details->message ?? 'Unknown processor error',
                    code: $response->getStatusCode(),
                    error: $details,
                    requestId: $response->getHeaderLine('Request-Id') ?: null,
                );
            }
            return $payload;
        } catch (InvalidResponse $e) {
            throw new InvalidResponse(message: $e->getMessage(), code: $response->getStatusCode() >= 400 ? $response->getStatusCode() : 502, previous: $e, requestId: $response->getHeaderLine('Request-Id') ?: null);
        } catch (\JsonException|\UnexpectedValueException|\ValueError $e) {
            throw new InvalidResponse(message: 'Invalid processor response: '.$e->getMessage(), code: $response->getStatusCode() >= 400 ? $response->getStatusCode() : 502, previous: $e, requestId: $response->getHeaderLine('Request-Id') ?: null);
        }
    }
}
