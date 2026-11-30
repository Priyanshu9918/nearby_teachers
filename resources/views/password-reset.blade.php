<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Reset password · Nearby Teacher</title>
    <style>
        *{box-sizing:border-box}body{font-family:system-ui,sans-serif;background:#f4f7fb;color:#172b4d;margin:0;min-height:100vh;display:grid;place-items:center;padding:24px}
        main{background:white;border-radius:16px;box-shadow:0 12px 40px #162e4a1a;padding:32px;width:min(100%,420px)}h1{font-size:1.6rem;margin:0 0 12px}p{line-height:1.5;color:#536477}label{display:block;font-weight:600;margin:20px 0 6px}input{width:100%;padding:12px;border:1px solid #a9b6c6;border-radius:8px;font:inherit}button{width:100%;margin-top:24px;border:0;border-radius:8px;padding:13px;background:#1362aa;color:white;font:inherit;font-weight:700;cursor:pointer}.error{color:#a32020}a{color:#1362aa}
    </style>
</head>
<body><main>
    <h1>Reset your password</h1>
    @if (!empty($success))
        <p>Your password has been reset. Open Nearby Teacher and log in with your new password.</p>
    @elseif (empty($valid))
        <p class="error">This link has expired or has already been used. Request a new password reset link in the app.</p>
    @else
        <p>Enter a new password for your account.</p>
        @if ($errors->any())<p class="error">{{ $errors->first('password') }}</p>@endif
        <form method="post" action="{{ route('password-reset.submit', ['token' => $token]) }}">
            @csrf
            <label for="password">New password</label><input id="password" name="password" type="password" minlength="8" maxlength="72" autocomplete="new-password" required>
            <label for="password_confirmation">Confirm password</label><input id="password_confirmation" name="password_confirmation" type="password" minlength="8" maxlength="72" autocomplete="new-password" required>
            <button type="submit">Reset password</button>
        </form>
    @endif
</main></body></html>
