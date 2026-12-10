<?php

namespace App\Http\Middleware;

use App\Services\TorExitList;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Refuses the forms that open an account or mail somebody when the request
 * comes from a Tor exit and TorExitBlock is on: sign-up, password reset,
 * contact form, new ticket, and checkout for a visitor (`tor.exits:guests`,
 * where the account is opened in-line). Everything else stays reachable.
 *
 * The form comes back with the reason, rather than a bare 403 page, so a
 * person on Tor knows what to do.
 */
class BlockTorExits
{
    public function __construct(private readonly TorExitList $list) {}

    /**
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next, ?string $scope = null): Response
    {
        if ($scope === 'guests' && $request->user() !== null) {
            return $next($request);
        }

        if (! TorExitList::enabled() || ! $this->list->contains((string) $request->ip())) {
            return $next($request);
        }

        $message = __('messages.error.tor_refused');

        if ($request->expectsJson()) {
            return response()->json(['message' => $message], 403);
        }

        return back()
            ->withErrors(['email' => $message])
            ->withInput($request->except(['password', 'password_confirmation']));
    }
}
