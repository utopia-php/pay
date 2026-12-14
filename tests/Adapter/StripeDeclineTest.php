<?php

declare(strict_types=1);

namespace Utopia\Pay\Tests\Adapter;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\ResponseInterface;
use Utopia\Pay\Adapter\Stripe;
use Utopia\Pay\Charge;
use Utopia\Pay\Decline\Reason;
use Utopia\Pay\Exception;
use Utopia\Pay\PaymentError;
use Utopia\Psr7\Response;
use Utopia\Psr7\Stream;

/** Decline classes from recorded Stripe responses: the confirm call's 402 error and the charge behind it. */
final class StripeDeclineTest extends TestCase
{
    private const string FIXTURES = __DIR__ . '/../Fixtures/Stripe/';

    /** @return iterable<string, array{string}> */
    public static function hardDeclineCodes(): iterable
    {
        foreach (['fraudulent', 'stolen_card', 'lost_card', 'pickup_card', 'restricted_card', 'security_violation', 'revocation_of_authorization', 'revocation_of_all_authorizations', 'stop_payment_order', 'incorrect_number', 'invalid_account', 'expired_card', 'incorrect_cvc', 'card_not_supported'] as $code) {
            yield $code => [$code];
        }
    }

    #[DataProvider('hardDeclineCodes')]
    public function testHardDeclineCodeIsHard(string $code): void
    {
        $decline = $this->stripe()->decline($this->error('error.card_declined.json', ['decline_code' => $code]));

        $this->assertSame(Reason::Hard, $decline->reason);
        $this->assertSame($code, $decline->code);
        // Stripe nulls the payment's own method after a decline; the card that declined is on the error.
        $this->assertSame('pm_1QfRjxLkdIwHu7ixq5Rk2N8v', $decline->paymentMethodId);
    }

    /** @return iterable<string, array{string}> */
    public static function hardAdviceCodes(): iterable
    {
        yield 'do_not_try_again' => ['do_not_try_again'];
        yield 'confirm_card_data' => ['confirm_card_data'];
    }

    #[DataProvider('hardAdviceCodes')]
    public function testHardAdviceCodeIsHardWhateverTheDeclineCode(string $advice): void
    {
        $decline = $this->stripe()->decline($this->error('error.card_declined.json', ['advice_code' => $advice]));

        $this->assertSame(Reason::Hard, $decline->reason);
        $this->assertSame('generic_decline', $decline->code);
        $this->assertSame($advice, $decline->adviceCode);
    }

    public function testRadarBlockLooksSoftOnThePaymentAlone(): void
    {
        $decline = $this->stripe()->decline($this->error('error.card_declined.json'));

        $this->assertSame(Reason::Soft, $decline->reason);
        $this->assertSame('generic_decline', $decline->code);
        $this->assertNull($decline->outcome);
    }

    /** @return iterable<string, array{string, string}> */
    public static function blockedCharges(): iterable
    {
        yield 'Radar highest risk level' => ['charge.blocked.highest_risk_level.json', 'highest_risk_level'];
        yield 'Radar rule' => ['charge.blocked.rule.json', 'rule'];
        yield 'previously declined, do not retry' => ['charge.blocked.previously_declined_do_not_retry.json', 'previously_declined_do_not_retry'];
    }

    #[DataProvider('blockedCharges')]
    public function testChargeBlockedByStripeIsFraud(string $fixture, string $outcomeReason): void
    {
        $stripe = $this->stripe($this->chargePage($fixture));
        $charge = $stripe->listCharges(1_765_000_000, 1_766_000_000)->items[0];

        $withError = $stripe->decline($this->error('error.card_declined.json'), $charge);
        $alone = $stripe->decline(charge: $charge);

        foreach ([$withError, $alone] as $decline) {
            $this->assertSame(Reason::Fraud, $decline->reason);
            $this->assertSame($outcomeReason, $decline->outcome?->reason);
            $this->assertSame('blocked', $decline->outcome->type);
            $this->assertSame('pm_1QfRjxLkdIwHu7ixq5Rk2N8v', $decline->paymentMethodId);
        }
        $this->assertSame('generic_decline', $withError->code);
        $this->assertSame($outcomeReason, $alone->code);
    }

    public function testRadarRuleKeepsTheRule(): void
    {
        $stripe = $this->stripe($this->chargePage('charge.blocked.rule.json'));

        $decline = $stripe->decline(charge: $stripe->listCharges(1_765_000_000, 1_766_000_000)->items[0]);

        $this->assertSame('rule_1QaB2cLkdIwHu7ixBlockCvcFail', $decline->outcome?->rule);
    }

    /** @return iterable<string, array{string, Reason, string, ?string}> */
    public static function issuerDeclinedCharges(): iterable
    {
        yield 'expired card' => ['charge.issuer_declined.expired_card.json', Reason::Hard, 'expired_card', null];
        yield 'insufficient funds' => ['charge.issuer_declined.insufficient_funds.json', Reason::Soft, 'insufficient_funds', 'try_again_later'];
    }

    #[DataProvider('issuerDeclinedCharges')]
    public function testIssuerDeclineOnTheChargeUsesItsDeclineCode(string $fixture, Reason $reason, string $code, ?string $advice): void
    {
        $stripe = $this->stripe($this->chargePage($fixture));

        $decline = $stripe->decline(charge: $stripe->listCharges(1_765_000_000, 1_766_000_000)->items[0]);

        $this->assertSame($reason, $decline->reason);
        $this->assertSame($code, $decline->code);
        $this->assertSame($advice, $decline->adviceCode);
        $this->assertSame('issuer_declined', $decline->outcome?->type);
    }

    public function testSoftIssuerDeclineIsSoft(): void
    {
        $decline = $this->stripe()->decline($this->error('error.card_declined.json', ['decline_code' => 'insufficient_funds', 'message' => 'Your card has insufficient funds.']));

        $this->assertSame(Reason::Soft, $decline->reason);
        $this->assertSame('insufficient_funds', $decline->code);
        $this->assertSame('Your card has insufficient funds.', $decline->message);
    }

    public function testOffSessionAuthenticationIsAuthentication(): void
    {
        $decline = $this->stripe()->decline($this->error('error.authentication_required.json'));

        $this->assertSame(Reason::Authentication, $decline->reason);
        $this->assertSame(Exception::AUTHENTICATION_REQUIRED, $decline->code);
        $this->assertSame('pm_1QfWiyLkdIwHu7ixW3sDq6Hk', $decline->paymentMethodId);
    }

    public function testHardAdviceOutranksAuthentication(): void
    {
        $decline = $this->stripe()->decline($this->error('error.authentication_required.json', ['advice_code' => 'do_not_try_again']));

        $this->assertSame(Reason::Hard, $decline->reason);
    }

    private function stripe(?ResponseInterface $response = null): Stripe
    {
        $client = $this->createStub(ClientInterface::class);
        if ($response instanceof ResponseInterface) {
            $client->method('sendRequest')->willReturn($response);
        }

        return new Stripe('sk_test_probe', client: $client);
    }

    /**
     * The error a declined confirm call raises, read by the adapter as it reads any 402.
     * @param array<string, string> $override fields replaced on the recorded error
     */
    private function error(string $fixture, array $override = []): PaymentError
    {
        $body = $this->fixture($fixture);
        $this->assertIsArray($body['error']);
        $body['error'] = [...$body['error'], ...$override];

        $client = $this->createStub(ClientInterface::class);
        $client->method('sendRequest')->willReturn(new Response(402, body: new Stream(\json_encode($body, JSON_THROW_ON_ERROR))));
        try {
            new Stripe('sk_test_probe', client: $client)->retryPurchase('pi_3QfWe5LkdIwHu7ix3Ns8Tq1V');
        } catch (Exception $exception) {
            $this->assertInstanceOf(PaymentError::class, $exception->error);

            return $exception->error;
        }

        $this->fail('A 402 must raise a Pay exception');
    }

    private function chargePage(string $fixture): ResponseInterface
    {
        return new Response(200, body: new Stream(\json_encode(['object' => 'list', 'data' => [$this->fixture($fixture)], 'has_more' => false, 'url' => '/v1/charges'], JSON_THROW_ON_ERROR)));
    }

    /** @return array<array-key, mixed> */
    private function fixture(string $name): array
    {
        $decoded = \json_decode((string) \file_get_contents(self::FIXTURES . $name), associative: true, flags: JSON_THROW_ON_ERROR);
        $this->assertIsArray($decoded);

        return $decoded;
    }
}
