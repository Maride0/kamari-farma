<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;

class RoleMiddleware
{
    public function handle(Request $request, Closure $next, ...$roles)
    {
        $user = $request->user();

        if (! $user) {
            return redirect()->route('login');
        }

        if (($user->status ?? 'active') !== 'active') {
            auth()->logout();
            return redirect()->route('login')->withErrors([
                'email' => 'Akun Anda tidak aktif.',
            ]);
        }

        if (! in_array($user->role, $roles, true)) {
            abort(403);
        }

        return $next($request);
    }
}
