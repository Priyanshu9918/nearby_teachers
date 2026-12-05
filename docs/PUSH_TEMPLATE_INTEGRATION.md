# Message template backend integration

WhatsApp is held: non-OTP dispatch hooks are removed, the queued WhatsApp job is inert, and OTP delivery excludes WhatsApp even if previously configured. SMS remains the OTP phone channel. No real messages were sent during development.

## Implemented non-WhatsApp templates

| IDs | Backend behavior |
| --- | --- |
| A01-S / A01-E | Existing SMS and email OTP flows; SMS wording default matches sheet. Existing registered provider template/message overrides remain in force. |
| A02-E / A02-N | Learner registration complete: welcome email and push. |
| A03-E / A03-N | First teacher publication: email and push with profile URL. |
| A04-E / A04-N | First institute publication: email and push with profile URL. |
| A05-E / A05-N | First enquiry/contact conversation: email and push using conversation subject/area. |
| A07-N | First provider reply: targeted push to learner. |
| A08-N | Actual referral redemption credit: provider push. Never claims an unverified download occurred. |
| A10-N | Newly published teacher matches learner's recent subject, coordinates and search radius: push once per learner/teacher. |
| A11-N / A12-N | Ongoing chat: role-based title, subject context, conversation route, no message text; suppress conversation bursts for two minutes. |
| B02-E | Explicit subject-based launch command for opted-in, verified existing teacher accounts with that subject; unsubscribe and send-time opt-out checks. |
| C05-N | Authenticated learner search with fewer than three results: invite teacher push at most once daily. |
| D01-N | After 24 hours: required profile field completion reminder, once. Percentage derives from the six teacher/seven institute required field groups. |
| D02-N | Three days after recorded publication, zero referral points: share reminder once. |
| D03-N | 30-day inactive provider: actual last-30-day search count for their first subject and structured city ID, if positive. City scope is used rather than claiming exact GPS proximity. |
| D04-N | Unanswered contact/enquiry after 24 hours; once per latest student message, including contact without message. |
| D05-N | Two days after registration, no observed searches: once for accounts tracked since registration. No historical search inactivity is invented for older accounts. |
| D06-N | Search at least one day ago, no newer message/contact/phone reveal: count currently eligible nearby matching teachers; notify once per search timestamp, if positive. |
| D07-N | Inactive learner after 30 days: actual nearby matching teachers first recorded as published in last 30 days; once per inactivity period, if positive. |

## Deployment

Apply the new migration before serving updated code: `php artisan migrate --force`. This was run only in a disposable `_test` database during development, not in the application database.

Enable/configure existing Firebase and mail transport, run workers for `push` and `notifications`, restart existing workers after deployment, and run Laravel scheduler every minute. `notifications:send-reminders` is scheduled hourly with overlap prevention. Device registration is required. Queueing/FCM acceptance does not prove device delivery or reading.

Launch emails are deliberately not scheduled or automatically sent: preview `php artisan notifications:teacher-launch SUBJECT_ID`, then queue with `--send`. Only existing verified teacher accounts explicitly opted in and matching the subject are selected. External BSL contact lists are not imported or assumed to have consent. One launch send per user across subjects. No live launch campaign was run.

Phone OTP delivery retains the existing India-only live-delivery rule: outside India the existing OTP flow is simulated. Expanding international authentication is outside this change. Existing SMS provider registration/DLT approval and environment message overrides must match before replacing the live template text.

## App team contract

- Continue device registration/permissions and foreground/background notification handling.
- Handle string `data.template_id`, `data.screen`, and route-specific IDs.
- Screens: `search`, `share_profile`, `edit_profile`, `enquiry`, `my_points`, `chat`, `teacher_profile`, `invite_teacher`, `my_profile`, `search_results`.
- Chat/enquiry include `conversation_id`; publication includes `profile_url`; A10 includes `teacher_id`; search results include `subject_id`.
- Send optional numeric `subjectId` and `area` (max 160 characters) to `POST /messages/start` when starting an enquiry. If missing, messages say tuition/your area; the backend never substitutes a provider's location for the student's location. Existing conversations keep their original context.
- Authenticated discovery searches now save latest search eligibility. Anonymous searches cannot trigger personal follow-ups. New nearby alerts require coordinates/radius and a subject; latest search must be within 90 days and before teacher publication.
- `GET /notifications/preferences` returns `{ "marketingEmail": false }`; `PATCH` with a boolean explicitly opts the current user in/out. An optional client user ID cannot select another account.
- Implement the preference toggle and notification-tap screen navigation. A persistent notification inbox/read UI/API is not part of this push integration.

## History and privacy

`notification_states` stores current matching preferences, latest authenticated activity/search and explicit email consent. Exact coordinates are current private matching state only, excluded from reports and business snapshots. Nothing is backfilled as historical activity. `notification_dispatches` keeps numeric, non-cascading deduplication records. Shared admin reports/CSV expose allowlisted metadata only. Existing push campaign/delivery reports remain available.

Version 1 events: `notification.search_saved`, `notification.preferences_updated`, `notification.dispatched`, `conversation.context_saved`; all recorded inside the source mutation transaction. Notification jobs are dispatched after commit. The dispatched event denotes queueing, not receipt. No OTP, raw request, message body, complete user or credentials enter business history. Activity timestamps are current state, not a full foreground-session audit. Email transport delivery receipts are not implemented; queue failures are available through existing failed-job handling.

## Validation

Isolated MySQL database `nearby_notifications_test`, fake queues/transports: notification integration tests cover duplicate control, source rollback, actual enquiry context, first reply privacy, matching, reminder eligibility, blocked/suspended users, consent ownership, unsubscribe signatures, launch opt-in/deduplication, report filters/CSV/admin access logging. SMS unit tests cover provider submissions and the WhatsApp hold. Broader regression results are reported separately; no real devices were contacted.

Validation results: 14 focused integration tests (96 assertions), 10 SMS/email unit tests (37 assertions), and 26 affected search/chat/report access/export regression tests (662 assertions) passed: 50 tests / 795 assertions. PHP syntax checks passed on 34 changed/new PHP files. An exploratory broader run also found existing failures involving a malformed saved Postman JSON response (confirmed in HEAD), the disabled booking API, mocking a final class, and cache-header ordering; these were not expanded into unrelated changes. Existing email OTP is registration/email verification; email/password login remains the established sign-in flow.
