<?php

namespace App\Http\Middleware;

use App\Enums\ActivityType;
use App\Models\Block;
use App\Support\AccountMonitor;
use App\Support\Visitor;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class RefuseBlocked
{
    public function __construct(private readonly AccountMonitor $monitor) {}

    /**
     * Keeps blocked phones and addresses out. A blocked phone is also logged
     * out, which the app does on a 401; a blocked address is not, because
     * others can share it. Staff stay in, so nobody locks out who can undo it.
     *
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($user?->isStaff()) {
            return $next($request);
        }

        $block = Block::for(Visitor::from($request));

        if ($block === null) {
            return $next($request);
        }

        $this->monitor->alert(ActivityType::Blocked, $request, $user);

        if ($block->type === Block::DEVICE) {
            $user?->currentAccessToken()->delete();
            abort($user === null ? 403 : 401, 'This phone can’t use ScanDoc accounts. If this is a mistake, contact the developer.');
        }

        abort(403, 'ScanDoc accounts can’t be used from this network. Try another one, or contact the developer.');
    }
}
