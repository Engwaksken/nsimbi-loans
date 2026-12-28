# Phone notifications (payment reminders in the app)

Clients, staff borrowers and startups signed in to the Android app get a
pop-up when a loan payment is coming due: once a day, on the same days as the
SMS (System > SMS & Reminders sets how many days before), until it is paid, a
payment slip is waiting to be checked, or the due date passes. They go out with
the Payment reminders cron job, and work with SMS switched off.

Code: `includes/push.php` (sending), `reminder_send_push()` in
`includes/payment_reminders.php`, and `lib/notifications` in the app.
Test: `tests/push_test.php`.

## Setting it up

1. At console.firebase.google.com create a project and add an Android app with
   the package name `nsimbiimpact.com`.
2. Download `google-services.json` into `android/app/` of the app project and
   build a new release. A build without that file has no notifications.
3. Project settings > Service accounts > **Generate new private key**. This
   file is a secret. Upload it to the server **outside** `public_html`, e.g.
   `/home/<account>/private/nsimbi-firebase.json`, with permissions 600.
4. In the server's `.env`: `FCM_CREDENTIALS=/home/<account>/private/nsimbi-firebase.json`
5. System > SMS & Reminders > **Check Firebase connection**. "Phones
   registered" goes up as people open the new version of the app.

Both files must come from the same Firebase project. If the key ever leaks,
delete it under Google Cloud > IAM > Service accounts and generate a new one.

## API

`POST api.php` with the sign-in token, roles 3, 4 and 5 only (others get 403):

| Action | Body | |
|---|---|---|
| `push_register` | `token`, `platform` (`android`) | Links the phone to the account; a phone belongs to whoever signed in on it last |
| `push_unregister` | `token` | On sign-out |

**422** when the token is missing or not valid.
