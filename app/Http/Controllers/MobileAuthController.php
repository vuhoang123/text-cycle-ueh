<?php

namespace App\Http\Controllers;

use App\Http\Resources\UserResource;
use App\Mail\LoginCode;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\PersonalAccessToken;
use Throwable;

class MobileAuthController extends Controller
{
    public function identify(Request $request): JsonResponse
    {
        $input = $request->validate(['email' => 'required|email:rfc|max:254']);
        $user = User::where('email', mb_strtolower(trim($input['email'])))->where('is_active', true)->whereIn('role', ['admin', 'student'])->first();
        if (! $user) {
            throw ValidationException::withMessages(['email' => 'Email chưa có quyền đăng nhập hoặc tài khoản đã ngừng hoạt động.']);
        }
        if ($user->role === 'student') {
            return $this->send($request);
        }

        return response()->json(['data' => ['role' => 'admin']]);
    }

    public function send(Request $request): JsonResponse
    {
        $input = $request->validate(['email' => 'required|email:rfc|max:254']);
        $email = mb_strtolower(trim($input['email']));
        $key = 'mobile-otp:'.hash('sha256', $email);
        if (RateLimiter::tooManyAttempts($key, 1)) {
            throw ValidationException::withMessages(['email' => 'Vui lòng đợi 60 giây trước khi gửi lại mã.'])->status(429);
        }
        RateLimiter::hit($key, 60);
        $challenge = Str::random(48);
        $localOtp = app()->environment('local');
        $user = User::where('email', $email)->where('role', 'student')->where('is_active', true)->first();
        if ($user) {
            // ponytail: fixed OTP only for local phone tests; other environments use random OTP and email.
            $code = $localOtp ? '123456' : (string) random_int(100000, 999999);
            $hash = Hash::make($code);
            DB::table('login_codes')->updateOrInsert(['user_id' => $user->id], [
                'code_hash' => $hash, 'challenge_hash' => hash('sha256', $challenge),
                'attempts' => 0, 'expires_at' => now()->addMinutes(5), 'consumed_at' => null,
            ]);
            try {
                if ($localOtp) {
                    // Mail::to($email)->send(new LoginCode($code));
                } else {
                    Mail::to($email)->send(new LoginCode($code));
                }
            } catch (Throwable $error) {
                DB::table('login_codes')->where('user_id', $user->id)->where('code_hash', $hash)->delete();
                report($error);
            }
        }

        return response()->json([
            'data' => ['role' => 'student'],
            'message' => $localOtp
                ? 'Chế độ local: dùng OTP 123456 cho tài khoản sinh viên đang hoạt động. Không gửi email.'
                : 'Nếu email thuộc tài khoản sinh viên đang hoạt động, mã đăng nhập đã được gửi.',
            'challenge' => $challenge,
        ]);
    }

    public function verify(Request $request): JsonResponse
    {
        $input = $request->validate([
            'email' => 'required|email:rfc|max:254', 'code' => ['required', 'regex:/^[0-9]{6}$/'],
            'challenge' => 'required|string|size:48',
        ]);
        $user = DB::transaction(function () use ($input): ?User {
            $user = User::where('email', mb_strtolower(trim($input['email'])))->where('role', 'student')->where('is_active', true)->first();
            $otp = $user ? DB::table('login_codes')->where('user_id', $user->id)->lockForUpdate()->first() : null;
            if (! $otp || $otp->consumed_at || $otp->attempts >= 5 || now()->gte($otp->expires_at)
                || ! hash_equals($otp->challenge_hash, hash('sha256', $input['challenge']))) {
                return null;
            }
            DB::table('login_codes')->where('user_id', $user->id)->increment('attempts');
            if (! Hash::check($input['code'], $otp->code_hash)) {
                return null;
            }
            DB::table('login_codes')->where('user_id', $user->id)->update(['consumed_at' => now()]);
            $user->forceFill(['email_verified_at' => $user->email_verified_at ?? now()])->save();

            return $user;
        }, 3);
        if (! $user) {
            throw ValidationException::withMessages(['code' => 'Mã không hợp lệ, hết hạn hoặc đã dùng. Hãy yêu cầu mã mới.']);
        }

        return $this->token($user);
    }

    public function admin(Request $request): JsonResponse
    {
        $input = $request->validate(['email' => 'required|email:rfc|max:254', 'password' => 'required|string|max:255']);
        $input['email'] = mb_strtolower(trim($input['email']));
        $key = 'mobile-admin:'.hash('sha256', $input['email'].'|'.$request->ip());
        if (RateLimiter::tooManyAttempts($key, 5)) {
            throw ValidationException::withMessages(['email' => 'Thử sai quá nhiều lần. Vui lòng đợi 60 giây.'])->status(429);
        }
        if (! Auth::guard('web')->once($input + ['role' => 'admin', 'is_active' => true])) {
            RateLimiter::hit($key, 60);
            throw ValidationException::withMessages(['email' => 'Email hoặc mật khẩu không đúng, hoặc tài khoản không có quyền truy cập.']);
        }
        RateLimiter::clear($key);

        return $this->token(Auth::guard('web')->user());
    }

    private function token(User $user): JsonResponse
    {
        return response()->json(['data' => [
            'token' => $user->createToken('mobile', ['mobile'], now()->addDays(30))->plainTextToken,
            'user' => new UserResource($user),
        ]]);
    }

    public function me(Request $request): UserResource
    {
        return new UserResource($request->user());
    }

    public function logout(Request $request): JsonResponse
    {
        $token = $request->user()->currentAccessToken();
        if ($token instanceof PersonalAccessToken) {
            $token->delete();
        }

        return response()->json(null, 204);
    }
}
