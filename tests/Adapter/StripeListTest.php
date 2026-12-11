<?php

declare(strict_types=1);

namespace Utopia\Pay\Tests\Adapter;

use PHPUnit\Framework\TestCase;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Utopia\Pay\Adapter\Stripe;
use Utopia\Pay\Charge\Status as ChargeStatus;
use Utopia\Pay\Exception\RateLimited;
use Utopia\Pay\Payment\Status as PaymentStatus;
use Utopia\Psr7\Response;
use Utopia\Psr7\Stream;

final class StripeListTest extends TestCase
{
    /** @var list<RequestInterface> */
    private array $requests = [];

    /** @var list<int> */
    private array $waits = [];

    /** @var list<ResponseInterface> */
    private array $responses = [];

    public function testChargesAreReadWithAGetScopedToTheWindowAndCursor(): void
    {
        $this->responses = [$this->page([$this->declinedCharge(), $this->paidCharge()], hasMore: true)];

        $page = $this->stripe()->listCharges(1_765_324_800, 1_765_411_200, startingAfter: 'ch_previous');

        $this->assertCount(1, $this->requests);
        $request = $this->requests[0];
        $this->assertSame('GET', $request->getMethod());
        $this->assertSame('/v1/charges', $request->getUri()->getPath());
        \parse_str($request->getUri()->getQuery(), $query);
        $this->assertSame(['created' => ['gte' => '1765324800', 'lt' => '1765411200'], 'limit' => '100', 'starting_after' => 'ch_previous'], $query);
        $this->assertSame('', $request->getHeaderLine('Idempotency-Key'));
        $this->assertSame('', (string) $request->getBody());

        $this->assertCount(2, $page->items);
        $declined = $page->items[0];
        $this->assertSame('ch_3Declined', $declined->id);
        $this->assertSame(ChargeStatus::Failed, $declined->status);
        $this->assertSame(2500, $declined->amount);
        $this->assertSame('usd', $declined->currency);
        $this->assertSame(1_765_330_000, $declined->created);
        $this->assertSame('pi_3Declined', $declined->paymentId);
        $this->assertSame('pm_1Card', $declined->paymentMethodId);
        $this->assertSame('card_declined', $declined->failureCode);
        $this->assertSame('blocked', $declined->outcome?->type);
        $this->assertSame('previously_declined_do_not_retry', $declined->outcome->reason);
        $this->assertSame('not_sent_to_network', $declined->outcome->networkStatus);
        $this->assertSame('do_not_try_again', $declined->outcome->adviceCode);
        $this->assertSame(['invoiceId' => 'inv_1', 'teamId' => 'team_1', 'scheduledConfirmation' => 'true'], $declined->metadata);
        $this->assertSame(ChargeStatus::Succeeded, $page->items[1]->status);
        $this->assertSame('rule_allow_offsession', $page->items[1]->outcome?->rule);
        $this->assertSame('ch_3Paid', $page->next());
    }

    public function testTheLastPageHasNoCursor(): void
    {
        $this->responses = [$this->page([$this->paidCharge()], hasMore: false)];

        $page = $this->stripe()->listCharges(0, 10);

        $this->assertNull($page->next());
        \parse_str($this->requests[0]->getUri()->getQuery(), $query);
        $this->assertArrayNotHasKey('starting_after', $query);
    }

    public function testPaymentsAreReadWithAGetAndCarryTheirCreationTime(): void
    {
        $this->responses = [$this->page([[
            'id' => 'pi_3Console',
            'object' => 'payment_intent',
            'amount' => 1500,
            'amount_received' => 0,
            'currency' => 'usd',
            'created' => 1_765_340_000,
            'status' => 'requires_action',
            'payment_method' => 'pm_1Card',
            'metadata' => ['invoiceId' => 'inv_2', 'teamId' => 'team_2'],
            'latest_charge' => null,
        ]], hasMore: false)];

        $page = $this->stripe()->listPayments(1_765_324_800, 1_765_411_200);

        $this->assertSame('GET', $this->requests[0]->getMethod());
        $this->assertSame('/v1/payment_intents', $this->requests[0]->getUri()->getPath());
        $this->assertSame(1_765_340_000, $page->items[0]->created);
        $this->assertSame(PaymentStatus::RequiresAction, $page->items[0]->status);
    }

    public function testARateLimitedReadIsSentAgainAfterAGrowingWait(): void
    {
        $this->responses = [$this->rateLimited(), $this->rateLimited(), $this->page([$this->paidCharge()], hasMore: false)];

        $page = $this->stripe()->listCharges(0, 10);

        $this->assertSame('ch_3Paid', $page->items[0]->id);
        $this->assertCount(3, $this->requests);
        $this->assertSame([1000, 2000], $this->waits);
        $this->assertSame(['GET', 'GET', 'GET'], \array_map(static fn (RequestInterface $request): string => $request->getMethod(), $this->requests));
    }

    public function testAReadStillRateLimitedAfterTheLastWaitFails(): void
    {
        $this->responses = \array_fill(0, 5, $this->rateLimited());

        $thrown = null;
        try {
            $this->stripe()->listPayments(0, 10);
        } catch (RateLimited $rateLimited) {
            $thrown = $rateLimited;
        }

        $this->assertInstanceOf(RateLimited::class, $thrown);
        $this->assertSame(429, $thrown->getCode());
        $this->assertCount(5, $this->requests);
        $this->assertSame([1000, 2000, 4000, 8000], $this->waits);
    }

    private function stripe(): Stripe
    {
        $client = $this->createStub(ClientInterface::class);
        $client->method('sendRequest')->willReturnCallback(function (RequestInterface $request): ResponseInterface {
            $this->requests[] = $request;

            return \array_shift($this->responses) ?? throw new \LogicException('No response recorded for ' . $request->getUri());
        });

        return new Stripe('rk_test', client: $client, wait: function (int $milliseconds): void {
            $this->waits[] = $milliseconds;
        });
    }

    /** @param list<array<string, mixed>> $data */
    private function page(array $data, bool $hasMore): ResponseInterface
    {
        return new Response(200, body: new Stream(\json_encode(['object' => 'list', 'data' => $data, 'has_more' => $hasMore, 'url' => '/v1/charges'], JSON_THROW_ON_ERROR)));
    }

    private function rateLimited(): ResponseInterface
    {
        return new Response(429, body: new Stream(\json_encode(['error' => ['type' => 'invalid_request_error', 'code' => 'rate_limit', 'message' => 'Too many requests hit the API too quickly.']], JSON_THROW_ON_ERROR)));
    }

    /** @return array<string, mixed> */
    private function declinedCharge(): array
    {
        return [
            'id' => 'ch_3Declined',
            'object' => 'charge',
            'amount' => 2500,
            'amount_captured' => 0,
            'amount_refunded' => 0,
            'captured' => false,
            'created' => 1_765_330_000,
            'currency' => 'usd',
            'customer' => 'cus_1',
            'failure_code' => 'card_declined',
            'failure_message' => 'Your card was declined.',
            'metadata' => ['invoiceId' => 'inv_1', 'teamId' => 'team_1', 'scheduledConfirmation' => 'true'],
            'outcome' => [
                'advice_code' => 'do_not_try_again',
                'network_advice_code' => null,
                'network_decline_code' => null,
                'network_status' => 'not_sent_to_network',
                'reason' => 'previously_declined_do_not_retry',
                'risk_level' => 'normal',
                'risk_score' => 31,
                'seller_message' => 'Stripe blocked this payment because the card was previously declined with a code that does not allow retries.',
                'type' => 'blocked',
            ],
            'paid' => false,
            'payment_intent' => 'pi_3Declined',
            'payment_method' => 'pm_1Card',
            'refunded' => false,
            'status' => 'failed',
        ];
    }

    /** @return array<string, mixed> */
    private function paidCharge(): array
    {
        return [
            'id' => 'ch_3Paid',
            'object' => 'charge',
            'amount' => 1500,
            'amount_captured' => 1500,
            'amount_refunded' => 0,
            'captured' => true,
            'created' => 1_765_329_000,
            'currency' => 'usd',
            'failure_code' => null,
            'metadata' => ['invoiceId' => 'inv_2', 'teamId' => 'team_2', 'scheduledConfirmation' => 'true'],
            'outcome' => [
                'network_status' => 'approved_by_network',
                'reason' => null,
                'risk_level' => 'normal',
                'rule' => ['id' => 'rule_allow_offsession', 'action' => 'allow', 'predicate' => ':is_off_session:'],
                'seller_message' => 'Payment complete.',
                'type' => 'authorized',
            ],
            'paid' => true,
            'payment_intent' => ['id' => 'pi_3Paid', 'object' => 'payment_intent'],
            'payment_method' => 'pm_2Card',
            'status' => 'succeeded',
        ];
    }
}
