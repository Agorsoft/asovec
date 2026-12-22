<?php

namespace App\Http\Middleware;

use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class AuthorizeDocumentAccess
{
    public function handle(Request $request, Closure $next, string $permission = 'print'): Response
    {
        $user = $request->user();

        abort_unless($user instanceof User && $user->isAssociationUser(), 403);

        abort_unless(match ($permission) {
            'print' => true,
            'administrator' => $user->isAdministrator(),
            default => $user->hasPermission($permission),
        }, 403);

        return $next($request);
    }
}
