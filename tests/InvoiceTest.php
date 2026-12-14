<?php

declare(strict_types=1);

namespace Utopia\Pay\Tests;

use PHPUnit\Framework\TestCase;
use Utopia\Pay\Exception\IllegalTransition;
use Utopia\Pay\Invoice;
use Utopia\Pay\Invoice\Cause;
use Utopia\Pay\Invoice\State;
use Utopia\Pay\Invoice\Transition;

final class InvoiceTest extends TestCase
{
    public function testSoftDeclinesThenSuccess(): void
    {
        $invoice = new Invoice('invoice_1', State::Pending);

        $transitions = $this->applyAll($invoice, Cause::Finalize, Cause::Fail, Cause::Fail, Cause::Succeed);

        $this->assertEquals([
            new Transition(State::Pending, State::Due, Cause::Finalize),
            new Transition(State::Due, State::Failed, Cause::Fail),
            new Transition(State::Failed, State::Failed, Cause::Fail),
            new Transition(State::Failed, State::Succeeded, Cause::Succeed),
        ], $transitions);
        $this->assertSame(State::Succeeded, $invoice->state);
        $this->assertRefused($invoice, Cause::Fail);
    }

    public function testAuthenticationThenProcessingThenSuccess(): void
    {
        $invoice = new Invoice('invoice_1', State::Due);

        $transitions = $this->applyAll($invoice, Cause::RequireAuthentication, Cause::RequireAuthentication, Cause::Charge, Cause::Succeed);

        $this->assertEquals([
            new Transition(State::Due, State::RequiresAuthentication, Cause::RequireAuthentication),
            new Transition(State::RequiresAuthentication, State::RequiresAuthentication, Cause::RequireAuthentication),
            new Transition(State::RequiresAuthentication, State::Processing, Cause::Charge),
            new Transition(State::Processing, State::Succeeded, Cause::Succeed),
        ], $transitions);
        $this->assertSame(State::Succeeded, $invoice->state);
    }

    public function testAbandonedAuthenticationIsCancelledAndALateSuccessIsRefused(): void
    {
        $invoice = new Invoice('invoice_1', State::Pending);

        $transitions = $this->applyAll($invoice, Cause::RequireAuthentication, Cause::Cancel);

        $this->assertEquals([
            new Transition(State::Pending, State::RequiresAuthentication, Cause::RequireAuthentication),
            new Transition(State::RequiresAuthentication, State::Cancelled, Cause::Cancel),
        ], $transitions);
        $this->assertSame(State::Cancelled, $invoice->state);
        $this->assertRefused($invoice, Cause::Succeed);
        $this->assertRefused($invoice, Cause::Reopen);
    }

    public function testPastDueDraftFailsUntilTheOrganizationIsBlockedAndWrittenOff(): void
    {
        $invoice = new Invoice('invoice_1', State::Pending);

        $transitions = $this->applyAll($invoice, Cause::Fail, Cause::Fail, Cause::Fail, Cause::Abandon);

        $this->assertEquals([
            new Transition(State::Pending, State::Failed, Cause::Fail),
            new Transition(State::Failed, State::Failed, Cause::Fail),
            new Transition(State::Failed, State::Failed, Cause::Fail),
            new Transition(State::Failed, State::Abandoned, Cause::Abandon),
        ], $transitions);
        $this->assertSame(State::Abandoned, $invoice->state);
        $this->assertRefused($invoice, Cause::Charge);
        $this->assertRefused($invoice, Cause::Succeed);
    }

    public function testInFlightChargeIsNotWrittenOffUntilItFails(): void
    {
        $invoice = new Invoice('invoice_1', State::Processing);

        $this->assertRefused($invoice, Cause::Abandon);
        $this->assertRefused($invoice, Cause::Cancel);

        $transitions = $this->applyAll($invoice, Cause::Fail, Cause::Abandon);

        $this->assertEquals([
            new Transition(State::Processing, State::Failed, Cause::Fail),
            new Transition(State::Failed, State::Abandoned, Cause::Abandon),
        ], $transitions);
        $this->assertSame(State::Abandoned, $invoice->state);
    }

    public function testPaidThenRefunded(): void
    {
        $invoice = new Invoice('invoice_1', State::Due);

        $transitions = $this->applyAll($invoice, Cause::Charge, Cause::Succeed, Cause::Refund);

        $this->assertEquals([
            new Transition(State::Due, State::Processing, Cause::Charge),
            new Transition(State::Processing, State::Succeeded, Cause::Succeed),
            new Transition(State::Succeeded, State::Refunded, Cause::Refund),
        ], $transitions);
        $this->assertSame(State::Refunded, $invoice->state);
        $this->assertRefused($invoice, Cause::Dispute);
        $this->assertRefused($invoice, Cause::Refund);
    }

    public function testPaidThenDisputed(): void
    {
        $invoice = new Invoice('invoice_1', State::Succeeded);

        $this->assertEquals(new Transition(State::Succeeded, State::Disputed, Cause::Dispute), $invoice->apply(Cause::Dispute));
        $this->assertSame(State::Disputed, $invoice->state);
        $this->assertRefused($invoice, Cause::Refund);
        $this->assertRefused($invoice, Cause::Succeed);
    }

    public function testDraftCancelledOnAPlanChangeStaysCancelled(): void
    {
        $invoice = new Invoice('invoice_1', State::Trial);

        $this->assertEquals(new Transition(State::Trial, State::Cancelled, Cause::Cancel), $invoice->apply(Cause::Cancel));
        $this->assertSame(State::Cancelled, $invoice->state);
        $this->assertRefused($invoice, Cause::Finalize);
        $this->assertRefused($invoice, Cause::Reopen);
        $this->assertRefused($invoice, Cause::Cancel);
    }

    public function testDraftWithNothingToChargeIsWaived(): void
    {
        $invoice = new Invoice('invoice_1', State::Trial);

        $this->assertEquals(new Transition(State::Trial, State::Succeeded, Cause::Waive), $invoice->apply(Cause::Waive));
        $this->assertSame(State::Succeeded, $invoice->state);
        $this->assertRefused($invoice, Cause::Waive);
    }

    public function testFailedPurchaseReopensAsADraftAndIsChargedAgain(): void
    {
        $invoice = new Invoice('invoice_1', State::Pending);

        $transitions = $this->applyAll($invoice, Cause::Fail, Cause::Reopen, Cause::Charge, Cause::Succeed);

        $this->assertEquals([
            new Transition(State::Pending, State::Failed, Cause::Fail),
            new Transition(State::Failed, State::Pending, Cause::Reopen),
            new Transition(State::Pending, State::Processing, Cause::Charge),
            new Transition(State::Processing, State::Succeeded, Cause::Succeed),
        ], $transitions);
        $this->assertSame(State::Succeeded, $invoice->state);
    }

    public function testRefusalNamesTheInvoiceStateAndCause(): void
    {
        $invoice = new Invoice('invoice_1', State::Refunded);

        try {
            $invoice->apply(Cause::Succeed);
            $this->fail('A refunded invoice accepted a success.');
        } catch (IllegalTransition $illegalTransition) {
            $this->assertSame('invoice_1', $illegalTransition->invoiceId);
            $this->assertSame(State::Refunded, $illegalTransition->from);
            $this->assertSame(Cause::Succeed, $illegalTransition->cause);
            $this->assertSame(409, $illegalTransition->getCode());
        }

        $this->assertSame(State::Refunded, $invoice->state);
    }

    /** @return list<Transition> */
    private function applyAll(Invoice $invoice, Cause ...$causes): array
    {
        return \array_map($invoice->apply(...), \array_values($causes));
    }

    private function assertRefused(Invoice $invoice, Cause $cause): void
    {
        $before = $invoice->state;
        try {
            $invoice->apply($cause);
            $this->fail("Invoice in {$before->value} accepted {$cause->value}.");
        } catch (IllegalTransition) {
        }

        $this->assertSame($before, $invoice->state);
    }
}
