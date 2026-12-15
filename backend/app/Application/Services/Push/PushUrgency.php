<?php

namespace App\Application\Services\Push;

enum PushUrgency: string
{
    case VeryLow = 'very-low';
    case Low = 'low';
    case Normal = 'normal';
    case High = 'high';
}
