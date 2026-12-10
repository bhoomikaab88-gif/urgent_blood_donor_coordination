# Blood Donor Registry

PHP 8.3 + MySQL 8.0 + HTML/CSS/JS implementation of the Blood Donor Registry logic specification.

## Quick Start (Docker)

1. Start Docker Desktop.
2. From this folder, run:
   ```powershell
   docker compose up -d --build
   ```
3. Open **http://localhost:8080** in your browser.

MySQL initializes automatically from `database/schema.sql`, and the application seeds demo accounts on first load (password for all demo accounts: `Demo@1234`):
- **Admin:** `admin@bloodregistry.local`
- **Requester:** `requester@bloodregistry.local`
- **Verified Donor (A+):** `donor.two@bloodregistry.local`
- **Verified Donor (O-):** `donor.one@bloodregistry.local`
- **Verified Unavailable Donor (B+):** `donor.three@bloodregistry.local`
- **Unverified Donor (O+):** `donor.new@bloodregistry.local`

## Glass-Shatter Page Transition

Included once in [src/layout.php](src/layout.php) via `public/assets/shatter.css` and `public/assets/shatter.js`.

- **Trigger on any link or button:** Add `data-transition="shatter"` to any same-origin `<a href="...">` or `<button data-href="...">`.
  ```html
  <a href="/register.php?role=donor" class="btn btn-primary" data-transition="shatter">Become a Donor</a>
  ```
- **Tweak shard count and timing:** Edit `SHATTER_CONFIG` at the top of `public/assets/shatter.js`:
  - `shardCountDesktop` (default `16`, supports `12–20`)
  - `shardCountMobile` (capped at `12` for mobile/low-end hardware)
  - `durationMs` (total shatter animation duration, default `820` ms)
  - `navigateAtMs` (reveal/DOM swap handoff timing, default `250` ms)
  - `fadeDurationMs` (fallback fade for `prefers-reduced-motion` and slow devices, default `150` ms)

