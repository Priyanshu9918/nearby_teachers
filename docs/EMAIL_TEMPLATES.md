# Nearby Teacher email templates

The workbook's transactional email copy is in
`resources/views/emails/nearby_teacher/`. App-triggered messages run on the
`notifications` queue, are encrypted in the queue, and are sent after the
database transaction commits. Keep the `notifications` queue worker running.

| Workbook template | App trigger | Recipient and behavior |
| --- | --- | --- |
| A01-E login code | Email sign-up verification code request | Code recipient; 10-minute code. Password reset keeps its separate existing template. |
| A02-E welcome | First transition to completed registration | Learner/student only. For minors, this is after required guardian approval. |
| A03-E teacher profile live | First successful publication of the teacher's public page | Teacher account email; repeat profile publish does not send another welcome. |
| A04-E institute profile live | First successful publication of the institute's public page | Institute account email; repeat profile publish does not send another welcome. |
| A05-E new student enquiry | A learner/student starts a conversation/contact with a teacher/institute, or sends the first message in an existing empty conversation | Provider email, once per newly created conversation. Subject uses the provider's primary/first listed subject; area uses locality, district, then city. Viewing a profile alone does not send an enquiry email. |
| B02-E app launch | Not connected to a sender | Template is retained with its unsubscribe link placeholder. There is no campaign audience/consent or unsubscribe workflow in the app, so it is not dispatched. |

Email delivery requires a working mail transport and a queue worker consuming
`notifications` (for example,
`php artisan queue:work --queue=notifications,default`). The app does not record
SMTP acceptance as proof that a recipient received or read a message.
