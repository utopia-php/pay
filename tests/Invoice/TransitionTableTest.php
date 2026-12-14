<?php

declare(strict_types=1);

namespace Utopia\Pay\Tests\Invoice;

use PHPUnit\Framework\TestCase;
use Utopia\Pay\Exception\IllegalTransition;
use Utopia\Pay\Invoice;
use Utopia\Pay\Invoice\Cause;
use Utopia\Pay\Invoice\State;
use Utopia\Pay\Invoice\Transition;

final class TransitionTableTest extends TestCase
{
    /**
     * Every status change cloud writes today, as from, cause, to.
     *
     * @return list<array{State, Cause, State}>
     */
    private function allowed(): array
    {
        return [
            [State::Pending, Cause::Finalize, State::Due],
            [State::Trial, Cause::Finalize, State::Due],

            [State::Pending, Cause::Charge, State::Processing],
            [State::Trial, Cause::Charge, State::Processing],
            [State::Due, Cause::Charge, State::Processing],
            [State::RequiresAuthentication, Cause::Charge, State::Processing],
            [State::Failed, Cause::Charge, State::Processing],

            [State::Pending, Cause::Succeed, State::Succeeded],
            [State::Trial, Cause::Succeed, State::Succeeded],
            [State::Due, Cause::Succeed, State::Succeeded],
            [State::Processing, Cause::Succeed, State::Succeeded],
            [State::RequiresAuthentication, Cause::Succeed, State::Succeeded],
            [State::Failed, Cause::Succeed, State::Succeeded],

            [State::Pending, Cause::Fail, State::Failed],
            [State::Trial, Cause::Fail, State::Failed],
            [State::Due, Cause::Fail, State::Failed],
            [State::Processing, Cause::Fail, State::Failed],
            [State::RequiresAuthentication, Cause::Fail, State::Failed],
            [State::Failed, Cause::Fail, State::Failed],

            [State::Pending, Cause::RequireAuthentication, State::RequiresAuthentication],
            [State::Trial, Cause::RequireAuthentication, State::RequiresAuthentication],
            [State::Due, Cause::RequireAuthentication, State::RequiresAuthentication],
            [State::Processing, Cause::RequireAuthentication, State::RequiresAuthentication],
            [State::RequiresAuthentication, Cause::RequireAuthentication, State::RequiresAuthentication],
            [State::Failed, Cause::RequireAuthentication, State::RequiresAuthentication],

            [State::Pending, Cause::Waive, State::Succeeded],
            [State::Trial, Cause::Waive, State::Succeeded],
            [State::Due, Cause::Waive, State::Succeeded],
            [State::RequiresAuthentication, Cause::Waive, State::Succeeded],
            [State::Failed, Cause::Waive, State::Succeeded],

            [State::Pending, Cause::Cancel, State::Cancelled],
            [State::Trial, Cause::Cancel, State::Cancelled],
            [State::Due, Cause::Cancel, State::Cancelled],
            [State::RequiresAuthentication, Cause::Cancel, State::Cancelled],
            [State::Failed, Cause::Cancel, State::Cancelled],

            [State::Pending, Cause::Abandon, State::Abandoned],
            [State::Due, Cause::Abandon, State::Abandoned],
            [State::Failed, Cause::Abandon, State::Abandoned],

            [State::Succeeded, Cause::Dispute, State::Disputed],

            [State::Succeeded, Cause::Refund, State::Refunded],

            [State::Pending, Cause::Reopen, State::Pending],
            [State::RequiresAuthentication, Cause::Reopen, State::Pending],
            [State::Failed, Cause::Reopen, State::Pending],
        ];
    }

    public function testEveryStateAndCauseIsAllowedAsListedOrRefused(): void
    {
        $allowed = [];
        foreach ($this->allowed() as [$from, $cause, $to]) {
            $allowed[$from->value][$cause->value] = $to;
        }

        foreach (State::cases() as $from) {
            foreach (Cause::cases() as $cause) {
                $invoice = new Invoice('invoice_1', $from);
                $to = $allowed[$from->value][$cause->value] ?? null;

                if ($to === null) {
                    try {
                        $invoice->apply($cause);
                        $this->fail("{$cause->value} from {$from->value} was not refused.");
                    } catch (IllegalTransition $illegalTransition) {
                        $this->assertSame($from, $illegalTransition->from);
                        $this->assertSame($cause, $illegalTransition->cause);
                    }

                    $this->assertSame($from, $invoice->state, "A refused {$cause->value} moved {$from->value}.");
                    continue;
                }

                $this->assertEquals(new Transition($from, $to, $cause), $invoice->apply($cause), "{$cause->value} from {$from->value}");
                $this->assertSame($to, $invoice->state);
            }
        }
    }

    public function testEveryPairOfStatesIsAllowedAsListedOrRefused(): void
    {
        $listed = [];
        foreach ($this->allowed() as [$from, , $to]) {
            $listed[$from->value][$to->value] = true;
        }

        foreach (State::cases() as $from) {
            foreach (State::cases() as $to) {
                $reachable = \array_filter(Cause::cases(), static function (Cause $cause) use ($from, $to): bool {
                    try {
                        return new Invoice('invoice_1', $from)->apply($cause)->to === $to;
                    } catch (IllegalTransition) {
                        return false;
                    }
                });

                $this->assertSame(isset($listed[$from->value][$to->value]), $reachable !== [], "{$from->value} to {$to->value}");
            }
        }
    }

    public function testNothingLeavesAFinalStateButAChargebackOrRefundOfAPaidInvoice(): void
    {
        foreach ([State::Succeeded, State::Cancelled, State::Abandoned, State::Refunded] as $from) {
            foreach (Cause::cases() as $cause) {
                try {
                    $transition = new Invoice('invoice_1', $from)->apply($cause);
                } catch (IllegalTransition) {
                    continue;
                }

                $this->assertSame(State::Succeeded, $from, "{$cause->value} left final {$from->value}.");
                $this->assertContains($transition->to, [State::Disputed, State::Refunded]);
            }
        }
    }
}
