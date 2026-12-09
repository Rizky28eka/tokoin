<div align="right">

**English** · [Bahasa Indonesia](README.id.md)

</div>

# Tokoin: point of sale, stock and credit book for a corner shop, with a WhatsApp catalogue

[![Vue.js](https://img.shields.io/badge/Vue.js-4FC08D?style=flat-square&logo=vuedotjs&logoColor=white)](#tech-stack)
[![Laravel](https://img.shields.io/badge/Laravel-FF2D20?style=flat-square&logo=laravel&logoColor=white)](#tech-stack)
[![MySQL](https://img.shields.io/badge/MySQL-4479A1?style=flat-square&logo=mysql&logoColor=white)](#tech-stack)
[![WhatsApp](https://img.shields.io/badge/WhatsApp-25D366?style=flat-square&logo=whatsapp&logoColor=white)](#tech-stack)

Tokoin helps a corner-shop owner record sales, keep stock and collect customers' credit (*kasbon*), without depending on the internet. The owner scans barcodes with the phone camera, enters price or quantity, and closes the sale; stock drops automatically. Credit sales go into the customer's credit book. When signal is available the data syncs to the server and the customer catalogue updates. Customers can browse the catalogue and order through WhatsApp.

**Product form:** a progressive web app (PWA) installed on the owner's phone or tablet that works offline, with a light catalogue page for customers. The owners use ordinary Android devices, so a PWA fits better than an app that must be installed from a store.

## Table of contents

- [Background](#background)
- [Roles and permissions](#roles-and-permissions)
- [Features](#features)
- [Benefits](#benefits)
- [Design reference](#design-reference)
- [Architecture](#architecture)
- [Tech stack](#tech-stack)
- [Data model](#data-model)
- [Key flows](#key-flows)
- [Security and reliability](#security-and-reliability)
- [Testing](#testing)
- [Development phases](#development-phases)
- [Customization](#customization)
- [Status](#status)
- [Getting started](#getting-started)
- [Author](#author)

## Background

Corner shops record in a notebook: stock is not tracked, an item running out is noticed only when a customer asks, and customers' credit is forgotten or disputed. Many cashier apps are too complicated or need constant internet.

Small shops need a few features used every day and very reliable: barcode scanning, change calculation, low-stock warnings and a tidy credit book.

## Roles and permissions

One client per installation, not multi-tenant. Roles are access control inside one shop, enforced on the server. Hiding a menu in the app is never the control.

| Role | Who | Can | Cannot |
| --- | --- | --- | --- |
| **Owner** | The shop owner | Everything: prices, purchase costs, margin, reports, users, devices, approvals, voids, write-offs, backups, settings | Delete the audit log |
| **Manager** | A trusted family member or head cashier (optional) | Sell, receive stock, run stocktakes, approve discounts and voids under the owner's limits, view daily reports, manage credit customers | Change purchase costs, manage users and devices, write off credit, change settings |
| **Cashier** | Staff at the counter | Sell, hold and resume carts, take payments and credit within limits, print and share receipts, open and close their own shift, look up stock | See purchase costs or margin, void or discount beyond the limit without a manager PIN, edit stock, see other cashiers' shifts |
| **Stock clerk** | Staff who receive goods | Receive goods, adjust stock with a reason, run stocktakes, print labels, view supplier debts | Sell, see sales reports, see customer credit |
| **Customer** (no login) | Anyone with the catalogue link | Browse the catalogue, see availability, send an order over WhatsApp | See purchase costs, stock counts (only "available" or "sold out"), or other customers' data |

Sensitive actions (void, over-limit discount, price override, credit above limit, write-off, stock adjustment above a value) require the owner's or manager's PIN and are always written to the audit log with who, what, why and when.

## Features

**Cashier**
- Barcode scanning with the camera or a USB scanner; items without a barcode are found by name, code or favourite buttons, and by voice-free quick search that tolerates typos.
- A cart with quantity, units and conversion (1 carton = 12 packs = 144 pcs), tiered prices (retail, wholesale by minimum quantity) and customer-group prices (member, reseller).
- Hold and resume several carts at once, so the cashier can serve the next customer while one fetches something.
- Discounts per line and per cart, in percent or rupiah, with a limit per role; above the limit a manager PIN is needed. Promo rules: buy X get Y, bundle price, time-of-day price, minimum-spend discount; promos never stack unless the rule says so, and the winning rule is shown on the receipt.
- Rounding to the nearest Rp 100 or Rp 500 by a configured policy, with the rounding difference recorded as its own line.
- Split payment across cash, QRIS and credit in one sale; quick-cash buttons, change calculation, and an overpayment that can be kept as customer balance.
- Receipts as a thermal ticket (ESC/POS over Bluetooth), PDF or a WhatsApp message; a reprint is marked as a copy.
- Returns and exchanges against the original receipt within a set number of days, partial or full, refunded by the original payment method or as store credit; returned stock goes back with a condition (resellable or damaged).
- Voids only before closing the shift and with a PIN; after that a return is the only path.
- Shifts: opening float, cash in and out with a reason (for example paying a delivery driver), a blind closing count, and the variance recorded against the cashier.
- Offline first: every sale is saved on the device with a unique, idempotent receipt number per device (for example `TKN-A3-20261209-0007`), so two devices never clash and a repeated upload never records a sale twice.

**Stock**
- Items with several barcodes, units, categories and a primary supplier; own internal EAN-13 labels can be generated and printed for loose goods.
- Batches with expiry dates and first-expired-first-out picking; expired batches are blocked from sale and listed for write-off.
- Goods receipt against a supplier invoice, with moving-average purchase cost per item; a cost increase above a threshold raises a margin alert and suggests a new selling price.
- Stocktake sessions (blind count by shelf), with differences posted only after the owner reviews them; every adjustment needs a reason (damaged, expired, lost, found).
- Minimum stock per item, plus a suggested purchase list by supplier computed from the last 28 days of sales and the supplier's lead time.
- Supplier debts: invoices with due dates, partial payments, returns to supplier and a payables ageing view.
- Negative stock is allowed only when offline sales arrive late, and is flagged until reconciled.

**Customer credit (kasbon)**
- A ledger per customer where every movement has a counter-entry, so a balance is always explainable.
- A credit limit and a due date per sale; sales over the limit need an approval; customers past due can be blocked.
- Payments are allocated to the oldest sale first; partial payments, advance payments and write-offs (owner only, with a reason) are supported.
- Ageing buckets (current, 1-7, 8-30, over 30 days), a printable or WhatsApp statement per customer and one-tap reminders sent by the owner, never automatically.
- No interest or penalties are calculated by the system; the shop's own rules are out of scope.

**Catalogue and online orders**
- A shareable public catalogue with categories, search, photos and "available" or "sold out" status; internal stock numbers are never shown.
- A customer builds a basket and sends it over WhatsApp with the message pre-composed; the order lands in the owner's inbox.
- Order inbox: new, confirmed, packed, ready or delivered, cancelled; stock is reserved on confirmation and released if the order is cancelled or not collected in time.
- Pickup time slots and delivery zones with a fee; a confirmed order can become a sale in one tap.

**Reports and insights**
- Daily and monthly sales, gross margin per item and category, best and slow sellers, dead stock, cashier performance and cash variance, outstanding credit, stock valuation and supplier payables.
- An end-of-day summary the owner can send to their own WhatsApp; CSV and PDF export.

**Administration**
- Device registration with revocation; a lost phone loses access at its next sync, and local data is encrypted.
- Item import from CSV with a preview, per-row validation and a failed-rows report; re-importing does not duplicate items.
- Daily backup with retention, and a documented restore.
- An immutable audit log filtered by user, action and date.

## Benefits

**For the client:** stock and credit under control, margin visible, and the shop keeps running when the internet is down.

**For end users:** customers see which items are available and order without asking one by one.

## Design reference

Follows two images. First `../../refrensi-design/web/dashboard/dashboard-confidency-order-queue.png`: a grouped sidebar (Command, Commerce, Finance, Platform) with a white active item, six "Quick Stats" cards with big numbers and green and red delta arrows, status tabs above a table (All, Unfulfilled, Processing, Fulfilled, Refunded, On Hold), a search field, a table with coloured status chips (Paid green, Unfulfilled yellow, Refunded red), a channel column, pagination and a single purple accent button ("New Order"). Second `../../refrensi-design/mobile/mobile-furnivo-furniture-store.png`: a two-column catalogue titled "Discover products", search and filter icons, category chips (the active one black), white product cards with the price under the name and a round black arrow button, and a detail screen with a wide black pill button. Borrowed: the owner dashboard on a tablet or wide screen uses Quick Stats (today's sales, transactions, low stock, outstanding credit) and a status-tabbed transaction table with Paid, Credit and Voided chips; the customer catalogue uses two-column cards with category chips and a black pill "Order via WhatsApp" button. A style reference, not a copy.

## Architecture

```mermaid
flowchart LR
    A["PWA (Vue)<br/>IndexedDB: items, sales, credit"] -- "sync when online" --> B["Laravel"]
    B --> C[("MySQL")]
    B --> D["Public catalogue page"]
    B --> E["QRIS adapter"]
    F["Camera"] --> G["Barcode scanner<br/>in the browser"] --> A
```

## Tech stack

The user is a shop owner with an ordinary Android phone, unstable signal and cheap hosting. The camera is used for barcodes, so a PWA with local storage.

| Layer | Technology | Why |
| --- | --- | --- |
| App | Vue 3 as a PWA | Installs from the browser with no app store and is light on ordinary phones. |
| Local storage | IndexedDB through Dexie | Sales and stock stay available offline. |
| Barcode | BarcodeDetector API with a ZXing fallback | Fast scanning, with a fallback for browsers that do not support it yet. |
| Backend | Laravel with PHP | Cheap, common PHP hosting for small businesses, with many built-ins for CRUD and reports. |
| Database | MySQL, one database per client | Available on almost every cheap host. Not multi-tenant. |
| Payment | Static QRIS through an adapter | Can be switched off by configuration. |
| Messages | WhatsApp links (wa.me) | No paid API; the owner does the sending. |

## Data model

User, Role, Device, Shift, CashMovement, Item, ItemBarcode, Unit, UnitConversion, Category, PriceTier, CustomerGroup, Promo, Supplier, PurchaseInvoice, PurchaseItem, Batch, StockMovement, Stocktake, StocktakeLine, Sale, SaleLine, Payment, Return, Customer, LedgerEntry, CreditLimit, WriteOff, Order, OrderLine, DeliveryZone, SyncOperation, AuditLog.

## Key flows

- **Sale:** scan items, apply promos and discounts, choose payment (cash, QRIS, credit, split), reduce stock by FEFO, issue the receipt, queue for sync. A sale is `draft`, `held`, `paid` or `on credit`, then `completed`; `void` is allowed only before the shift closes.
- **Return:** find the original receipt, pick lines and quantities, choose refund method, restock with a condition, post the reversing entries.
- **Credit:** `open`, `partly paid`, `settled`, or `written off`; a payment is allocated oldest-first.
- **Goods receipt:** invoice entered, batches and expiry recorded, cost updated, margin alert checked, supplier debt created.
- **Online order:** `new`, `confirmed` (stock reserved), `packed`, `ready` or `delivered`, `completed`; branches `cancelled` and `expired` release the reservation.
- **Sync:** `queued`, `sent`, `acknowledged`; a duplicate upload is ignored by its idempotency key, and a stock conflict is flagged for review, never silently overwritten.
- **Shift:** `open`, `closing` (blind count), `closed` with the variance, then locked.

## Security and reliability

- Authorisation is checked on the server for every request; roles and limits come from the server, not from the app.
- PINs are hashed and rate limited; repeated wrong PINs lock that user for a while and alert the owner.
- Money is stored as integer rupiah, never floating point.
- Sync is idempotent per operation, and a sale or stock movement cannot be lost if the app is closed mid-process.
- The audit log is append-only: void, discount override, price change, stock adjustment, write-off, role and device changes.
- Local data on a device is encrypted, and a revoked device is wiped at its next contact.
- Public catalogue pages are rate limited and expose no internal stock, cost or customer data.
- Daily encrypted backup with retention, and a restore that is actually tested.

## Testing

- Unit tests for cart totals (tiered prices, units, promos, rounding), return maths, FEFO picking, moving-average cost, credit allocation and ageing.
- Property tests for the ledger: total debits equal total credits, and replaying the same operations in any order gives the same balances.
- Concurrency tests: two devices selling the last item, two cashiers closing the same shift, and a duplicate sync upload.
- Offline tests: hours of sales with no network, then sync, including a device that was revoked meanwhile.
- Permission tests for every role against every sensitive endpoint.
- Device tests: barcode scanning in low light, a Bluetooth printer that disconnects mid-receipt, and full local storage.
- Backup and restore test on a copy of real-shaped data.

## Development phases

1. Offline cashier with items, units and prices.
2. Payments, receipts, shifts and returns.
3. Stock: receiving, batches, stocktake and purchase suggestions.
4. Customer credit and supplier debts.
5. Online catalogue and the order inbox.
6. Reports, backups, device management and hardening.

## Customization

Shop name, logo and colours; units and conversions; price tiers and customer groups; rounding policy; discount limits per role; credit limits and due-day defaults; return window; expiry warning days; delivery zones and fees; WhatsApp number and message templates; and receipt content and width, all through configuration.

## Status

The project skeleton is installed and builds: a Laravel API (`backend/`) and a Vue PWA (`frontend/`) with passing starter tests and CI. Features are not implemented yet.

## Getting started

### Requirements

- PHP 8.4+ and Composer
- Node.js 24+ and npm
- SQLite (default for development) or MySQL 8.4+ (production)

### 1. Backend (API)

```bash
cd backend
composer install
cp .env.example .env
php artisan key:generate
touch database/database.sqlite
php artisan migrate
php artisan serve          # http://127.0.0.1:8000  (health check: /up)
```

For MySQL, set `DB_CONNECTION=mysql`, `DB_HOST`, `DB_PORT`, `DB_DATABASE`, `DB_USERNAME` and `DB_PASSWORD` in `.env`, create the database, then run `php artisan migrate`.

### 2. Frontend (PWA)

```bash
cd frontend
npm install
npm run dev                # http://localhost:5173, /api is proxied to port 8000
```

Set `API_PROXY_TARGET` to point the dev proxy at another API address.

### Tests

```bash
cd backend && php artisan test
cd frontend && npm test && npm run build
```

### Deployment

Build the PWA with `npm run build` and serve `frontend/dist` as static files; run the API with PHP-FPM behind Nginx and a MySQL database. Containerisation is done by hand on the VPS and is not part of this repository.

## Author

**Rizky Eka Haryadi**  
[GitHub](https://github.com/Rizky28eka) · [LinkedIn](https://www.linkedin.com/in/rizky28eka/) · [Portfolio](https://heyeka.io)
