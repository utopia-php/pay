<?php

declare(strict_types=1);

namespace Utopia\Pay\Tests\Adapter;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Http\Client\ClientInterface;
use Utopia\Pay\Adapter\Stripe;
use Utopia\Pay\Decline\Reason as DeclineReason;
use Utopia\Pay\Mandate\Status as MandateStatus;
use Utopia\Pay\Result\Status;
use Utopia\Pay\Webhook;
use Utopia\Pay\Webhook\Refusal;
use Utopia\Pay\Webhook\Refusal\Reason;
use Utopia\Pay\Webhook\Type;

/** Recorded Stripe events, signed here as Stripe signs them: HMAC-SHA256 of "{t}.{body}" with the endpoint secret. */
final class StripeWebhookTest extends TestCase
{
    private const string FIXTURES = __DIR__ . '/../Fixtures/Stripe/';

    private static ?string $secret = null;

    public function testPaymentSucceeded(): void
    {
        $webhook = $this->parse('event.payment_intent.succeeded.json');

        $this->assertSame('evt_3QfRk2LkdIwHu7ix0eWm7L1d', $webhook->id);
        $this->assertSame(Type::PaymentSucceeded, $webhook->type);
        $this->assertSame(1_765_330_021, $webhook->created);
        $this->assertSame(['invoiceId' => 'inv_6758a1f2c3d4', 'teamId' => 'team_6758a1e0b1c2', 'scheduledConfirmation' => 'true'], $webhook->metadata);
        $this->assertSame(Status::Paid, $webhook->result?->status);
        $this->assertSame('pi_3QfRk2LkdIwHu7ix0kq2Yb9T', $webhook->result->paymentId);
        $this->assertSame(2500, $webhook->result->amount);
        $this->assertSame('usd', $webhook->result->currency);
        $this->assertSame('pm_1QfRjxLkdIwHu7ixq5Rk2N8v', $webhook->result->paymentMethodId);
        $this->assertNull($webhook->result->decline);
        $this->assertNull($webhook->dispute);
        $this->assertNull($webhook->mandate);
    }

    public function testPaymentFailedCarriesTheDecline(): void
    {
        $webhook = $this->parse('event.payment_intent.payment_failed.json');

        $this->assertSame(Type::PaymentFailed, $webhook->type);
        $this->assertSame('inv_6758a1f2c3d4', $webhook->metadata['invoiceId'] ?? null);
        $this->assertSame(Status::Declined, $webhook->result?->status);
        $this->assertSame('pi_3QfSa9LkdIwHu7ix1Wc8hJ2m', $webhook->result->paymentId);
        $this->assertSame(DeclineReason::Soft, $webhook->result->decline?->reason);
        $this->assertSame('insufficient_funds', $webhook->result->decline->code);
        $this->assertSame('Your card has insufficient funds.', $webhook->result->decline->message);
        // The payment's own method is null after a decline; the result names the card that declined.
        $this->assertSame('pm_1QfRjxLkdIwHu7ixq5Rk2N8v', $webhook->result->paymentMethodId);
    }

    public function testPaymentFailedClassifiesAHardDecline(): void
    {
        $webhook = $this->parse('event.payment_intent.payment_failed.json', ['"decline_code": "insufficient_funds"' => '"decline_code": "stolen_card"']);

        $this->assertSame(DeclineReason::Hard, $webhook->result?->decline?->reason);
        $this->assertSame('stolen_card', $webhook->result->decline->code);
    }

    public function testDisputeOpened(): void
    {
        $webhook = $this->parse('event.charge.dispute.created.json');

        $this->assertSame('evt_1QfTb4LkdIwHu7ixHq3Lm0Xc', $webhook->id);
        $this->assertSame(Type::DisputeOpened, $webhook->type);
        $this->assertSame([], $webhook->metadata);
        $this->assertNull($webhook->result);
        $this->assertSame('du_1QfTb3LkdIwHu7ixkN2pV8Rs', $webhook->dispute?->id);
        $this->assertSame('pi_3QfRk2LkdIwHu7ix0kq2Yb9T', $webhook->dispute->paymentId);
        $this->assertSame('ch_3QfRk2LkdIwHu7ix0d3T1aLp', $webhook->dispute->chargeId);
        $this->assertSame(2500, $webhook->dispute->amount);
        $this->assertSame('usd', $webhook->dispute->currency);
        $this->assertSame('fraudulent', $webhook->dispute->reason);
        $this->assertSame('needs_response', $webhook->dispute->status);
        $this->assertSame(1_766_275_199, $webhook->dispute->evidenceDueBy);
    }

    public function testMandateUpdated(): void
    {
        $webhook = $this->parse('event.mandate.updated.json');

        $this->assertSame(Type::MandateUpdated, $webhook->type);
        $this->assertNull($webhook->result);
        $this->assertSame('mandate_1QfUc6LkdIwHu7ixb3Lq8NmW', $webhook->mandate?->id);
        $this->assertSame(MandateStatus::Active, $webhook->mandate->status);
        $this->assertSame('pm_1QfUbzLkdIwHu7ixR4tYp9Kc', $webhook->mandate->paymentMethodId);
    }

    public function testUnknownTypeIsRefusedWithItsIdentity(): void
    {
        $refusal = $this->refusal($this->body('event.charge.refunded.json'), $this->sign($this->body('event.charge.refunded.json'), \time()));

        $this->assertSame(Reason::Unsupported, $refusal->reason);
        $this->assertSame('evt_3QfVd1LkdIwHu7ix2Kp7Tn3Q', $refusal->eventId);
        $this->assertSame('charge.refunded', $refusal->eventType);
    }

    /** @return iterable<string, array{string, string}> */
    public static function forgeries(): iterable
    {
        $body = (string) \file_get_contents(self::FIXTURES . 'event.payment_intent.succeeded.json');
        $now = \time();
        $signed = static fn (string $payload, string $secret): string => "t={$now},v1=" . \hash_hmac('sha256', "{$now}.{$payload}", $secret);

        yield 'another secret' => [$body, $signed($body, 'whsec_other')];
        yield 'tampered body' => [\str_replace('"amount": 2500', '"amount": 1', $body), $signed($body, self::secret())];
        yield 'no header' => [$body, ''];
        yield 'no v1 signature' => [$body, "t={$now},v0=" . \hash_hmac('sha256', "{$now}.{$body}", self::secret())];
        yield 'timestamp moved' => [$body, 't=' . ($now + 1) . ',v1=' . \hash_hmac('sha256', "{$now}.{$body}", self::secret())];
    }

    #[DataProvider('forgeries')]
    public function testForgedSignatureIsUnverified(string $payload, string $signature): void
    {
        $refusal = $this->refusal($payload, $signature);

        $this->assertSame(Reason::Unverified, $refusal->reason);
        $this->assertNull($refusal->eventId);
        $this->assertNull($refusal->eventType);
    }

    public function testSecretMustBeConfigured(): void
    {
        $body = $this->body('event.payment_intent.succeeded.json');
        $now = \time();

        foreach (['', ' '] as $secret) {
            $signature = "t={$now},v1=" . \hash_hmac('sha256', "{$now}.{$body}", $secret);
            $this->assertSame(Reason::Unverified, $this->refusal($body, $signature, $secret)->reason);
        }
    }

    public function testGenuineButExpiredSignatureIsExpired(): void
    {
        $body = $this->body('event.payment_intent.succeeded.json');

        $refusal = $this->refusal($body, $this->sign($body, \time() - 301));

        $this->assertSame(Reason::Expired, $refusal->reason);
        $this->assertNull($refusal->eventId);
    }

    public function testSignatureJustInsideTheToleranceIsAccepted(): void
    {
        $body = $this->body('event.payment_intent.succeeded.json');

        $this->assertInstanceOf(Webhook::class, $this->stripe()->parseWebhook($body, $this->sign($body, \time() - 290), self::secret()));
    }

    public function testRotatedSecretVerifiesWithEitherSignature(): void
    {
        $body = $this->body('event.mandate.updated.json');
        $now = \time();
        // During a secret roll Stripe sends one v1 per active secret.
        $signature = "t={$now},v1=" . \hash_hmac('sha256', "{$now}.{$body}", 'whsec_expiring') . ',v1=' . \hash_hmac('sha256', "{$now}.{$body}", self::secret());

        $this->assertInstanceOf(Webhook::class, $this->stripe()->parseWebhook($body, $signature, self::secret()));
    }

    /** @return iterable<string, array{string, ?string, ?string}> */
    public static function malformed(): iterable
    {
        yield 'not JSON' => ['{"id": "evt_1", "type": ', null, null];
        yield 'not an object' => ['["evt_1"]', null, null];
        yield 'no type' => ['{"id": "evt_1", "object": "event", "created": 1765330021, "data": {"object": {}}}', 'evt_1', null];
        yield 'object of another kind' => ['{"id": "evt_2", "object": "event", "created": 1765330021, "type": "payment_intent.succeeded", "data": {"object": {"id": "ch_1", "object": "charge"}}}', 'evt_2', 'payment_intent.succeeded'];
        yield 'payment missing its amount' => ['{"id": "evt_3", "object": "event", "created": 1765330021, "type": "payment_intent.succeeded", "data": {"object": {"id": "pi_1", "object": "payment_intent", "status": "succeeded"}}}', 'evt_3', 'payment_intent.succeeded'];
        yield 'no data' => ['{"id": "evt_4", "object": "event", "created": 1765330021, "type": "mandate.updated"}', 'evt_4', 'mandate.updated'];
    }

    #[DataProvider('malformed')]
    public function testSignedButUnreadableIsMalformed(string $payload, ?string $eventId, ?string $eventType): void
    {
        $refusal = $this->refusal($payload, $this->sign($payload, \time()));

        $this->assertSame(Reason::Malformed, $refusal->reason);
        $this->assertSame($eventId, $refusal->eventId);
        $this->assertSame($eventType, $refusal->eventType);
    }

    /** @param array<string, string> $replace text replaced in the recorded event before it is signed */
    private function parse(string $fixture, array $replace = []): Webhook
    {
        $body = \strtr($this->body($fixture), $replace);

        $webhook = $this->stripe()->parseWebhook($body, $this->sign($body, \time()), self::secret());
        $this->assertInstanceOf(Webhook::class, $webhook);

        return $webhook;
    }

    private function refusal(string $payload, string $signature, ?string $secret = null): Refusal
    {
        $secret ??= self::secret();
        $refusal = $this->stripe()->parseWebhook($payload, $signature, $secret);
        $this->assertInstanceOf(Refusal::class, $refusal);

        return $refusal;
    }

    private function sign(string $payload, int $timestamp): string
    {
        return "t={$timestamp},v1=" . \hash_hmac('sha256', "{$timestamp}.{$payload}", self::secret());
    }

    private function body(string $fixture): string
    {
        return (string) \file_get_contents(self::FIXTURES . $fixture);
    }

    /** Parsing a webhook never calls Stripe. */
    private function stripe(): Stripe
    {
        $client = $this->createMock(ClientInterface::class);
        $client->expects($this->never())->method('sendRequest');

        return new Stripe('sk_test_probe', client: $client);
    }

    private static function secret(): string
    {
        return self::$secret ??= 'whsec_' . \bin2hex(\random_bytes(16));
    }
}
