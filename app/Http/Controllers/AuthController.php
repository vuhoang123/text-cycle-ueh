<?php

namespace App\Http\Controllers;

use App\Http\Resources\UserResource;
use Illuminate\Contracts\View\View;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;

class AuthController extends Controller
{
    public function create(): View
    {
        return view('auth.login');
    }

    public function store(Request $request): RedirectResponse|UserResource
    {
        $input = $request->validate([
            'email' => ['required', 'email:rfc', 'max:254'],
            'password' => ['required', 'string', 'max:255'],
        ]);
        $email = mb_strtolower(trim($input['email']));
        $key = 'admin-login:'.hash('sha256', $email.'|'.$request->ip());
        if (RateLimiter::tooManyAttempts($key, 5)) {
            throw ValidationException::withMessages(['email' => 'Đăng nhập sai quá nhiều lần. Vui lòng thử lại sau 60 giây.'])->status(429);
        }
        if (! Auth::attempt(['email' => $email, 'password' => $input['password'], 'role' => 'admin', 'is_active' => true])) {
            RateLimiter::hit($key, 60);

            throw ValidationException::withMessages(['email' => 'Email hoặc mật khẩu không đúng, hoặc tài khoản không có quyền truy cập.']);
        }
        RateLimiter::clear($key);
        $request->session()->regenerate();
        $request->session()->forget('otp');

        if ($request->expectsJson()) {
            return new UserResource($request->user());
        }

        return redirect()->intended(route('admin.books'));
    }

    public function show(Request $request): UserResource
    {
        abort_unless($request->user()->is_active && in_array($request->user()->role, ['admin', 'student'], true), 403);

        return new UserResource($request->user());
    }

    public function destroy(Request $request): RedirectResponse|JsonResponse
    {
        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return $request->expectsJson() ? response()->json(null, 204) : redirect()->route('login');
    }
}
