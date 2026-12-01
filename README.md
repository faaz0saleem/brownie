# 🍫 Fudgio

## Free admin order alerts

Open the admin dashboard, sign in, and select **Enable order alerts**. Allow browser notifications if prompted, then use **Test sound** to check your volume. New orders are checked every 20 seconds and automatically appear in the orders table, with a persistent notice, a tab-title badge, a chime and a browser notification where supported. Old orders on the initial load do not trigger alerts. Logout stops the checks.

**Keep the admin tab open and signed in.** Background tabs and phone browsers may pause checks; these are not SMS or closed-browser push alerts. After reopening the page, tap **Test sound** to unlock audio again. No paid service, phone number, API key or SMS subscription is needed. Notification previews do not include customer contact details. Run `npm run test:alerts` for the alert tests.

## Discount codes

Admin → **Discount codes** makes codes that take a percentage or a fixed amount off the brownies, or make delivery free. Each code can have a minimum order, a total number of uses, one use per customer (matched by phone number) and a last day. Customers type the code in the cart or at checkout, or open its 🔗 link (`fudgio.com/?code=CODE`) and it applies itself. The server checks the code again when the order is placed, so a code that ran out a second ago cannot be used, and a cancelled order gives its use back. Orders, the CSV export and the owner's order email show the code and the discount.

## Creators (referral program)

Anyone can join at **fudgio.com/creators**. Signing up gives them their own code and link (`fudgio.com/?ref=CODE`): their audience gets **5% off** and they earn **10% of each order** placed with it (the brownies after the discount, not the delivery fee). Their dashboard shows link visits, orders (without customer details), pending and earned commission, payouts and their payout details. Commission only counts once an order is **Delivered**; cancelled orders earn nothing. A creator cannot use their own code.

Admin → **Creators** lists every creator with their sales and what you owe them. **Edit deal** changes one creator's discount, commission, code or status; **Program settings** changes the deal for new sign-ups (or, with *Save and apply to every creator*, for everyone), whether new creators need your approval, and the minimum payout. Whenever a creator's deal changes they are emailed and see a **pop-up on their dashboard** listing what changed, with your optional message, until they press *Got it*. Orders already placed keep the commission they were placed at. **Pay** records a payout (and emails them); **View** shows their orders and payouts. Pausing a creator stops their code at once.

Both pages need the **Discount codes & creators** permission for staff.

## Contact messages

The contact form saves each message in the admin (**Messages**, with a count of ones waiting for a reply) and emails it to `ORDER_NOTIFY_TO`. If the server cannot take it, the visitor is offered a direct email link instead.

## Admin users and permissions

The main admin password (`ADMIN_TOKEN`) is the **owner** account and can do everything. To give other people access, sign in as the owner and open **Admin users**:

1. Type their name, set a password (at least 8 characters, or press **Make one**) and tick what they may see: Dashboard, Orders, Delete orders, Products & stock, Customers (and contact messages), Discount codes & creators, Store settings.
2. Tell them their password yourself. Nothing is emailed.

On `admin.fudgio.com` everyone picks their name from the **Who are you?** list, enters their own password and sees only the sections ticked for them. The server checks the same permissions on every request, so a hidden section cannot be reached by calling the API directly. Only the owner can add, edit, turn off or delete admins, or rename the owner entry in the list.

- Changing someone's sections takes effect straight away; their open admin reloads with the new set.
- A new password, **Turn off** or **Delete** signs that person out on every device. Turned-off admins leave the sign-in list until turned back on.
- Changing `ADMIN_TOKEN` signs the owner out everywhere; staff stay signed in.
- Sign-in is limited to 20 attempts per device per 15 minutes, and 20 wrong passwords per account per hour.

## When orders stop

The admin shows a red **"Customers cannot order right now"** card (or an orange one for smaller problems) whenever something is blocking sales: the store set to closed, products sold out or running low, the SMS service failing, or visitors arriving but nobody ordering for three days. It has one-click **Open the store** and **Restock all** buttons. The sign-in page says so when the database itself cannot be reached.

Checkout keeps working when parts of it fail:
- **SMS gateway down or out of credit** — customers are let through on the security image (as when SMS is off), and the admin warns you.
- **No GD image library on the server** — the security image is drawn as SVG instead of refusing every checkout.
- **Server trouble** — customers are told to try again or call **+92 316 4286424** instead of being stuck.

## Ready for busy days

Tested with 200 people browsing at once and 100 orders arriving at the same moment:

- Store pages are static files; each page asks the API for the products, the store settings and a visit count. Products and settings are kept for 10 seconds and served without touching the database, product photos are separate image files browsers keep for a year, and the API no longer starts a PHP session for anonymous visitors.
- Database setup (tables, indexes, migrations) runs once per version instead of on every request. SQLite runs in WAL mode so reading never waits for an order being saved.
- An order is saved in one transaction: stock is taken only where enough is left, order numbers cannot repeat, and two people cannot buy the last box. A checkout retried after a dropped connection returns the same order instead of placing a second one.
- The admin counts visits in the database rather than loading them all, and its new-order check downloads a 70-byte fingerprint instead of every order every 20 seconds.
- Runs on SQLite (default), MySQL (`DB_HOST`) or PostgreSQL / Supabase (`DATABASE_URL`) — see [DEPLOY.md](DEPLOY.md). `/api/health` says which, and says plainly if the database cannot be reached.

A professional, SEO-ready **brownie e-commerce store** with a fully separate **admin dashboard**.
Cash on Delivery only. User accounts with auto-login, order tracking, and a MySQL
(Google Cloud SQL) database — with a zero-config local fallback so it runs anywhere.

- **Storefront** → `fudgio.com` (default port `4000`)
- **Admin** → `admin.fudgio.com` (default port `3000`) — private, never linked from the store

## ✨ Features

### Storefront
- Beautiful gradient landing page, multi-page site (Home, Menu, Product, About, FAQ, Contact, Track, Account, Privacy, Terms)
- **Server-rendered HTML + SEO**: per-page titles/descriptions, Open Graph, Twitter cards, JSON-LD (Bakery + Product), `robots.txt`, `sitemap.xml`, canonical URLs
- Three signature flavours — **Classic Chocolate, Nutty Delight, Salted Caramel** — from a secret small-batch recipe
- **Nut-allergy warning** on Nutty Delight (badge on cards + prominent warning on the product page)
- Box-size + quantity selection, slide-out cart, free delivery over a threshold
- **Cash on Delivery** checkout (COD is the only payment method, everywhere)
- **User accounts**: email + password *and* Google sign-in, with **auto-login** on return visits (signed session cookie)
- **Order tracking**: signed-in order history with a status timeline, plus a public “track by order number + phone” page
- Custom SVG favicon/logo and a generated social share image

### Admin dashboard (private)
- Each admin signs in with their own name and password; the owner decides which sections each one sees, and the API enforces it
- **Analytics**: revenue, orders, brownies sold, customers, avg order value, out-of-stock, in-progress; 14-day sales chart; best-sellers; orders-by-city; status pipeline; low-stock alerts
- **Orders**: every store order lands here with customer, location & items — advance status (Pending → Confirmed → Baking → Out for Delivery → Delivered) or cancel (auto-restocks). Customers see updates instantly.
- **Products & stock**: **upload brownie photos** (auto-compressed), edit price/stock, mark out of stock, hide/show, add products, per-product units-sold & revenue
- **Customers**: everyone who ordered or registered, with contact, city, address, order count & lifetime spend

## 🚀 Run locally

```bash
npm install
cp .env.example .env      # optional for local dev — JSON store is used if no DB is set
npm start                 # shop → http://localhost:4000   admin → http://localhost:3000
```

Default admin password is `fudgio-admin` (change `ADMIN_TOKEN` in `.env`).

Run them separately (as in production):
```bash
npm run shop     # storefront only
npm run admin    # admin only
```

## 🗄️ Database

Fudgio talks to storage through one interface with two interchangeable drivers:

- **MySQL** (Google Cloud SQL) — used automatically when `DB_HOST` is set in `.env`. Tables are created on first boot.
- **JSON file** (`data/db.json`) — the zero-config fallback for local development.

No credentials are ever hardcoded — everything comes from environment variables. See `.env.example`.

## 🔔 Order notifications

Every new order can alert you instantly:
- **Email** — set `SMTP_*` and `ORDER_NOTIFY_TO` in `.env` (works with Gmail app passwords, Zoho, Mailgun, SendGrid…).
- **Webhook** — set `ORDER_WEBHOOK_URL` to POST each order as JSON (point it at a WhatsApp Cloud API relay, Zapier/Make, n8n, Slack or Discord).

If neither is set, orders still always appear in the admin dashboard; the app just logs a reminder. Notifications never block or break order placement.

## 🌐 Going live

Full production setup — Hostinger/VPS, Nginx for the two subdomains, PM2, Cloud SQL,
Google OAuth, SSL — and a **complete go-live checklist** is in **[DEPLOY.md](DEPLOY.md)**.

## 🗂️ Project structure
```
src/
  config.js            env-driven config (no secrets in code)
  data/
    index.js           driver selector
    json-store.js      JSON fallback driver
    mysql-store.js     MySQL / Cloud SQL driver
  service.js           business logic (orders, stock, analytics)
  auth.js              password hashing, sessions, Google OAuth
  layout.js            SSR layout (SEO head, header, footer)
  pages.js             server-rendered page content
  seed.js              seeds the 3 flavours
  server-shop.js       storefront (fudgio.com)
  server-admin.js      admin (admin.fudgio.com)
  start.js             runs both (local dev)
public/                storefront assets (css, js, favicon, og-image)
admin/                 admin dashboard (separate app)
```

Made with 💛 and a lot of chocolate.
