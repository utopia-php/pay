<?php

declare(strict_types=1);

namespace Utopia\Pay\Tests\Adapter;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Utopia\Pay\Adapter\Stripe;
use Utopia\Pay\Decline\Reason;
use Utopia\Pay\Exception\Conflict;
use Utopia\Pay\Payment\Request;
use Utopia\Pay\Result\Status;
use Utopia\Psr7\Response;
use Utopia\Psr7\Stream;

/** charge() over a client that answers with recorded Stripe responses, in the order Stripe would be asked. */
final class StripeChargeTest extends TestCase
{
    private const string FIXTURES = __DIR__ . '/../Fixtures/Stripe/';

    private const string PAYMENT = 'pi_3QgA1bLkdIwHu7ix0Cr7Ym2D';

    private const string CARD = 'pm_1QfRjxLkdIwHu7ixq5Rk2N8v';

    private const string MANDATE = 'mandate_1QfRk0LkdIwHu7ixT6pNw3Yc';

    private const string KEY = 'invoice:inv_6758a1f2c3d4:attempt:2:method:pm_1QfRjxLkdIwHu7ixq5Rk2N8v';

    private const string CREATE = 'POST /v1/payment_intents';

    private const string CONFIRM = 'POST /v1/payment_intents/' . self::PAYMENT . '/confirm';

    private const string READ = 'GET /v1/payment_intents/' . self::PAYMENT;

    private const string UPDATE = 'POST /v1/payment_intents/' . self::PAYMENT;

    /** @var list<RequestInterface> */
    private array $requests = [];

    public function testAFreshChargeCreatesThePaymentUnconfirmedThenConfirmsItOffSession(): void
    {
        $result = $this->stripe([
            [self::CREATE, 200, $this->fixture('payment_intent.requires_confirmation.json')],
            [self::CONFIRM, 200, $this->fixture('payment_intent.succeeded.json')],
        ])->charge($this->request());

        $create = $this->params(0);
        $this->assertSame('2500', $create['amount']);
        $this->assertSame('usd', $create['currency']);
        $this->assertSame('cus_RYmB2Fq0xVb7Lk', $create['customer']);
        $this->assertSame(self::CARD, $create['payment_method']);
        $this->assertSame('false', $create['confirm']);
        $this->assertSame('APPWRITE_PRO', $create['statement_descriptor']);
        $this->assertSame(['invoiceId' => 'inv_6758a1f2c3d4', 'teamId' => 'team_6758a1e0b1c2', 'scheduledConfirmation' => 'true'], $create['metadata']);
        $this->assertArrayNotHasKey('off_session', $create, 'Stripe accepts off_session only on a request that confirms');
        $this->assertArrayNotHasKey('mandate', $create);

        $this->assertSame(['payment_method' => self::CARD, 'off_session' => 'true'], $this->params(1));

        $this->assertSame(Status::Paid, $result->status);
        $this->assertSame(self::PAYMENT, $result->paymentId);
        $this->assertSame(2500, $result->amount);
        $this->assertSame('usd', $result->currency);
        $this->assertSame(self::CARD, $result->paymentMethodId);
        $this->assertNull($result->decline);
    }

    /** @return iterable<string, array{string, Status}> */
    public static function confirmed(): iterable
    {
        yield 'succeeded' => ['payment_intent.succeeded.json', Status::Paid];
        yield 'processing' => ['payment_intent.processing.json', Status::Processing];
        yield 'requires_action' => ['payment_intent.requires_action.json', Status::RequiresAuthentication];
    }

    #[DataProvider('confirmed')]
    public function testTheConfirmedPaymentsStatusIsTheResult(string $fixture, Status $status): void
    {
        $result = $this->stripe([
            [self::CREATE, 200, $this->fixture('payment_intent.requires_confirmation.json')],
            [self::CONFIRM, 200, $this->fixture($fixture)],
        ])->charge($this->request());

        $this->assertSame($status, $result->status);
        $this->assertSame(self::PAYMENT, $result->paymentId);
        $this->assertNull($result->decline);
    }

    /** @return iterable<string, array{string, Reason, string, ?string, ?string}> */
    public static function declines(): iterable
    {
        yield 'soft: insufficient funds' => ['error.card_declined.insufficient_funds.json', Reason::Soft, 'insufficient_funds', 'try_again_later', null];
        yield 'hard: expired card' => ['error.card_declined.expired_card.json', Reason::Hard, 'expired_card', null, null];
        yield 'Radar block, read from the charge Stripe returned' => ['error.card_declined.blocked.json', Reason::Fraud, 'generic_decline', null, 'highest_risk_level'];
    }

    #[DataProvider('declines')]
    public function testADeclineIsAResultClassifiedFromTheErrorAndItsChargeAndIsNotRetried(string $fixture, Reason $reason, string $code, ?string $advice, ?string $outcomeReason): void
    {
        $result = $this->stripe([
            [self::CREATE, 200, $this->fixture('payment_intent.requires_confirmation.json')],
            [self::CONFIRM, 402, $this->fixture($fixture)],
        ])->charge($this->request());

        $this->assertSame(Status::Declined, $result->status);
        $this->assertSame(self::PAYMENT, $result->paymentId);
        $this->assertSame(2500, $result->amount);
        // Stripe nulls the declined payment's own card; the card that declined is on the error.
        $this->assertSame(self::CARD, $result->paymentMethodId);
        $this->assertSame($reason, $result->decline?->reason);
        $this->assertSame($code, $result->decline->code);
        $this->assertSame($advice, $result->decline->adviceCode);
        if ($outcomeReason !== null) {
            $this->assertSame('blocked', $result->decline->outcome?->type);
            $this->assertSame($outcomeReason, $result->decline->outcome->reason);
        }
        $this->assertSame([self::CREATE, self::CONFIRM], $this->sent(), 'One confirm, no resend and no read: the error carries the payment');
    }

    public function testOffSessionAuthenticationIsADeclineForAuthentication(): void
    {
        $result = $this->stripe([
            [self::CREATE, 200, $this->fixture('payment_intent.requires_confirmation.json', ['id' => 'pi_3QfWj3LkdIwHu7ix3Ue5Ma7S', 'payment_method' => 'pm_1QfWiyLkdIwHu7ixW3sDq6Hk'])],
            ['POST /v1/payment_intents/pi_3QfWj3LkdIwHu7ix3Ue5Ma7S/confirm', 402, $this->fixture('error.authentication_required.json')],
        ])->charge($this->request(paymentMethodId: 'pm_1QfWiyLkdIwHu7ixW3sDq6Hk'));

        $this->assertSame(Status::Declined, $result->status);
        $this->assertSame('pi_3QfWj3LkdIwHu7ix3Ue5Ma7S', $result->paymentId);
        $this->assertSame(Reason::Authentication, $result->decline?->reason);
        $this->assertSame('pm_1QfWiyLkdIwHu7ixW3sDq6Hk', $result->paymentMethodId);
    }

    /** @return iterable<string, array{array<string, string>, bool}> */
    public static function mandates(): iterable
    {
        yield 'active, for the charged card' => [[], true];
        yield 'active, for another card' => [['payment_method' => 'pm_1QfQz8LkdIwHu7ixA2bVc7Rt'], false];
        yield 'inactive' => [['status' => 'inactive'], false];
    }

    /** @param array<string, string> $mandate */
    #[DataProvider('mandates')]
    public function testTheMandateIsSentOnTheConfirmOnlyWhenItApplies(array $mandate, bool $applies): void
    {
        $result = $this->stripe([
            [self::CREATE, 200, $this->fixture('payment_intent.requires_confirmation.json')],
            ['GET /v1/mandates/' . self::MANDATE, 200, $this->fixture('mandate.active.json', $mandate)],
            [self::CONFIRM, 200, $this->fixture('payment_intent.succeeded.json')],
        ])->charge($this->request(mandateId: self::MANDATE));

        $this->assertArrayNotHasKey('mandate', $this->params(0));
        $confirm = $this->params(2);
        $this->assertSame(self::CARD, $confirm['payment_method']);
        $this->assertSame($applies ? self::MANDATE : null, $confirm['mandate'] ?? null);
        $this->assertSame(Status::Paid, $result->status);
    }

    public function testTheIdempotencyKeyIsOnTheConfirmAsAHeaderAndNeverInTheBody(): void
    {
        $this->stripe([
            [self::CREATE, 200, $this->fixture('payment_intent.requires_confirmation.json')],
            [self::CONFIRM, 200, $this->fixture('payment_intent.succeeded.json')],
        ])->charge($this->request());

        [$create, $confirm] = $this->requests;
        $this->assertSame([self::KEY], $confirm->getHeader('Idempotency-Key'));
        $this->assertStringNotContainsString('attempt', \urldecode((string) $confirm->getBody()));
        $this->assertStringNotContainsString('attempt', \urldecode((string) $create->getBody()));
        // The create moves no money; like today's create it keeps a key of its own.
        $this->assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $create->getHeaderLine('Idempotency-Key'));
    }

    public function testACustomerWhoIsPresentIsConfirmedOnSession(): void
    {
        $this->stripe([
            [self::CREATE, 200, $this->fixture('payment_intent.requires_confirmation.json')],
            [self::CONFIRM, 200, $this->fixture('payment_intent.requires_action.json')],
        ])->charge($this->request(customerPresent: true));

        $this->assertSame('false', $this->params(1)['off_session']);
    }

    public function testAPaymentStillAwaitingACardIsReusedAndConfirmedWithTheRequestsAmountAndCard(): void
    {
        $declined = $this->fixture('payment_intent.requires_confirmation.json', ['status' => 'requires_payment_method', 'amount' => 2000, 'payment_method' => null]);

        $result = $this->stripe([
            [self::READ, 200, $declined],
            [self::UPDATE, 200, $declined],
            [self::UPDATE, 200, $this->fixture('payment_intent.requires_confirmation.json')],
            [self::CONFIRM, 200, $this->fixture('payment_intent.succeeded.json')],
        ])->charge($this->request(paymentId: self::PAYMENT));

        $this->assertSame(['metadata' => ['invoiceId' => 'inv_6758a1f2c3d4', 'teamId' => 'team_6758a1e0b1c2', 'scheduledConfirmation' => 'true']], $this->params(1));
        $this->assertSame(['payment_method' => self::CARD, 'amount' => '2500'], $this->params(2));
        $this->assertSame([self::KEY], $this->requests[3]->getHeader('Idempotency-Key'));
        $this->assertSame(Status::Paid, $result->status);
    }

    /** @return iterable<string, array{string, array<string, string|int|null>, Status}> */
    public static function settled(): iterable
    {
        yield 'succeeded' => ['payment_intent.succeeded.json', [], Status::Paid];
        yield 'processing' => ['payment_intent.processing.json', [], Status::Processing];
        yield 'received part of the amount, then failed' => ['payment_intent.processing.json', ['status' => 'requires_payment_method', 'amount_received' => 1000], Status::Processing];
    }

    /** @param array<string, string|int|null> $override */
    #[DataProvider('settled')]
    public function testAPaymentThatAlreadyTookMoneyIsReportedAndNotConfirmedAgain(string $fixture, array $override, Status $status): void
    {
        $result = $this->stripe([
            [self::READ, 200, $this->fixture($fixture, $override)],
        ])->charge($this->request(paymentId: self::PAYMENT));

        $this->assertSame($status, $result->status);
        $this->assertSame(self::PAYMENT, $result->paymentId);
        $this->assertNull($result->decline);
    }

    public function testAConfirmThatReceivedFundsWithoutSettlingIsHeldAsProcessingNotDeclined(): void
    {
        $result = $this->stripe([
            [self::CREATE, 200, $this->fixture('payment_intent.requires_confirmation.json')],
            [self::CONFIRM, 200, $this->fixture('payment_intent.processing.json', ['status' => 'canceled', 'amount_received' => 1000])],
        ])->charge($this->request());

        $this->assertSame(Status::Processing, $result->status);
        $this->assertNull($result->decline);
    }

    public function testACancelledPaymentIsReplacedByANewOne(): void
    {
        $this->stripe([
            ['GET /v1/payment_intents/pi_3QfZ0aLkdIwHu7ix1Cn4Lc8W', 200, $this->fixture('payment_intent.requires_confirmation.json', ['id' => 'pi_3QfZ0aLkdIwHu7ix1Cn4Lc8W', 'status' => 'canceled'])],
            [self::CREATE, 200, $this->fixture('payment_intent.requires_confirmation.json')],
            [self::CONFIRM, 200, $this->fixture('payment_intent.succeeded.json')],
        ])->charge($this->request(paymentId: 'pi_3QfZ0aLkdIwHu7ix1Cn4Lc8W'));

        $this->assertSame('2500', $this->params(1)['amount']);
    }

    /** @return iterable<string, array{int, string}> */
    public static function refusedKeys(): iterable
    {
        yield 'reused with other parameters' => [400, 'error.idempotency_error.json'];
        yield 'still in flight' => [409, 'error.idempotency_key_in_use.json'];
    }

    #[DataProvider('refusedKeys')]
    public function testARefusedKeyReadsThePaymentAndThrowsConflictWithoutResending(int $status, string $fixture): void
    {
        $stripe = $this->stripe([
            [self::CREATE, 200, $this->fixture('payment_intent.requires_confirmation.json')],
            [self::CONFIRM, $status, $this->fixture($fixture)],
            [self::READ, 200, $this->fixture('payment_intent.requires_confirmation.json')],
        ]);

        try {
            $stripe->charge($this->request());
            $this->fail('A refused key must not be reported as an outcome');
        } catch (Conflict $conflict) {
            $this->assertSame($status, $conflict->getCode());
        }
        $this->assertSame([self::CREATE, self::CONFIRM, self::READ], $this->sent(), 'Nothing is confirmed a second time');
    }

    public function testARefusedKeyOnAPaymentCancelledMeanwhileIsADecline(): void
    {
        $result = $this->stripe([
            [self::CREATE, 200, $this->fixture('payment_intent.requires_confirmation.json')],
            [self::CONFIRM, 400, $this->fixture('error.idempotency_error.json')],
            [self::READ, 200, $this->fixture('payment_intent.requires_confirmation.json', ['status' => 'canceled'])],
        ])->charge($this->request());

        $this->assertSame(Status::Declined, $result->status);
        $this->assertSame(Reason::Soft, $result->decline?->reason);
        $this->assertSame([self::CREATE, self::CONFIRM, self::READ], $this->sent());
    }

    private function request(string $paymentMethodId = self::CARD, ?string $paymentId = null, ?string $mandateId = null, bool $customerPresent = false): Request
    {
        return new Request(
            amount: 2500,
            customerId: 'cus_RYmB2Fq0xVb7Lk',
            paymentMethodId: $paymentMethodId,
            idempotencyKey: self::KEY,
            customerPresent: $customerPresent,
            paymentId: $paymentId,
            mandateId: $mandateId,
            metadata: ['invoiceId' => 'inv_6758a1f2c3d4', 'teamId' => 'team_6758a1e0b1c2', 'scheduledConfirmation' => 'true'],
            statementDescriptor: 'APPWRITE_PRO',
        );
    }

    /**
     * Answers each request with the next recorded response, after checking it is the request Stripe expects next.
     * @param list<array{string, int, string}> $exchanges method and path, HTTP status, body
     */
    private function stripe(array $exchanges): Stripe
    {
        $client = $this->createMock(ClientInterface::class);
        $client->expects($this->exactly(\count($exchanges)))->method('sendRequest')->willReturnCallback(
            function (RequestInterface $request) use (&$exchanges): ResponseInterface {
                $this->requests[] = $request;
                $exchange = \array_shift($exchanges);
                $this->assertIsArray($exchange, 'Unexpected request: ' . $request->getMethod() . ' ' . $request->getUri()->getPath());
                [$expected, $status, $body] = $exchange;
                $this->assertSame($expected, $request->getMethod() . ' ' . $request->getUri()->getPath());

                return new Response($status, body: new Stream($body))->withHeader('Content-Type', 'application/json');
            }
        );

        return new Stripe('sk_test_fake', client: $client);
    }

    /** @return list<string> */
    private function sent(): array
    {
        return \array_map(static fn (RequestInterface $request): string => $request->getMethod() . ' ' . $request->getUri()->getPath(), $this->requests);
    }

    /** @return array<array-key, mixed> */
    private function params(int $index): array
    {
        \parse_str((string) $this->requests[$index]->getBody(), $params);

        return $params;
    }

    /** @param array<string, string|int|null> $override top-level fields replaced on the recorded object */
    private function fixture(string $name, array $override = []): string
    {
        $decoded = \json_decode((string) \file_get_contents(self::FIXTURES . $name), associative: true, flags: JSON_THROW_ON_ERROR);
        $this->assertIsArray($decoded);

        return \json_encode([...$decoded, ...$override], JSON_THROW_ON_ERROR);
    }
}
