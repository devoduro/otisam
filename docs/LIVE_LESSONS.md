# Live lessons, student activity and bulk messages

Teachers schedule online lessons under **Live lessons**, see student sign-ins and work under
**Student activity**, and send SMS or email to a class from **Message class** (on each class page).

Everything works without any keys except the Zoom and Google Meet buttons: until the keys below are
in `.env`, teachers can still schedule a lesson by pasting a meeting link ("A meeting link I paste").
Live lessons are made under **one Zoom account and one Google account of the school**, not under each
teacher's own account.

## Zoom (Server-to-Server OAuth)

1. Sign in at <https://marketplace.zoom.us> with the school's Zoom account → **Develop → Build App →
   Server-to-Server OAuth App**.
2. Under **Scopes** add `meeting:write:meeting:admin` and `meeting:delete:meeting:admin`
   (older apps: `meeting:write:admin`).
3. Activate the app, then copy **Account ID**, **Client ID** and **Client Secret** into `.env`:

```
ZOOM_ACCOUNT_ID=...
ZOOM_CLIENT_ID=...
ZOOM_CLIENT_SECRET=...
ZOOM_HOST_USER=me        # or the host's email address
```

Meetings get a waiting room, so students wait until the teacher lets them in. The free Zoom plan limits
group meetings to 40 minutes.

## Google Meet (Calendar API)

Meet links are created as Google Calendar events with a Meet conference on one Google account.

1. <https://console.cloud.google.com> → create a project → **APIs & Services → Library** → enable
   **Google Calendar API**.
2. **OAuth consent screen**: set the app to *Internal* (Google Workspace) or add the school's account as
   a test user and publish it, so the refresh token does not expire after 7 days.
3. **Credentials → Create credentials → OAuth client ID → Web application**. Add
   `https://developers.google.com/oauthplayground` as an authorised redirect URI.
4. Open <https://developers.google.com/oauthplayground>, click the gear icon, tick **Use your own OAuth
   credentials** and paste the client ID and secret. Authorise the scope
   `https://www.googleapis.com/auth/calendar.events` with the school's Google account, then
   **Exchange authorization code for tokens** and copy the **refresh token**.
5. In `.env`:

```
GOOGLE_CLIENT_ID=...
GOOGLE_CLIENT_SECRET=...
GOOGLE_REFRESH_TOKEN=...
GOOGLE_CALENDAR_ID=primary
```

If Google later says it "refused the school's sign-in details", the refresh token was revoked: repeat step 4.

After changing `.env` run `php artisan config:clear` (or `config:cache` in production).

## Reminders and the queue

SMS and email are queued. On shared hosting the single cron entry
`* * * * * php artisan schedule:run` (see `DEPLOYMENT.md`) drains the queue every minute and runs
`lessons:remind` every five minutes, which messages a class when a lesson starts within 30 minutes.
Without the cron entry nothing is sent. `MAIL_MAILER` must be a real mailer (not `log`) for emails to
leave the server, and `SMS_PROVIDER=speso` with a Speso key for SMS.

## Bulk messages

* Limit: `MESSAGING_DAILY_LIMIT` (default 300) people per teacher per day, because SMS costs money.
* A teacher can reach students by their own phone or email, and parents or guardians by SMS on the number
  in the student's profile. Each phone number or email address gets a message once.
* Every message is signed with the teacher's name and recorded in the audit log and the admin message log.

## Student activity

Shows sign-ins (time and kind of device, never the address), quizzes started and handed in, scores,
times a student left the quiz page, and practice sets, for the teacher's own classes only. Sign-in
history is kept for 180 days.
