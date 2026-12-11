<?php

declare(strict_types=1);

namespace Utopia\Pay\Tests\Adapter;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Utopia\Client\Exception\TimeoutException;
use Utopia\Pay\Adapter\Stripe;
use Utopia\Pay\Payment\Options;
use Utopia\Psr7\Response;
use Utopia\Psr7\Stream;

final class StripeIdempotencyTest extends TestCase
{
    private const string INTENT = '{"id":"pi_1","amount":2500,"amount_received":0,"currency":"usd","status":"requires_confirmation","payment_method":"pm_1"}';

    /** @var list<RequestInterface> */
    private array $requests = [];

    /** @return iterable<string, array{\Closure(Stripe, Options): mixed, string}> */
    public static function writes(): iterable
    {
        yield 'purchase' => [static fn (Stripe $stripe, Options $options): mixed => $stripe->purchase(2500, 'cus_1', 'pm_1', $options), '/v1/payment_intents'];
        yield 'authorize' => [static fn (Stripe $stripe, Options $options): mixed => $stripe->authorize(2500, 'cus_1', 'pm_1', $options), '/v1/payment_intents'];
        yield 'capture' => [static fn (Stripe $stripe, Options $options): mixed => $stripe->capture('pi_1', 2500, $options), '/v1/payment_intents/pi_1/capture'];
        yield 'cancel authorization' => [static fn (Stripe $stripe, Options $options): mixed => $stripe->cancelAuthorization('pi_1', $options), '/v1/payment_intents/pi_1/cancel'];
        yield 'confirm' => [static fn (Stripe $stripe, Options $options): mixed => $stripe->retryPurchase('pi_1', 'pm_1', $options), '/v1/payment_intents/pi_1/confirm'];
        yield 'update' => [static fn (Stripe $stripe, Options $options): mixed => $stripe->updatePayment('pi_1', 'pm_1', 2500, options: $options), '/v1/payment_intents/pi_1'];
    }

    /** @param \Closure(Stripe, Options): mixed $call */
    #[DataProvider('writes')]
    public function testTheCallersKeyIsTheIdempotencyKeyOfTheRequestSentToStripe(\Closure $call, string $path): void
    {
        $call($this->stripe(), new Options(offSession: true, metadata: ['invoiceId' => 'inv_1'], idempotencyKey: 'invoice:inv_1:attempt:2:method:pm_1'));

        $this->assertCount(1, $this->requests);
        $request = $this->requests[0];
        $this->assertSame('POST', $request->getMethod());
        $this->assertSame($path, $request->getUri()->getPath());
        $this->assertSame(['invoice:inv_1:attempt:2:method:pm_1'], $request->getHeader('Idempotency-Key'));
        $this->assertStringNotContainsString('attempt', (string) $request->getBody(), 'The key travels as a header, never as a form field Stripe would reject');
    }

    /** @param \Closure(Stripe, Options): mixed $call */
    #[DataProvider('writes')]
    public function testWithoutACallersKeyEachRequestGetsItsOwn(\Closure $call, string $path): void
    {
        $stripe = $this->stripe();

        $call($stripe, new Options(offSession: true));
        $call($stripe, new Options(offSession: true));

        $this->assertCount(2, $this->requests);
        $this->assertSame($path, $this->requests[1]->getUri()->getPath());
        $this->assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $this->requests[0]->getHeaderLine('Idempotency-Key'));
        $this->assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $this->requests[1]->getHeaderLine('Idempotency-Key'));
        $this->assertNotSame($this->requests[0]->getHeaderLine('Idempotency-Key'), $this->requests[1]->getHeaderLine('Idempotency-Key'));
    }

    public function testTheResendAfterATimeoutKeepsTheCallersKey(): void
    {
        $client = $this->createMock(ClientInterface::class);
        $client->expects($this->exactly(2))->method('sendRequest')->willReturnCallback(
            function (RequestInterface $request): ResponseInterface {
                $this->requests[] = $request;
                if (\count($this->requests) === 1) {
                    throw new TimeoutException($request, 'Operation timed out', \CURLE_OPERATION_TIMEDOUT);
                }

                return new Response(200, body: new Stream(self::INTENT));
            }
        );

        new Stripe('sk_test', client: $client)->retryPurchase('pi_1', 'pm_1', new Options(offSession: true, idempotencyKey: 'invoice:inv_1:attempt:2:method:pm_1'));

        $this->assertSame('invoice:inv_1:attempt:2:method:pm_1', $this->requests[0]->getHeaderLine('Idempotency-Key'));
        $this->assertSame('invoice:inv_1:attempt:2:method:pm_1', $this->requests[1]->getHeaderLine('Idempotency-Key'));
    }

    private function stripe(): Stripe
    {
        $client = $this->createStub(ClientInterface::class);
        $client->method('sendRequest')->willReturnCallback(function (RequestInterface $request): ResponseInterface {
            $this->requests[] = $request;

            return new Response(200, body: new Stream(self::INTENT));
        });

        return new Stripe('sk_test', client: $client);
    }
}
