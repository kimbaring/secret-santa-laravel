# Secret Santa — Backend (Laravel API)

Lightweight Laravel REST API for the Secret Santa web application.

## Setup & Run

```bash
composer install
cp .env.example .env
php artisan key:generate
php artisan storage:link
php artisan migrate:fresh --seed
php artisan serve
```

## Database Schema

Only two tables are migrated:
- `events` (`event_id`, `label`, `password`, `icon_file_url`, `bkg_file_url`, `locked`, `closed`, `description`)
- `participants` (`part_id`, `event_id`, `nickname`, `password`, `giftee`, `wishlist`, unique `(event_id, nickname)` case-insensitive)

## Manual Event Insertion (Sample SQL)

See [`database/sample_seed.sql`](database/sample_seed.sql) for a ready-to-run SQL `INSERT` with a bcrypt-hashed admin password.

- Sample plaintext admin password: `santa123`
- Seeded Event #1 participants:
  - `Alice` (password: `alice123`)
  - `Bob` (no password)
  - `Charlie` (password: `charlie123`)

## API Endpoints

- `GET /api/events/{event_id}` — Public event metadata + participant list (`part_id`, `nickname`, `has_password`)
- `POST /api/events/{event_id}/join` — Register participant (blocked with `403` when `closed == 1`)
- `POST /api/events/{event_id}/participants/{part_id}/access` — Verify optional password & return scoped token, wishlist, and giftee (`part_id` & `wishlist` only when `closed == 1`)
- `PUT /api/events/{event_id}/participants/{part_id}/wishlist` — Update participant wishlist (scoped participant Bearer token)
- `POST /api/events/{event_id}/admin/login` — Authenticate event admin (`Hash::check`) and issue scoped admin Bearer token
- `GET /api/events/{event_id}/admin/dashboard` — Full admin view with giftee assignments
- `POST /api/events/{event_id}/admin/generate` — Generate random derangement (`422` if `< 2` participants, `403` if `locked == 1` or `closed == 1`)
- `PATCH /api/events/{event_id}/admin/lock` — Toggle `locked` (`0` or `1`; `403` if `closed == 1`)
- `POST /api/events/{event_id}/admin/close` — Permanently set `closed = 1` (`422` if any `giftee` is `NULL`, `403` if attempting to set `closed = 0`)
- `POST /api/events/{event_id}/admin/upload` — Upload `icon` or `bkg` image (`jpg, jpeg, png, webp`, max 5 MB), replacing and deleting the previous file

## Tests

```bash
php artisan test
```
