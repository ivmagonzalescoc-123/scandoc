<?php

namespace App\Http\Middleware;

use App\Support\Visitor;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

class LogStaffActions
{
    /**
     * Records who changed what, including refused attempts. Never what was sent
     * or returned: that can hold passwords and voucher codes.
     *
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        if (! $request->isMethodSafe()) {
            Log::notice('Staff action', [
                'staff_id' => $request->user()?->id,
                'action' => $request->method().' '.$request->path(),
                'status' => $response->getStatusCode(),
                'ip' => Visitor::ip($request),
            ]);
        }

        return $response;
    }
}
