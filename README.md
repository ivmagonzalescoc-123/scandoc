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
| POST | `/api/auth/register` | `name, email, password (min 8), device_name` | `{ token, user }` |
| POST | `/api/auth/login` | `email, password, device_name` | `{ token, user }` |
| POST 🔒 | `/api/auth/logout` | | 204, revokes this token |
| GET 🔒 | `/api/me` | | `user` |
| PATCH 🔒 | `/api/me` | `name` | `user` |
| PUT 🔒 | `/api/me/password` | `current_password, password (min 8)` | 204, logs out every other device |
| GET 🔒 | `/api/me/avatar` | | the profile photo (JPEG), or 404 |
| POST 🔒 | `/api/me/avatar` | `photo` (multipart JPEG, 60 KB at most) | `user` |
| DELETE 🔒 | `/api/me/avatar` | | `user` |
| POST 🔒 | `/api/subscription` | `period: monthly \| yearly` | `user` |
| DELETE 🔒 | `/api/subscription` | | `user` |
| POST 🔒 | `/api/voucher` | `code` | `user` |

`user` is `{ id, name, email, role, avatar_version, membership: { plan: free|premium, period, expires_at } }`. Permanent Premium has
no `expires_at`. `avatar_version` changes with every new photo and is null without one. Register and login are limited to 10 requests per minute per email, and 30 per address.

### Staff

`role` is `user`, `moderator` or `admin`. Moderators manage regular users only; admins manage everyone but themselves.
All paths start with `/api/admin`; see `routes/api.php`.

| | Moderator | Admin |
|---|:-:|:-:|
| See users, subscriptions and counts | ✓ | ✓ |
| Disable or enable accounts, change Premium | users only | ✓ |
| Create and turn off vouchers | ✓ | ✓ |
| Create accounts, change roles, see revenue and amounts paid | | ✓ |

The first admin comes from `ADMIN_EMAIL` and `ADMIN_PASSWORD` (12 characters or more):
`php artisan app:create-first-admin`. It does nothing once an admin exists.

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
- Host it behind **HTTPS**, set `APP_ENV=production`, `APP_DEBUG=false`, and use a MySQL user with a password.
