<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class RequireActiveUser
{
    /**
     * Handle an incoming request.
     *
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        if (! $user || ! $user->is_active || ! in_array($user->role, ['admin', 'student'], true)) {
            $user?->tokens()->delete();
            abort(403, 'Tài khoản không hoạt động hoặc không có quyền truy cập.');
        }

        return $next($request);
    }
}
