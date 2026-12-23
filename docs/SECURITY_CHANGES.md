# Security Improvements Summary (Plain-Language Guide)

This document lists the security upgrades made to DARA after our full security review, written in plain language so anyone on the team or review panel can easily understand **what changed** and **why it matters**.

---

## 1. Locked down payment return links
- **What changed:** Added a trusted site address setting (`APP_ORIGIN`) in `config.example.php` and updated `customer/pay.php` so payment return links only use our configured website address (or `localhost` during local testing).
- **Why:** Previously, the return link after a GCash payment trusted whatever website name was in the incoming browser request. Locking it down prevents anyone from tricking customers into being sent to a fake lookalike site after paying.

## 2. Made uploaded photo folders safer and kept damage photos private
- **What changed:**
  - Added a rule file (`assets/images/uploads/.htaccess`) that stops the server from ever running uploaded files as programs.
  - Moved post-rental damage photos into a private folder (`storage/damage_photos/`) that cannot be opened directly by guessing a link.
  - Added a staff-only photo viewer (`damage_photo.php`) so only logged-in DARA staff can view damage evidence photos.
- **Why:** Public catalog photos should stay public, but customer damage photos are private records. Blocking script execution in the upload folder also adds an extra safety net against disguised uploads.

## 3. Cleaned up live search display
- **What changed:** Updated the live search popup (`assets/app.js`) so every piece of item text and link is safely converted to plain text before being shown on screen.
- **Why:** Previously, only `<` characters were cleaned in the search popup. Cleaning all special characters ensures unexpected symbols in an item name or path can never break the page or run unwanted browser code.

## 4. Added cooldown limits on sign-ups, bookings, and payments
- **What changed:** Added a shared cooldown checker (`rate_limit_check()` in `lib/helpers.php`) and applied it to:
  - Public account sign-up (`register.php` — max 5 attempts per 10 minutes per visitor)
  - Online payment starts (`customer/pay.php` — max 10 per 10 minutes per customer)
  - Upholstery bookings (`customer/book.php` — max 5 per 10 minutes per customer)
  - Furniture orders & rental bookings (`customer/place_order.php`, `customer/reserve.php` — max 10 per 10 minutes per customer)
- **Why:** Without cooldowns, an automated script could flood the site with fake accounts or repeatedly trigger paid emails, text messages, and payment links.

## 5. Protected the "Log out" button against silent sign-outs
- **What changed:** Changed `logout.php` so it only logs a user out when clicked through a real DARA button (with a hidden security token), rather than simply visiting a web link. Updated all Log out buttons across the navbar, sidebar, profile, and login pages.
- **Why:** Previously, another website could quietly sign a staff member or customer out of DARA just by loading `/logout.php` in the background.

## 6. Added safer startup and secret-file rules
- **What changed:**
  - Updated `.gitignore` to also ignore `.env` files and private `storage/damage_photos/` uploads.
  - Added a startup safety check in `config.example.php` that stops the live site from running if someone forgets to replace the default local database password (`dara_secret`).
- **Why:** Prevents accidental uploads of secret files to GitHub and ensures the live site never runs with a well-known default password.

## 7. Strengthened passwords and sign-up session timers
- **What changed:** Raised the minimum password length from 6 to 8 characters on both sign-up (`register.php`) and password changes (`profile.php`), and started the 30-minute inactivity timer immediately upon sign-up.
- **Why:** 8-character passwords are much harder to guess, and starting the inactivity timer right away ensures new sessions follow the same auto-logout rule as logins.

## 8. Locked down exact Python package versions
- **What changed:** Added `ai/requirements.txt` listing the exact tested versions of the four Python libraries used by the demand forecast (`xgboost`, `pandas`, `scikit-learn`, `psycopg2-binary`).
- **Why:** Locking exact versions prevents an update from silently installing an untested or unexpected version when setting up another computer.

## 9. OWASP Top 10:2025 layer (v4.4)
- **Only our own scripts can run:** a Content-Security-Policy with a new random code on every page (`lib/security.php`). If someone manages to put a script in a page, the browser refuses to run it. All buttons with code written inside the HTML were changed to fit this rule.
- **Nothing loads from other websites, except the home page video:** the 3D viewer (Three.js) and the fonts are now files in this project.
- **Harder to guess passwords:** besides the 5 tries per device, there is a limit for one account from all devices (20 in 15 minutes) and for one address trying many accounts (40 in 15 minutes). Easy passwords such as "password123" are refused for new accounts and password changes. The bcrypt setting is higher, and older accounts are upgraded at their next log in.
- **Changing the password logs out all other devices.** Every log in also ends after 12 hours.
- **Security page for the admin:** log ins, wrong passwords, blocked attempts and account changes. The menu shows how many warnings there were in the last 24 hours.
- **Forms sent from another website are blocked,** also when the hidden token is known.
- **Errors show one plain page.** The details go only to the server log. `APP_DEBUG` is now off by default.
- **The Docker database can be opened only on the same computer.** Before, any device on the same WiFi could try it with the known password.
- **HTTPS stays on:** on a site with HTTPS, the browser is told to never use plain HTTP again (HSTS).
