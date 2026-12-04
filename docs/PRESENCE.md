# App activity and provider presence

Provider online status is based on backend-issued login tokens. The backend
stores each token's hash and expiry in `user_auth_sessions`. Public profile,
presence and search `isActive` read unexpired sessions for the current
authentication version. The scheduler also maintains `users.is_online` as a
cached status. This is login/session status; it does not prove that the app is
open or that the person is looking at the screen.

`POST /presence/update` remains available for older app versions that report
foreground device activity. It is optional and does not determine
`users.is_online` or search results.

## Token status API

```http
GET /presence/{userId}
Accept: application/json
```

This endpoint is public and accepts no bearer token. It returns status only for
teacher and institute accounts, matching provider visibility in search. Learner
and unknown IDs return 404. Requests are limited to 60 per minute per IP.

```json
{"userId":123,"isOnline":true,"status":"online"}
```

`isOnline` reflects a valid, unexpired token session. A successful login that issues a backend
token registers its SHA-256 hash, user ID, authentication version and expiry in
`user_auth_sessions`, then marks the user online. The raw bearer token is never
stored. Google sign-in must complete through the backend `/auth/google`
exchange, and the app must use the `token` returned by that endpoint. An
already-issued bearer accepted by the API is also registered on its next
authenticated request after deployment.

`auth-sessions:prune` runs every minute. It removes expired session rows and
reconciles cached `users.is_online`: a user is online when at least one unexpired
session matches the user's current authentication version and the account is
not suspended or deactivated. Otherwise the user is offline. Expiry can take
up to one scheduler interval to appear in the cached column; public status
reads evaluate expiry immediately. Logout, password reset,
deactivation and suspension set the flag offline immediately; logout and
password reset also increment `auth_version`, invalidating old tokens. If one
device's token expires while another current token remains valid, the user
stays online. App-issued OTP/session tokens currently last 30 days, so a user
may remain online after closing the app until logout or token expiry.

The API is `GET /presence/{userId}` (no `/api` prefix in this application).
Responses use `Cache-Control: no-store`.

## API

The legacy device-activity endpoint is optional and is not needed for login
token status:

```http
POST /presence/update
Authorization: Bearer <user login token>
Accept: application/json
Content-Type: application/json

{"deviceId":"app-device-unique-id","event":"foreground"}
```

Both fields are required. `deviceId` is a stable installation/browser-tab
identifier of 8–128 ASCII letters, digits, hyphens or underscores. Use different
IDs for independently foregrounded clients. Do not send a push token, device
secret, hardware identifier or bearer as the device ID. The backend hashes it
and scopes it to the bearer user and current authentication version. `userId`,
`isActive` and `lastActiveAt` cannot be supplied as overrides. User identity and
timestamps come from the server. The existing phone verification and suspension
gates apply; learner, teacher and institute accounts may use this API.

| Event | When the client sends it | Effect |
| --- | --- | --- |
| `foreground` | Real app open/resume into foreground | Opens this device and starts its activity and heartbeat clocks |
| `activity` | A real tap, scroll, typing action, search or other interaction | Refreshes this device's activity and heartbeat clocks |
| `heartbeat` | Every 30 seconds while foregrounded | Refreshes heartbeat only; never resets the inactivity clock |
| `background` | App loses foreground / normally closes | Removes this device immediately; repeated background is harmless |

Success response is the aggregate account status, not just this device:

```json
{"isActive":true}
```

A device is active only while **both** conditions hold:

- Last real foreground/activity event is **less than 300 seconds** old.
- Its heartbeat is **less than 90 seconds** old.

At the exact boundary the device is inactive. Any active device makes the
account active. Backgrounding one device cannot mark another active device
offline. Activity from one device cannot combine with another device's
heartbeat. App crash, force-close or loss of connectivity expires within 90
seconds after the last accepted heartbeat/activity; a close event is best effort.
No cleanup scheduler or Socket.IO connection is required for correctness.

Heartbeats may continue while the app is idle in foreground; after five minutes
they must still return `isActive:false`. **Do not send `activity` on timers,
polling, incoming notifications, automatic API calls or socket pings.** Coalesce
frequent real interaction events (for example, one report per 15 seconds with a
trailing report for the latest actual interaction). The idle window uses server
receipt time; reporting delay affects its precision.

Serialize requests for each device and cancel pending heartbeat/activity work
on background. A late heartbeat/activity cannot reopen a removed or expired
device; it returns `409 PRESENCE_FOREGROUND_REQUIRED`. Reinitialize on the next
actual open/resume or interaction. A heartbeat-only retry must not send repeated
foreground events to keep an unattended app active. On `503`, back off rather
than retrying in a tight loop. A fresh foreground event can recover a device
after a database outage when the client next becomes active.

## Search integration

All endpoints returning individual providers add `isActive` to each existing
result: `/search`, `/search/dashboard`, `/search/other-city` and every provider
result tier of `/search/by-subject/{subjectId}`. This field reflects
`users.is_online`, the same token-based status returned by
`GET /presence/{id}`. Each provider result includes both `isOnline` and the
existing `isActive` alias with the same boolean value. No app heartbeat is
required.
Counts and country aggregates keep their existing shapes. Inactive providers
remain included, with the same filters, ranking and pagination behavior.
Presence-bearing responses use `Cache-Control: no-store`; clients need to
refresh search to see newer status. There is no live presence subscription or
push event.

```json
{
  "results": [
    {"profile_type":"teacher","user_id":25,"full_name":"Example Teacher","isOnline":true,"isActive":true},
    {"profile_type":"institute","user_id":26,"full_name":"Example Institute","isOnline":false,"isActive":false}
  ]
}
```

Suspended or deactivated providers never get an active flag. The public status
and search responses may reflect token expiry up to one scheduler interval
later. No device IDs, internal timestamps or authentication versions are
exposed in search responses.

## Errors and limits

| Status | Meaning |
| --- | --- |
| `401` / `403` | Existing bearer, verification or suspension access checks |
| `404` | Unknown user ID or a non-provider account |
| `422` | Invalid/missing device/event, or attempted server-owned field override |
| `409`, `PRESENCE_FOREGROUND_REQUIRED` | Device was never opened, backgrounded or lost its fresh heartbeat |
| `429`, `PRESENCE_DEVICE_LIMIT` | Already 20 fresh foreground devices for this auth version; background an unused device or wait 90 seconds |
| `429` | More than 120 presence requests/minute per authenticated user |
| `503`, `PRESENCE_UNAVAILABLE` | Device presence is disabled or its database is unavailable |
| `503`, `SESSION_STATUS_UNAVAILABLE` | Token status storage could not be read |

## Storage, scheduler and limits

Token status uses `user_auth_sessions` plus the `users.is_online` flag.
`auth-sessions:prune` runs every minute, removes expired rows and synchronizes
the flag in bounded batches. Apply both the `create_user_auth_sessions_table`
and `add_is_online_to_users` migrations before deploying this flow. The legacy
device heartbeat store remains in MySQL and is cleaned by `presence:prune`;
neither token-based status nor search results require it or Redis.

The public status endpoint is limited to 60 requests per minute per IP. Current
session validity is not a history of app use or attendance. No last-seen or
online-duration history is kept. A valid 30-day token means the account has
an active login session, not that the app is currently foregrounded.

## Reporting coverage

The `users.is_online` field is a derived, ephemeral operational status. Login,
logout and scheduled reconciliation update it, but no business-history event is
emitted per token expiry or online-flag refresh. The legacy heartbeat table
remains ephemeral as well. Existing registry reports and append-only business
history are unchanged. **Historical online duration, last-seen history and
past active counts are not retained or reconstructible.**
If historical availability reports are required, define approved aggregates,
sampling semantics and retention separately; do not infer offline events from
missing heartbeats, fabricate past state or append raw device/request/token
payloads to business history. See [reporting architecture](REPORTING_ARCHITECTURE.md).

## Tests

`PresenceTest` and `TokenPresenceStatusTest` require a disposable MySQL database
ending in `_test`. They do not use Redis.

```bash
ONBOARDING_TEST_DATABASE=nearby_presence_test php artisan test --filter='PresenceTest|TokenPresenceStatusTest'
```

Tests cover heartbeat boundaries, device events, provider search enrichment,
token expiry, immediate auth-version invalidation, access control and bounded
cleanup. Integration tests migrate only the explicitly configured `_test`
database and roll back their fixture data.
