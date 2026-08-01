# Deploy Checklist — Rewind Studio and Print

## What was fixed in this latest pass

- **Added a contact number to the booking form.** `book.php` now collects
  a required PH mobile number (`09XXXXXXXXX` or `+639XXXXXXXXX`), validated
  both client-side (`pattern`) and server-side (`process_booking.php`, with
  a friendly error if it doesn't match). It's stored in a new
  `phone_number` column and shown to admins (`admin_bookings.php`, with a
  tap-to-call link, and the legacy `manage_bookings.php` table) and to the
  customer on their own `booking_status.php` page.
  **Action needed:** run `migrations/add_phone_number_to_bookings.sql`
  against your database before deploying this update — existing rows will
  get an empty string for the new column, existing behavior otherwise
  unaffected.
- **Added the `.gitignore`** that this checklist referenced but that was
  actually missing from the project — it now really does keep
  `uploads/receipts/*`, `qrcodes/*`, `vendor/`, and OS junk out of git,
  with `.gitkeep` placeholders so the (now-empty) folders still exist after
  a fresh clone.

## What was fixed in an earlier pass

- **Centralized secrets in `config.php`.** All credentials (DB, Google OAuth,
  SMTP, Anthropic API key) now read from environment variables first, with
  safe local-dev placeholders as fallback. `db.php`, `google_config.php`,
  and `send_code.php` were updated to use these constants instead of
  hardcoded values.
- **Auto-detected HTTPS for session cookies.** Every file that sets
  `session_set_cookie_params()` (8 files: `login.php`, `logins.php`,
  `admin_login.php`, `admin_register.php`, `forgot_password.php`,
  `reset_password.php`, `send_code.php`, `google_auth.php`) now sets
  `'secure' => APP_IS_HTTPS`, which is `true` automatically once the site is
  served over HTTPS — no manual uncommenting needed.
- **Hid DB errors from visitors in production.** `db.php` only shows the raw
  mysqli connection error when `APP_ENV` is not `production`; otherwise it
  logs the error server-side and shows a generic message.
- **Password-reset email links use `APP_URL`** instead of a hardcoded
  `localhost` path, so reset links work correctly once deployed.
- ~~Added `.gitignore`~~ — noted here previously but the file didn't
  actually make it into the project; it's been added for real in the
  latest pass above.
- **Added `.env.example`** listing every environment variable to set on your
  host.

## Chat feature (user ↔ admin, per booking)

- **Run `migrations/create_message_tables.sql`** against your database — creates
  `messages` and `message_replies` if they don't already exist.
- Security already in place for this feature: CSRF tokens on every
  send/reply, booking-ownership checks (a user can only read/write their own
  booking's thread), all thread output is HTML-escaped both server- and
  client-side (no raw HTML from a message is ever inserted into the page),
  prepared statements everywhere, and basic per-session rate limiting on
  `save_message.php` (max ~1 msg/1.5s, 20/minute) to blunt spam/flood abuse.
  `X-Frame-Options`/`X-Content-Type-Options` headers were added to every new
  chat endpoint to match the rest of the app.
- The AI chatbot first-responder (`messagebot_reply.php`) stays off until you
  set `CHATBOT_ENABLED = true` and a real `ANTHROPIC_API_KEY` in `config.php`
  / your environment — until then chat works as plain human-only messaging
  with no API calls made.
- Pages are mobile-responsive (chat windows, bubbles, and the message inbox
  lists all reflow for small screens), but do a quick manual pass on a real
  phone once deployed, especially with the on-screen keyboard open.

## What you still need to do before going live

1. **Set real environment variables on your host** (see `.env.example`).
   At minimum: `APP_ENV=production`, `APP_URL`, `DB_HOST/DB_USER/DB_PASS/DB_NAME`.
   If you use Google login or email features, also set the `GOOGLE_*` and
   `SMTP_*` variables — they're left as placeholders right now, so Google
   login and password-reset emails **will not work** until you do this.

2. **Get real Google OAuth credentials** from console.cloud.google.com and
   set the redirect URI there to match your real domain
   (`https://yourdomain.com/google_auth.php`).

3. **Get a Gmail App Password** (or switch to another SMTP provider) for
   `SMTP_USERNAME`/`SMTP_PASSWORD` — your regular Gmail password won't work
   with SMTP auth.

4. **Do not deploy the `.git` folder to your public web root.** It's ~31MB
   and, if exposed, lets anyone download your entire repo history (which may
   contain old hardcoded secrets from before this cleanup). Either deploy
   only the file contents (not the bare `.git` directory) or add a server
   rule blocking access to `/.git/`.
   - If any of the old hardcoded secrets (the original `db.php`/
     `google_config.php`/`send_code.php` values) were ever real credentials
     and not just placeholders, rotate them — removing them from new commits
     doesn't remove them from git history.

5. **Clear out the sample uploads** in `uploads/receipts/` (currently has 7
   leftover receipt images from testing) and `qrcodes/` before going live,
   unless you want test data visible to real users/admins.

6. **Enable HTTPS** on your production domain (e.g. via your host's free
   Let's Encrypt option) — the secure-cookie logic depends on this being in
   place.

7. **Double check `mysqli` / PHP version compatibility** with your hosting
   provider, and import your local database schema to the production DB.

8. **Run `migrations/add_phone_number_to_bookings.sql`** against your
   database — the booking form now requires a `phone_number` column on
   `bookings` that won't exist until you run it.
