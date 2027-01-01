<?php

namespace PawelJadanowski\ScrambleExtras\Tests\Fixtures\Polymorphic;

enum PaymentType: string
{
    case Card = 'card';
    case Transfer = 'transfer';
    case Unsupported = 'unsupported';
}
