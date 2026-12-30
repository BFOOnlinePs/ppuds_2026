<?php

namespace App\Mcp\OAuth;

use Laravel\Passport\Http\Controllers\AuthorizationController as PassportAuthorizationController;
use League\OAuth2\Server\RequestTypes\AuthorizationRequestInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * صفحة الموافقة تظهر عند كل ربط: فيها يختار الموظف «قراءة فقط» أو «قراءة وكتابة».
 */
class AuthorizationController extends PassportAuthorizationController
{
    protected function canReuseConsent(ServerRequestInterface $psrRequest, AuthorizationRequestInterface $authRequest): bool
    {
        return false;
    }
}
