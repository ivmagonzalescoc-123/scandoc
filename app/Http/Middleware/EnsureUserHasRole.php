<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureUserHasRole
{
    /**
     * Lets moderators and admins through, or only admins with "role:admin".
     *
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next, string $role = 'staff'): Response
    {
        $user = $request->user();

        abort_unless($role === 'admin' ? $user?->isAdmin() : $user?->isStaff(), 403, 'You don’t have access to this.');

        return $next($request);
    }
}
