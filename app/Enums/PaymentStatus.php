<?php

namespace App\Enums;

enum PaymentStatus: string
{
    case Succeeded = 'SUCCEEDED';
    case Failed = 'FAILED';
}
