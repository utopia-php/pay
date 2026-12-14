<?php

declare(strict_types=1);

namespace Utopia\Pay;

use Utopia\Pay\Exception\IllegalTransition;
use Utopia\Pay\Invoice\Cause;
use Utopia\Pay\Invoice\State;
use Utopia\Pay\Invoice\Transition;

final class Invoice
{
    public function __construct(
        public readonly string $id,
        public private(set) State $state,
    ) {
    }

    /** @throws IllegalTransition when the cause is not allowed from the current state; the state is left unchanged */
    public function apply(Cause $cause): Transition
    {
        [$from, $to] = match ($cause) {
            Cause::Finalize => [[State::Pending, State::Trial], State::Due],
            Cause::Charge => [[State::Pending, State::Trial, State::Due, State::RequiresAuthentication, State::Failed], State::Processing],
            Cause::Succeed => [[State::Pending, State::Trial, State::Due, State::Processing, State::RequiresAuthentication, State::Failed], State::Succeeded],
            Cause::Fail => [[State::Pending, State::Trial, State::Due, State::Processing, State::RequiresAuthentication, State::Failed], State::Failed],
            Cause::RequireAuthentication => [[State::Pending, State::Trial, State::Due, State::Processing, State::RequiresAuthentication, State::Failed], State::RequiresAuthentication],
            Cause::Waive => [[State::Pending, State::Trial, State::Due, State::RequiresAuthentication, State::Failed], State::Succeeded],
            Cause::Cancel => [[State::Pending, State::Trial, State::Due, State::RequiresAuthentication, State::Failed], State::Cancelled],
            Cause::Abandon => [[State::Pending, State::Due, State::Failed], State::Abandoned],
            Cause::Dispute => [[State::Succeeded], State::Disputed],
            Cause::Refund => [[State::Succeeded], State::Refunded],
            Cause::Reopen => [[State::Pending, State::RequiresAuthentication, State::Failed], State::Pending],
        };

        if (!\in_array($this->state, $from, strict: true)) {
            throw new IllegalTransition($this->id, $this->state, $cause);
        }

        $transition = new Transition($this->state, $to, $cause);
        $this->state = $to;

        return $transition;
    }
}
