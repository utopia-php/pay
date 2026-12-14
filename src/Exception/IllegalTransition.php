<?php

declare(strict_types=1);

namespace Utopia\Pay\Exception;

use Utopia\Pay\Exception;
use Utopia\Pay\Invoice\Cause;
use Utopia\Pay\Invoice\State;

class IllegalTransition extends Exception
{
    public function __construct(
        public readonly string $invoiceId,
        public readonly State $from,
        public readonly Cause $cause,
    ) {
        parent::__construct(
            message: "Invoice {$invoiceId} cannot {$cause->value} from {$from->value}",
            code: 409,
        );
    }
}
