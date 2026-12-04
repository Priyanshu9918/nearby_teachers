# App activity and provider presence

There are two status signals. `GET /presence/{userId}` reports whether the
user has an unexpired, non-revoked API token. `POST /presence/update` reports
recent foreground device activity. The token status is useful as a temporary
login-status signal; it does not prove that the app is open or the person is
looking at the screen. Provider search results' `isActive` remains the separate
foreground-activity signal described below.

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

`isOnline` is true while at least one token for the user's current
authentication version has not expired. New app tokens are registered when
issued, and accepted existing tokens are registered the first time they are
used after deployment. Only a SHA-256 token hash, user ID, authentication
version and expiry timestamp are stored; bearer tokens are never stored.
Logout and password reset increment `auth_version`, so all prior tokens become
offline immediately. The account is offline when no current, unexpired token
remains. App-issued OTP/session tokens last 30 days; accepted Firebase ID tokens
may have a shorter lifetime. This status may stay online after someone closes
the app. If an old token has not made an API request
since rollout, it cannot be discovered from the stateless token system and may
show offline until its next authenticated request.

The API is `GET /presence/{userId}` (no `/api` prefix in this application).
Responses use `Cache-Control: no-store`.

## API

The existing device-activity endpoint is:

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
result tier of `/search/by-subject/{subjectId}`. This field is the device
heartbeat signal, not the token-expiry signal returned by `GET /presence/{id}`.
Counts and country aggregates keep their existing shapes. Inactive providers
remain included, with the same filters, ranking and pagination behavior.
Presence-bearing responses use `Cache-Control: no-store`; clients need to
refresh search to see newer status. There is no live presence subscription or
push event.

```json
{
  "results": [
    {"profile_type":"teacher","user_id":25,"full_name":"Example Teacher","isActive":true},
    {"profile_type":"institute","user_id":26,"full_name":"Example Institute","isActive":false}
  ]
}
```

No heartbeat records means `false`. Disabled heartbeat presence or a database
outage also returns `false` in otherwise successful searches, meaning active
status cannot be confirmed. Heartbeat updates return `503` during an outage or
when disabled. The token-status endpoint is independent of the heartbeat
feature flag.
Suspended, unverified or incomplete providers never get an active flag.
Logout/password reset changes the authentication version; search reads current
versions so stale-device keys cannot keep an old login active. Old keys expire.
No device IDs, internal timestamps or authentication versions are exposed in
search responses. Mobile lifecycle and interaction hooks must be added in the
mobile application, which is outside this repository.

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

Token status uses the `user_auth_sessions` MySQL table. The table contains only
hashed token identifiers and expiry metadata. `auth-sessions:prune` runs every
minute and removes expired rows in bounded batches. The status API checks token
expiry directly, so scheduler delay does not keep an expired token online.
Apply the `create_user_auth_sessions_table` migration before deploying this
API. The separate device heartbeat store remains in MySQL; it does not require
Redis.

The public status endpoint is limited to 60 requests per minute per IP. Current
session validity is not a history of app use or attendance. No last-seen or
online-duration history is kept. An app that needs accurate foreground status
should continue using the device heartbeat flow rather than interpreting a
valid 30-day token as active app use.

## Reporting coverage

Presence is ephemeral operational telemetry, like typing hints. No business
record changes on a presence update, and no business-history event is emitted
per heartbeat, automatic expiry or background. Existing registry reports and
append-only business history are unchanged. **Historical online duration,
last-seen history and past active counts are not retained or reconstructible.**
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
