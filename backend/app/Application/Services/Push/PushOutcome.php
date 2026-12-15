<?php

namespace App\Application\Services\Push;

enum PushOutcome: string
{
    case Sent = 'sent';
    case Expired = 'expired';
    case Retry = 'retry';
    case Failed = 'failed';
    case AuthError = 'auth_error';
    case NotConfigured = 'not_configured';
}
