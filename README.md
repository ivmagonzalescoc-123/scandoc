# ScanDoc API

Laravel 13 backend for the ScanDoc mobile app. It handles accounts and Premium
membership only. Scanning, editing and PDFs all happen offline on the phone.

## Run locally (Laragon)

```bash
composer install
cp .env.example .env && php artisan key:generate   # first time only
php artisan migrate
php artisan serve --host=0.0.0.0 --port=8000
```

`.env` uses Laragon's MySQL (`root`, no password, database `scandoc`).

Phones on the same Wi-Fi reach it at `http://<this PC's Wi-Fi IP>:8000/api`. If they can't connect, allow
port 8000 in Windows Firewall. In the app, set that URL as `EXPO_PUBLIC_API_URL` in `.env.local`.

## Endpoints

All responses are JSON. Send `Accept: application/json`, and `Authorization: Bearer <token>` where marked 🔒.

| Method | Path | Body | Returns |
|---|---|---|---|
| POST | `/api/auth/register` | `first_name, last_name, phone (optional), email, password (min 8), terms_version, device_name` | 202 `{ sign_up, email }` and a code by email; or 201 `{ token, user }` while [Email codes](#email-codes) are not set up |
| POST | `/api/auth/register/verify` | `sign_up, code` | 201 `{ token, user }` |
| POST | `/api/auth/login` | `email, password, device_name` | `{ token, user }` |
| POST | `/api/auth/password/forgot` | `email` | 202 `{ reset, email }` and a code by email. The same answer for an email without an account; 503 while [Email codes](#email-codes) are not set up |
| POST | `/api/auth/password/reset` | `reset, code, password (min 8), device_name` | `{ token, user }`, logs out every other device |
| GET | `/api/news` | | `{ prices, memos, notices, banners, release }`, what the app shows when it opens. With a token the prices are for that person, and memos and their own [notices](#notices) are included |
| GET | `/api/banners/{id}` | | the picture (JPEG) |
| POST 🔒 | `/api/auth/logout` | | 204, revokes this token |
| GET 🔒 | `/api/me` | | `user` |
| PATCH 🔒 | `/api/me` | `first_name, last_name` | `user` |
| POST 🔒 | `/api/me/terms` | `terms_version` | `user` |
| PUT 🔒 | `/api/me/phone` | `phone`, or null to remove it | `user`; 422 when another account uses the number |
| PUT 🔒 | `/api/me/password` | `current_password, password (min 8)` | 204, logs out every other device |
| GET 🔒 | `/api/me/logins` | | the person's own sign-up, logins and wrong passwords, newest first, 30 per page: `type, unusual, ip, device_name, this_phone, new_phone, created_at` |
| GET 🔒 | `/api/me/avatar` | | the profile photo (JPEG), or 404 |
| POST 🔒 | `/api/me/avatar` | `photo` (multipart JPEG, 60 KB at most) | `user` |
| DELETE 🔒 | `/api/me/avatar` | | `user` |
| POST 🔒 | `/api/subscription` | `period: monthly \| yearly` | `user` |
| DELETE 🔒 | `/api/subscription` | | `user` |
| POST 🔒 | `/api/voucher` | `code` | `user` |

`user` is `{ id, name, first_name, last_name, phone, email, role, terms_accepted, avatar_version, membership: { plan: free|premium, period, expires_at } }`. Permanent Premium has
no `expires_at`. `avatar_version` changes with every new photo and is null without one. Sign-up and login are limited per email and
per address. A code works for 10 minutes and 5 tries, and one email gets at most 5 codes an hour
(for passwords also 10 a day).

`terms_version` must be the one in `config/membership.php`. The text is in the app (`lib/terms.dart`); when it changes,
change the version in both places, and everyone is asked to agree again.

### Staff

`role` is `user`, `moderator` or `admin`. Moderators manage regular users only; admins manage everyone but themselves
and the main admin.
All paths start with `/api/admin`; see `routes/api.php`.

| | Moderator | Admin |
|---|:-:|:-:|
| See users, subscriptions and counts | ✓ | ✓ |
| Change names, reset passwords (random, shown once), disable or enable accounts, change Premium | users only | ✓ |
| Create, export and turn off vouchers, or give one to chosen accounts (their Premium starts right away) | ✓ | ✓ |
| Make discounts, send memos, put up banners, announce a new version of the app | ✓ | ✓ |
| See sign-ups, logins, addresses and phones; block a phone or an address | ✓ | ✓ |
| Create accounts, change roles, see revenue and amounts paid | | ✓ |

The first admin comes from `ADMIN_EMAIL` and `ADMIN_PASSWORD` (12 characters or more):
`php artisan app:create-first-admin`. It does nothing once an admin exists.
The admin with `ADMIN_EMAIL` is the **main admin**, whose account no other admin can change. If nobody has that email, it
is the oldest admin.

### Prices and discounts

The full prices are in `config/membership.php`. Discounts take a percentage off one plan or all of them, for everyone or
only for first-time subscribers, meaning people who never had a month, a year or permanent Premium. The largest one
counts (`Pricing`). They only change the prices shown: people still pay staff and get a voucher, so check the price on
the account's page under Admin > Users first. The 20% off a first year is made by a migration and can be turned off.

### Speed

`GET /api/news` is asked for every time the app opens. What is the same for everyone (`News`) is kept for a minute in the
server's own file cache, and forgotten as soon as staff change something. One server doesn't need Redis for this. With more
than one, a change could take up to a minute to show everywhere, and the limits on logins would count per server: then set
`CACHE_STORE` to a shared cache.

### Notices

`Notices` tells people what changed on their own account: their Premium, a login on a new phone, password guessing and a
changed password. They are made from `subscription_events`, `activities` and the end date of Premium each time, so there is no
table of notices and no job that sends them. The last 90 days count, with 30 at most. A login isn't shown on the phone it
was made on. The app fills in `{date}` in its own time zone, and `open` names the screen a tap leads to.

### Activity and blocks

The app describes the phone in headers (`X-Device-Id`, model, version, signature), only for people who agreed to the
terms. `AccountMonitor` records sign-ups and logins with the address and the phone, and marks these as unusual:

- Premium tools used by an account without Premium;
- an app that isn't signed with a key in `app_signatures` (`config/membership.php`), so a changed copy;
- 3 or more accounts on one phone;
- many wrong passwords;
- a blocked phone or address that tries again.

People see their own logins, wrong passwords and password guessing (`LoginHistoryController`), but not the other signs above,
which would warn whoever cheats. A login counts as a new phone when the account was used before, but not on that phone.

These are hints, because a changed app can send anything. What an account may do is always decided from the database.
Android hides MAC addresses, so phones are blocked by an ID that survives reinstalling the app, but not a factory reset
or a new signing key. Many people can share one address on mobile networks: prefer short blocks there.

## Email codes

Sign-ups and forgotten passwords are confirmed with a code sent from a Gmail account through the Gmail API, because Render's free plan blocks the
usual mail ports. Without `GOOGLE_REFRESH_TOKEN`, accounts are made without a code and shown as not checked,
and only staff can reset a forgotten password. Staff can reset theirs by email too, so `ADMIN_EMAIL` must be a mailbox
that only the admin can open.

1. In [Google Cloud](https://console.cloud.google.com), choose the project and enable the **Gmail API**.
2. Under **Google Auth Platform**, set the audience to External and **publish the app** ("In production"). While it is in
   "Testing", the token of step 5 stops working after 7 days.
3. Under **Clients**, create a **Web application** client with the redirect URI
   `https://developers.google.com/oauthplayground`. Save its ID and secret.
4. Open the [OAuth Playground](https://developers.google.com/oauthplayground), and in its settings (gear) turn on **Use
   your own OAuth credentials** and enter the ID and secret, with access type Offline.
5. Enter the scope `https://www.googleapis.com/auth/gmail.send`, authorize it with the Gmail account that will send the
   codes, and exchange the code for tokens. Google warns that the app isn't verified; that is your own app.
6. On the server, set `GOOGLE_CLIENT_ID`, `GOOGLE_CLIENT_SECRET`, `GOOGLE_REFRESH_TOKEN` and `MAIL_FROM_ADDRESS` (that
   same Gmail address). Never put them in Git.

## Deploy (Render + TiDB Cloud)

`render.yaml` describes the service and `Dockerfile` builds it. At every start, `docker-start.sh` runs the migrations and
creates the first admin. Render asks for the values marked `sync: false`; get `APP_KEY` from
`php artisan key:generate --show`, and the `DB_*` values from TiDB Cloud's Connect dialog.

## Tests

```bash
php artisan test
```

## Before release

- **`POST /api/subscription` is a mock.** It grants Premium without payment when `APP_ENV` is `local` or `testing`,
  and answers 503 everywhere else. Replace it with real in-app purchases: the app buys
  through the App Store / Google Play and sends the receipt, and this endpoint verifies it with Apple/Google (or
  RevenueCat) before extending `plan_expires_at`.
- **Security in place:** limits on login and sign-up attempts and on requests per user; sessions end after 180 days
  without use (14 for staff); staff passwords need 12 characters; in production, passwords known from data leaks are
  refused (haveibeenpwned.com gets the first 5 characters of the hash only); every change by staff is logged as
  `Staff action`, without passwords; browsers on other websites can't read the answers.
- Host it behind **HTTPS**, set `APP_ENV=production`, `APP_DEBUG=false`, and use a MySQL user with a password.
