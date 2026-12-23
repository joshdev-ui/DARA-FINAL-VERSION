# DARA Software Versions — the one authoritative list

Copy these into thesis documentation (Software / Development Tools section).
Every number below was read from the team's actual development machine on
**September 29, 2026**. If a number here and a number in the paper ever
disagree, this file wins — fix the paper.

## Verified versions

| Tool | Version to write | Checked |
|---|---|---|
| HTML | HTML 5.2 (W3C Recommendation) | standard |
| CSS | CSS Level 3 (W3C) | standard |
| JavaScript | ECMAScript 2015 (ES6) | standard |
| PHP | 8.5.7 | 2026-09-29 |
| PostgreSQL | 18.4 | 2026-09-29 |
| Google Chrome | 158.0.8127.36 | 2026-11-23 (auto-updated; was 154.0.8037.58 in Sept — browsers update themselves, so re-check before submission) |
| Microsoft Edge | 154.0.4258.37 | 2026-09-29 |
| Visual Studio Code | 1.132.0 | 2026-09-29 |
| Git | 2.47.0 | 2026-09-29 |
| Python | 3.12.10 | 2026-09-29 |
| Node.js (design workflow only) | 24.16.0 | 2026-09-29 |
| pnpm (design workflow only) | 12.5.1 | 2026-09-29 |
| Composer | 2.8.12 | 2026-09-29 |
| Semaphore SMS API | v4 (`api.semaphore.co/api/v4`) | 2026-09-29 |
| Brevo Email API | v3 (`api.brevo.com/v3/smtp/email`) | 2026-11-24 |
| PayMongo Payments API | v1 (`api.paymongo.com/v1`), test mode | 2026-11-24 |
| XGBoost | 3.4.1 | 2026-10-18 |
| scikit-learn | 1.9.1 | 2026-10-18 |
| pandas | 3.0.6 | 2026-10-18 |
| psycopg2 | 2.9.13 | 2026-10-18 |
| Three.js (3D product viewer, front-end library) | 0.170.0 (r170), loaded from jsDelivr | 2026-11-26 |
| Three.js (Upholstery page) | 0.170.0 (r170), stored in `assets/motion/vendor` | 2026-12-22 |
| GSAP with ScrollTrigger, SplitText, Flip (animation) | 3.15.1, stored in `assets/motion/vendor` | 2026-12-22 |
| Lenis (smooth scroll) | 1.3.32, stored in `assets/motion/vendor` | 2026-12-22 |

## To fill in when installed (leave out of the paper until then)

| Tool | Version | How to check when installed |
|---|---|---|
| pgAdmin | ____ | Help → About |

## Why the language rows read the way they do (panel defense)

- **HTML, CSS, and JavaScript are standards, not installed software** — they
  have no setup version number like PHP does. The specific, defensible answer:
  name the exact standard edition (HTML 5.2, CSS Level 3, ECMAScript 2015)
  and point to the browser that renders them (Chrome 154.0.8037.58).
- **HTML 5.2** is the last numbered W3C release; later HTML is a rolling
  "living standard" with no number to cite.
- **ECMAScript 2015** is the official name of the ES6 spec edition.
- **APIs have versions too** — Semaphore's is v4. Citing it looks sharp.

## How to re-check versions (run on the machine in question)

```
php -v                              (or C:\php85\php.exe -v)
psql --version
node -v / npm -v / pnpm -v
python --version
git --version
code --version
```
Browser: Settings → About Chrome/Edge (the version line at the bottom).

## Rule

Before any demo or submission, the machine being used must match this file.
If a teammate's laptop differs, either align the laptop or update this file
and the paper together — never let them drift apart silently.
