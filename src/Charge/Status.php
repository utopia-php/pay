<?php

declare(strict_types=1);

namespace Utopia\Pay\Charge;

enum Status: string
{
    case Succeeded = 'succeeded';
    case Pending = 'pending';
    case Failed = 'failed';
}
