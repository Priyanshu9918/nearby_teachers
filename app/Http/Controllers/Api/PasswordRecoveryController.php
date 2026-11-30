<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\EmailCodes;
use App\Services\RegistrationEmailVerification;
use App\Services\PasswordResetLinks;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class PasswordRecoveryController extends Controller
{
    public function __construct(private readonly EmailCodes $codes) {}

    public function forgot(Request $request, PasswordResetLinks $links): JsonResponse
    {
        $data = $request->validate(['email' => ['required', 'email', 'max:255']]);
        $token = $links->request(strtolower(trim($data['email'])));

        return response()->json([
            'ok' => true,
            'message' => 'If your email is registered with us, you will receive a password reset link. Open the link to reset your password securely.',
            'expiresInMinutes' => 10,
            ...($token === null ? [] : ['testMode' => true, 'resetUrl' => PasswordResetLinks::url($token)]),
        ]);
    }

    public function reset(Request $request, PasswordResetLinks $links): JsonResponse
    {
        $data = $request->validate([
            'token' => ['required', 'string', 'size:64', 'regex:/\A[a-f0-9]{64}\z/D'],
            'password' => ['required', 'string', 'min:8', 'max:72', 'confirmed'],
        ]);
        if (! $links->reset($data['token'], $data['password'])) {
            throw ValidationException::withMessages(['token' => 'Invalid or expired link. Request a new link and try again.']);
        }

        return response()->json(['ok' => true, 'message' => 'Password reset successfully. Log in with your email and new password.']);
    }

    public function requestVerification(Request $request, RegistrationEmailVerification $verification): JsonResponse
    {
        $data = $request->validate(['email' => ['required', 'email', 'max:255']]);
        $email = strtolower(trim($data['email']));
        $otp = $verification->request($email);

        return response()->json(['ok' => true, 'message' => 'An email verification code has been requested.', 'expiresInMinutes' => 10,
            ...($otp === null ? [] : ['testMode' => true, 'otp' => $otp])]);
    }

    public function verifyEmail(Request $request, RegistrationEmailVerification $verification): JsonResponse
    {
        $data = $request->validate(['email' => ['required', 'email', 'max:255'], 'code' => ['required', 'digits:6']]);
        $email = strtolower(trim($data['email']));
        if (! $verification->verify($email, $data['code'])) {
            throw ValidationException::withMessages(['code' => 'Invalid or expired code. Request a new code and try again.']);
        }

        return response()->json(['ok' => true, 'emailVerified' => true]);
    }
}
