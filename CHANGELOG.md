# DARA versions

## v4.6 (December 23, 2026)
- New menu on small screens: it fills the page with large centered links. No boxes, labels or dots.
- Fixed: on small screens, the search, account and menu icons jumped to the left while scrolling.
- Event rentals on small screens: arrows on both sides of the photo. Swiping still works.

## v4.5 (December 23, 2026)
- Short README that only explains the site. The setup steps, test accounts and OWASP table are now in `docs/SETUP.md`.

## v4.4 (December 23, 2026)
- Customer pages redesigned: My Orders, My Rentals, Appointments, Reserve and the product page. No boxes, pills or small capital labels.
- My Orders and My Rentals show each step, for example Ordered, In the workshop, Ready for pickup, Picked up.
- Rentals are only on My Rentals. Before, they were also listed on My Orders.
- Reserve: the number of pieces left changes with the dates, and everything stays filled in when something is wrong.
- Fixed: "Pay 50% down payment" was offered again after it was paid.
- Fixed: the message after an order showed "&#8369;" instead of the peso sign.
- Security layer for the OWASP Top 10:2025. The full list is in `docs/SETUP.md` and `docs/SECURITY_CHANGES.md`.
- New Security page for the admin: log ins, wrong passwords, blocked attempts and account changes, with a warning count in the menu.
- Only our own scripts can run on a page, and nothing is loaded from other websites except the home page video.
- Password guessing is slowed down per device, per account and per address. Easy passwords are refused.
- Changing a password logs out all other devices.
- The Docker database can be opened only on the same computer, and error details are off by default.

## v4.3 (December 23, 2026)
- API keys are now read from a private `.env` file. Copy `.env.example` to start. Before, they had to be typed in `docker-compose.yml`, which is uploaded to GitHub.
- Added `.gitattributes`, so the site still starts in Docker after someone clones the project on Windows.
- README: short steps to run the project with Docker, and the full list of database files.

## v4.2 (December 23, 2026)
- Delivery staff pages redesigned: Dashboard, Trips and one trip. The list shows the customer, address, items, date and the money to collect.
- One trip now has clear steps: Start delivery, then Delivered or "Can't deliver" with a reason. The two separate status forms are gone.
- Fixed: when the driver received the cash, no payment was saved and the order stayed unpaid. Now the payment and a receipt number are saved.
- Fixed: a failed delivery could not get a new date. The driver can now try again on another day.
- Fixed: drivers saw the trips of other drivers in the list but could not open them. They now see only their own.
- Customers now see "Scheduled" and "Out for delivery" on their order. Before, it stayed on "Pending".
- Upholstery worker: the page is now called Jobs, and it also shows the approved bookings with what the customer asked for.

## v4.1 (December 23, 2026)
- All inventory staff pages redesigned: Dashboard, Materials and one material. Their menu now says "Catalog", the same as for the other staff.
- New "Add material" button. Before, there was no way to add a material in the system.
- The minimum of a material can now be changed. The warning for low stock uses it.
- Stock history of a material shows the booking or item it was used for.
- The dashboard shows the latest stock changes of items and materials.
- Fixed: hidden items and samples are no longer counted as low stock. The number is now the same on every page.

## v4.0 (December 23, 2026)
- "New sale" is now called "Walk-in sale". It is only for people who buy in the shop. Online orders are still recorded by the system.
- Walk-in sale: staff can type the name of a new customer. No account or email is needed, and the mobile number is optional.
- The same name and mobile number is not added twice.

## v3.9 (December 23, 2026)
- All sales staff pages redesigned: Dashboard, Reservations, Orders, Walk-in sale, one reservation and one order.
- New "Picked up" button on orders that are ready and paid. Before, orders paid online early stayed on "Ready for pickup" and were not counted in reports.
- Fixed: cancelled and failed orders are no longer counted as unpaid, for sales staff and for the admin.
- New sale: the customer and item must be chosen. Before, the first customer in the list was picked by default. If something is wrong, what you typed stays in the form.
- Rental returns: typing the damaged pieces fills in the good pieces, and missing pieces are shown. The late fee can be added with one click.
- The delivery form shows only on delivery orders. The type of payment is chosen automatically.
- Catalog is now in the sales menu.

## v3.8 (December 23, 2026)
- All remaining admin pages redesigned: Add item, Edit item, Stock, one appointment, one user, My account and the search window.
- Fixed: items could not be added or edited. The database refused the "for sale" and "hidden" settings, so nothing was saved.
- Add item: if something is wrong, what you typed stays in the form. A missing price is caught before sending.
- View shop now shows the shop exactly as customers see it, with a "Back to dashboard" link. The Upholstery page opens for staff too.
- "No access", "Not found" and expired forms show a normal page with a button, instead of plain text.

## v3.7 (December 22, 2026)
- Catalog, Appointments, Production, Reports and Users redesigned to match the dashboard: icons, plain rows, no boxes.
- The small lines above and below page titles are gone from all staff pages.
- Reports: one sales table for both shops, and a cleaner printout with a title and page numbers. Each section can be printed alone.
- Fixed: "last 12 months" sales in Reports added only 11 months.
- Fixed: the temporary password of a new account now stays on screen until it is closed.
- Fixed: the Materials button in Catalog gave the admin a "no access" page. Only inventory staff see it now.

## v3.6 (December 22, 2026)
- New admin dashboard: icons, plain text and no boxes. The colored side line, labels and extra charts are gone.
- Ask AI is now a round chat button in the bottom right corner. Point at it or click it to ask.
- The chat answers common shop questions from the database, even without a Gemini key.
- Forecast: rentals show how many times each piece is rented, instead of "Restock". Items for sale still show how many more to make.
- New staff menu for all staff pages. Only the page you are on is highlighted.
- Messages like "Welcome back" are a dark bar at the top center, with no colored side line.

## v3.5 (December 22, 2026)
- New log in and sign up pages: full height photo on the left, plain form on the right.
- The slogans, icon lists and extra lines of text are gone. The form fields and checks are the same.

## v3.4 (December 22, 2026)
- The hero video and photo links fill the first screen exactly at any size, with no empty strip below.

## v3.3 (December 22, 2026)
- Three photo links under the hero video: furniture, rentals, upholstery. They replace the text links and the info line.
- Top bar slightly bigger than in v3.2.

## v3.2 (December 22, 2026)
- Slimmer top bar, with the logo and Log in closer to the menu.
- Shorter hero video, so the next section shows on the first screen.
- The two shop cards rise into place side by side.
- Location, opening hours and phone number at the bottom of the hero.

## v3.1 (December 22, 2026)
- Boxes replaced by plain links: bold text with a line under it. Tabs and filters are plain text too.
- Buying, booking and sending keep one solid button with square corners.
- "Pause video" label removed from the hero.
- Browser tab shows only the page name, like "Products".
- Search results show the peso sign correctly.
- Long dashes changed to simple dashes on every page.

## v3.0 (December 22, 2026)
- Original page layout, with short plain text and everything centered.
- Hero video of a craftsman at work. `assets/motion/hero.mp4` is used if it exists.
- Lenis smooth scroll and GSAP scroll animation on Home, Products, Rentals, item and Upholstery pages.
- 3D armchair on the Upholstery page.
- Signed-out visitors can open the Upholstery page. Sending a request still needs an account.
- Products and Rentals filters update without reloading the page.
- Headings back to a normal size.
- Docker: the site opens on http://localhost:8081, and the build downloads less and retries.

## v2.0 (December 22, 2026)
- First redesign, for signed-out visitors only, with a new layout. Replaced by v3.0.

## v1.0
- Original site.
