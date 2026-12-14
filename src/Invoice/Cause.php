<?php

declare(strict_types=1);

namespace Utopia\Pay\Invoice;

enum Cause: string
{
    case Finalize = 'finalize';
    case Charge = 'charge';
    case Succeed = 'succeed';
    case Fail = 'fail';
    case RequireAuthentication = 'require_authentication';
    case Waive = 'waive';
    case Cancel = 'cancel';
    case Abandon = 'abandon';
    case Dispute = 'dispute';
    case Refund = 'refund';
    case Reopen = 'reopen';
}
