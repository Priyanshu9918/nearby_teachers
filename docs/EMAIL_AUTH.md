# Email login and password recovery

Password login uses email only. Mobile OTP is for initial phone verification
during registration; an already registered account receives `409` with
`loginRequired: true` when attempting to sign in through mobile OTP.
Google sign-in remains available.

Student form submission alone is not completed registration: the separate DOB
API must succeed after the form is saved. Teacher/institute registration does
not require DOB. `profileCompleted` and `registrationCompleted` are equivalent;
guardian consent is a separate gate, so a completed minor can log in and be
routed to `guardian_consent`.

## Logout

`POST /auth/logout` accepts the active bearer and no required body fields. It
returns `{ok:true,message:"Logged out successfully.",loggedOutAllDevices:true}`.
All existing Laravel tokens for the user are revoked, and older Firebase
sessions require fresh Google authentication. Clear the token in the client;
Google clients should also sign out of Firebase locally. Password login can
issue a new valid token immediately. Existing chat sessions are revoked after
commit through `RevokeChatSessions` on the `broadcasts` queue. Logout also works
before mobile verification and for suspended users. Existing auth-version and
Firebase-cutoff columns are reused; no new migration is needed.
This is local API revocation; it does not globally revoke Firebase-provider
refresh tokens on every device.

## SMTP and workers

This workspace's `.env` has the supplied Gmail SMTP settings, with STARTTLS
on port 587. The password is kept only in `.env`. On another deployment:

```dotenv
MAIL_MAILER=smtp
MAIL_HOST=smtp.gmail.com
MAIL_PORT=587
MAIL_USERNAME=your-sender@gmail.com
MAIL_PASSWORD="your-gmail-app-password"
MAIL_FROM_ADDRESS=your-sender@gmail.com
MAIL_SCHEME=smtp
MAIL_ENCRYPTION=tls
MAIL_REQUIRE_TLS=true
MAIL_TIMEOUT=20
QUEUE_CONNECTION=database
```

```bash
php artisan migrate
php artisan config:clear
php artisan queue:restart
```

Keep the workers running in separate processes:

```bash
php artisan queue:work --queue=notifications,default --sleep=1 --tries=3 --timeout=30
php artisan queue:work --queue=broadcasts --sleep=1 --tries=3 --timeout=30
```

Email codes use the notifications worker; existing Socket.IO sessions are
revoked through the broadcasts worker. Code email jobs are encrypted in the
queue and skipped if their code expired, was used/superseded, or the account's
email changed. Mail transport failures retry; the API response confirms the
request, not delivery. The SMTP log mailer cannot deliver these codes.

## APIs

Base URL example: `http://127.0.0.1:8000`, without `/api` prefix. Always send
`Accept: application/json` and `Content-Type: application/json`.
These three endpoints do not need Authorization:

**POST `/auth/login`**

```json
{"email":"anita@example.com","password":"a-secure-password"}
```

Success includes `token`, `user`, `mobileVerified`, and
`phoneVerificationRequired`. Store the bearer for protected API/socket use.
Phone-number login bodies return `422`. Wrong credentials return `401`;
suspended accounts return `403`. Correct credentials with incomplete registration
return `409` (`REGISTRATION_INCOMPLETE`) without a token. Complete registration
first; normal signup can resume via OTP even when a password is already saved.
After verification, `GET /auth/onboarding` returns saved `draft` fields for
client autofill. Passwords are never returned and no new autosave is enabled.
Email addresses are normalized to lowercase.

**POST `/auth/forgot-password`**

```json
{"email":"anita@example.com"}
```

Both known and unknown/suspended addresses receive the same HTTP 200 body:

```json
{
  "ok": true,
  "message": "If your email is registered with us, you will receive a password reset link. Open the link to reset your password securely.",
  "expiresInMinutes": 10
}
```

For an eligible account, a single-use link is emailed when a mail transport is
configured. The link opens `GET /reset-password/{token}`, where the user enters
and confirms a new password. With `MAIL_MAILER=log` or `null`, local/testing
environments return `testMode:true` and `resetUrl` instead of queueing email.
Production never returns the link and returns 503 if delivery is not configured.
Resend invalidates previous links. Maximum three requests per normalized email
per ten minutes, with a separate IP limit of twenty code requests per minute;
excess is `429`.

**POST `/auth/reset-password`**

```json
{
  "token": "64-character-token-from-email-link",
  "password": "new-secure-password",
  "password_confirmation": "new-secure-password"
}
```

Use the token from the emailed link. Password is 8–72 characters and must match
its confirmation. Links expire after ten minutes and can be used once.
Invalid, expired or consumed links return `422` with `errors.token`. The browser
form uses the same validation. Success:

```json
{"ok":true,"message":"Password reset successfully. Log in with your email and new password."}
```

After success, clear the mobile app's old bearer and log in again. All earlier
Laravel session/registration tokens are rejected, including legacy tokens.
Older Firebase authentication sessions require reauthentication. The queue
disconnects older Socket.IO sessions without disconnecting a new login that
has already happened. REST authentication is revoked immediately; socket
disconnect delivery requires the broadcasts worker and Socket.IO server.
Reset also records verified email ownership.

## Separate email verification

Existing accounts can continue email/password login without a new verification
gate. Registration email verification is public and happens before signup.

- `POST /auth/email/verification/request` with `{"email":"user@example.com"}`
  is public and sends a code before signup; it needs no bearer token.
- `POST /auth/email/verification/verify` with
  `{"email":"user@example.com","code":"123456"}` is public and proves
  ownership. The proof is used by normal registration, which must follow within
  ten minutes. Local/testing without mail returns `testMode:true` and `otp`.

Verification and password-reset codes have separate purposes and cannot be
used interchangeably. Changing the saved email clears `email_verified_at`;
verify the new address again. Verified Google sign-in records verification
for its verified email. Fetch `GET /auth/session` to read
`user.email_verified_at`.

## Testing and maintenance

Import the updated [Postman collection](postman/registration.postman_collection.json).
Set `email`, `password`, `emailCode` (from email), and `newPassword` variables.
After successful reset the collection clears its old token and updates its
password variable. Run Email password login again.

```bash
ONBOARDING_TEST_DATABASE=nearby_onboarding_test php artisan test --filter=PasswordRecoveryTest
npm run chat:test
```

Tests use an isolated MySQL database and fake email delivery. The SMTP
connection/authentication was checked separately without sending a message.
For automatic cleanup of old codes, run Laravel's scheduler in your normal
deployment setup (`php artisan schedule:work` locally). A scheduled task
deletes up to 1,000 codes older than a day past expiry every five minutes.
Expiry and attempt checks work even if housekeeping is not running.
