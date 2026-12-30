<?php

namespace App\Mcp\OAuth;

use App\Mcp\Access;
use Illuminate\Http\Request;
use Laravel\Passport\Bridge\Scope;
use Laravel\Passport\Http\Controllers\ApproveAuthorizationController as PassportApproveAuthorizationController;
use League\OAuth2\Server\Entities\ScopeEntityInterface;
use League\OAuth2\Server\RequestTypes\AuthorizationRequestInterface;

/**
 * الكتابة باختيار الموظف وحده في صفحة الموافقة، لا بما يطلبه البرنامج لنفسه.
 */
class ApproveAuthorizationController extends PassportApproveAuthorizationController
{
    protected function getAuthRequestFromSession(Request $request): AuthorizationRequestInterface
    {
        $authRequest = parent::getAuthRequestFromSession($request);
        $scopes = array_filter($authRequest->getScopes(), fn(ScopeEntityInterface $scope) => $scope->getIdentifier() !== Access::WRITE_SCOPE);

        if ($request->input('access') === 'write' && $request->user()->can(Access::WRITE)) {
            $scopes[] = new Scope(Access::WRITE_SCOPE);
        }

        $authRequest->setScopes(array_values($scopes));

        return $authRequest;
    }
}
