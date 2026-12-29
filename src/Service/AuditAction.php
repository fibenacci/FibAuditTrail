<?php

declare(strict_types=1);

namespace Fib\AuditTrail\Service;

enum AuditAction: string
{
    case Created = 'created';
    case Updated = 'updated';
    case Deleted = 'deleted';
    case Called = 'called';
    case Login = 'login';
    case LoginFailed = 'login_failed';
}
