<?php

namespace App\Enums;

enum SeatStatusEnum: string
{
    case Available = 'AVAILABLE';
    case Locked = 'LOCKED';
    case Booked = 'BOOKED';
    case Unavailable = 'UNAVAILABLE';
}
