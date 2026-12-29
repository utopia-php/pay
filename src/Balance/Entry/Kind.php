<?php

declare(strict_types=1);

namespace Utopia\Pay\Balance\Entry;

enum Kind: string
{
    case Grant = 'grant';
    case Debit = 'debit';
    case Arrears = 'arrears';
    case Settlement = 'settlement';
    case Expiry = 'expiry';
    case Void = 'void';
    case Reinstate = 'reinstate';
    case Waive = 'waive';
}
