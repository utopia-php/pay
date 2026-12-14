<?php

declare(strict_types=1);

namespace Utopia\Pay\Invoice;

final readonly class Transition
{
    public function __construct(
        public State $from,
        public State $to,
        public Cause $cause,
    ) {
    }
}
