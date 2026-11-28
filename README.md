# HIRAD Printing And Technology — Shop Management System

*Good ideas start here.*

PHP/MySQL system for **HIRAD Printing And Technology**: printing, stationery and ICT services, and a shop that **buys and sells electronic devices** (phones, laptops, tablets, printers and accessories) and **books, stationery and printing materials** (textbooks, exercise books, pens, paper, ink and toner). It runs offline on XAMPP; it doesn't use a CDN or need internet.

## Install on your computer (XAMPP)

1. Start **Apache** and **MySQL** in the XAMPP Control Panel.
2. Open **http://localhost/hirad/install.php**. The XAMPP values are already filled in (database `orbittech`). Choose an admin password and click **Install now**.
   Tick "load demo data" if you want sample products, sales, credit sales and loans to practise with.
3. Sign in at **http://localhost/hirad/** with the admin username and password you chose.
   The demo data adds two Sales Staff accounts: `staff / staff123` and `sales / sales123`.

Manual install instead: create the database `orbittech` in phpMyAdmin and import `database.sql` (plus `docs/demo_data.sql` if you want the demo data).
If your MySQL has a password, set it in `config/config.php`.

**Upgrading from Gaadhsiiye Tech or Orbit Tech?** Point `config/db_config.php` (or `config/config.php`) at the old database and open the system: the database is upgraded automatically (version 8). The shop name, tagline and receipt footer change to HIRAD only if they still have the old default wording. Repair jobs are no longer used — the old repair tables are left in the database untouched, technician accounts become Sales Staff, and "spare parts" categories become accessories.

## Put it online (cPanel / hPanel / any PHP hosting)

Requirements: **PHP 8.1 or newer**, **MySQL or MariaDB**, Apache or LiteSpeed (almost all shared hosting).

1. **Create the database.** In the control panel, open **MySQL Databases**:
   create a database (e.g. `abcd_orbittech`) and a user with a strong password, then add the user to the database with **ALL PRIVILEGES**. Write the three values down.
2. **Set the PHP version.** Under **Select PHP Version**, choose 8.1, 8.2 or 8.3 and make sure `pdo_mysql` and `mbstring` are ticked.
3. **Upload.** In **File Manager**, open `public_html` (or a subfolder such as `public_html/shop`), upload the zip of this folder, then right-click → **Extract**. Turn on "Show hidden files" in File Manager and check that the `.htaccess` files are there.
4. **Install.** Open `https://yourdomain.com/install.php` (or `/shop/install.php`). Enter the database name, user and password, and choose **your own admin username and password**. After that the installer locks itself.
5. **Turn on HTTPS.** Under **SSL/TLS Status** (or AutoSSL / Let's Encrypt), activate SSL for your domain. Then open `.htaccess` and remove the `#` from the two "Force HTTPS" lines.
6. **Set up the shop.** Sign in and go to **Shop Settings** to set your phone number, address, payment methods, sales terms and the default number of days for credit sales.

Security that is already set up:
- `.htaccess` blocks web access to `config/`, `pages/`, `components/`, `docs/`, the `.sql` files and the installer lock.
- PHP errors are hidden on the live site (they only show on localhost).
- Session cookies are HTTP-only and use Secure when the site runs on HTTPS.

To move to a new server or change database details, delete `config/installed.lock` and open `install.php` again. Your existing tables are kept.

## Start with your real data (clear the demo data)

If you installed with "load demo data", or practised on the system, clear it before you start selling:

1. Sign in as the administrator and open **Shop Settings → Backup & start fresh**.
2. Click **Download backup (.sql)** and keep the file (it can be imported again in phpMyAdmin).
3. Under **Clear demo data**, type `CLEAR`, enter your password and click **Delete all demo data**.

What is deleted: all products and stock, customers, suppliers, sales, service tickets, payments, purchases, expenses, loans, daily sheets, the activity log and (if ticked) the other user accounts such as `staff` and `sales`.
What is kept: your own admin account, Shop Settings, categories (unless ticked), the services price list and the Walk-in Customer. Service tickets are deleted. Numbering starts again at INV-000001, PUR-000001 and LN-000001.
Before deleting, a backup is always saved automatically in `config/backups/` (not reachable from the web). If that backup cannot be saved, nothing is deleted. Only administrators can use this page, and every use is recorded in the Activity Log.

**Never use Start fresh on a system that already has real sales** (for example the live Gaadhsiiye site).

## Import products & stock from Excel

**Products & Stock → Import from Excel** (admin). Each sheet of the workbook is one supplier invoice:

- At the top: **Supplier**, **Invoice No**, **Date** (YYYY-MM-DD), **Paid by** (Cash, Zaad, eDahab …), **Amount paid** (empty = paid in full).
- Columns: **Product · Category · Unit · Quantity · Total cost · Selling price** (Cost per unit is worked out: total ÷ quantity, kept to 4 decimals so totals match the receipt).
- An optional **Categories** sheet (Category · Department) sets up the category list; tick "Tidy categories" to remove empty categories that are not in the file.

You see a preview first (new / existing products, warnings such as "sells below cost" or "no selling price", totals). Nothing is saved until you click **Import**; a backup is made first. Each invoice becomes a normal purchase from the supplier, paid on the invoice date, so stock, average cost, profit and supplier history are correct. A product with the same name gets its stock increased; an invoice that was imported before is skipped. Download the empty template from the import page.

## Services price list

The system starts with a list of common services (photocopy A4/A3 black & white and colour, printing, scanning, typing, lamination, passport photos, ID cards, binding, ICT jobs) **without prices**. Before you start, open **Copy, Print & Services → Price list** as admin and set your own price (and, if you want profit figures, the cost per unit: paper + toner) for each one. Add, rename or hide services at any time; past tickets keep their names and prices. Staff can still type a price on a ticket if a service has none, and only admins can void a ticket.

## Departments

Every category belongs to one **department**. The department decides where a sale is counted on the Daily Sheet and in the reports:

| Department | Examples |
|---|---|
| **Electronic devices** | Smartphones, feature phones, laptops, tablets, printers & photocopiers (IMEI / serial number and new / used / refurbished are only asked for here) |
| **Electronic accessories** | Chargers, cables, covers, earphones, power banks, flash disks, mice |
| **Books** | Textbooks, story and religious books |
| **Stationery** | Exercise books, pens, pencils, files, calculators, school & office supplies |
| **Printing supplies** | Paper reams, ink bottles, toner, cartridges |
| **Other** | Anything else |

Products can be sold per **piece, box, pack, dozen, ream, set, copy, roll or bottle** — so you can sell a single pen and a box of 50 pens as two products.

## Features

| Area | What it does |
|---|---|
| **Dashboard** | Sales and money received today, profit today (admin), what customers owe (credit sales + loans), low stock, stock value, a 14-day sales & profit chart, sales by department this month, money to collect (due or late), best sellers |
| **Copy, Print & Services** | A separate section for the running services: photocopy, printing, scanning, typing / CV writing, lamination, passport photos, ID cards, binding and ICT services (online applications, e-mail, software installation). Tap a service, set how many pages / copies / photos (quick buttons 5 · 10 · 20 · 50 · 100), take Cash / Zaad / eDahab and print an 80mm receipt (SRV-000001). **History** shows every ticket and how many copies, pages and jobs were done per service; **Price list** (admin) sets the price and optional cost per unit (paper, toner) for profit. Service tickets fill the Daily Sheet's services section automatically and are counted on the Dashboard and in the Profit report |
| **POS / New Sale** | Department and category filters, search by tapping or scan an SKU / barcode. IMEI per device, units, discounts, Cash/Zaad/eDahab/EVC and **sale on credit**: when the customer pays less than the total, choose the customer and the date they promise to pay. Prints an 80mm receipt with the balance, the pay-by date and a signature line |
| **Sales History** | Quick ranges, search by invoice / customer / product / IMEI, filter by department, paid / on credit / overdue, payment method and seller. Totals, items, average sale, received, on credit and profit (admin), sales per department, CSV export (admin) |
| **Loans & Credit** | Two tabs. **Loans (deyn):** money or goods lent out (they owe us) and money the shop borrows (we owe them), each with a number (LN-000001), due date, repayments, printable agreement and WhatsApp reminder. **Credit sales:** every POS invoice not fully paid, with the pay-by date, days late, who owes the most, a WhatsApp reminder and a **Receive** button for instalments. Overdue loans and credit sales show in red and as a count in the menu |
| **Loan Report** (admin) | Money lent and collected, borrowed and paid back, written off, aging of balances, balances by person, plus a credit-sales card (owed now, sold on credit, collected) and the **total owed to the shop** (loans + credit sales) |
| **Buy Stock / Devices** | Buy from a supplier **or buy a used device from a person** (records the seller's ID number and IMEI, prints a purchase agreement). Quantities are in each product's unit. Uses weighted-average cost and can set a new selling price |
| **Products & stock** | Department pills and filters, category, brand / author, model / edition, unit, condition (devices only), cost and selling price, margin %, low-stock alerts, stock adjustments with a reason, CSV export. **Delete all** (admin) clears the whole product list and stock after a backup — keeping or removing the sales & purchase history — so you can enter your own |
| **Customers** | Invoices, total bought, what they owe on sales and on loans, last visit, what departments and products they buy most, items bought from them, and a **New sale** button |
| **Expenses** | Rent, electricity, salaries, printer maintenance and so on, by category |
| **Daily Sheet** | The paper daily sheet inside the system. **Devices**, **Accessories**, **Books**, **Stationery**, **Printing supplies**, **Printing & other services** (photocopy, printing, scanning, typing, lamination), **Commissions** and **Kharashaad** fill in automatically from POS sales and expenses; anything not entered elsewhere is written on the sheet by hand. At closing, count the money in **ZD · ZK · ED · EK · D:H · K:H** (shillings are converted with the day's rate). The sheet shows what the system expects in each account and whether the money is over or short. Prints on A4 |
| **Profit & Sales Report** (admin) | Net profit (sales profit + services/commissions − expenses) with comparison to the previous period, sales and profit by **department**, by **category**, best-selling and most profitable products, sales by staff, top customers, money in & out by payment method, expenses, receivables and payables, daily chart and day-by-day table, CSV export and print |
| **Stock Report** (admin) | Stock value at cost and at selling price per department and category, reorder list with 30-day sales, products **not selling** for 60+ days (money tied up), fast movers and how many days the stock will last, stock bought in the period by department and supplier, full stock list CSV |
| **Global search** | Name, phone, invoice, purchase number, loan number, product / book title, IMEI / serial history |
| **Users & roles** | **Administrator** (everything, incl. profit, reports, users & settings) and **Sales Staff** (sales, copy & print services, customers, loans & credit, daily sheet, expenses). The **Stock** section — Products & Stock, Buy Stock / Devices, Purchase History, Categories and Suppliers — is **for administrators only** and is hidden from Sales Staff |
| **Activity Log** (admin) | Every sign-in, failed sign-in, change, payment, delete, data export and blocked attempt, with user and IP address |
| **Settings** | Shop name, phone, address, currency, payment methods, default days for credit sales, sales terms printed on receipts, receipt footer |

## Security

- **Roles are checked on the server** for every page, action, print and export, so hiding a button is never the only protection.
- **Data exports** (stock list, reports) are for admins only, and every export is recorded in the Activity Log.
- **ID numbers** of people who sell you devices show in full only to admins. Other users see just the last 4 characters.
- **Brute-force protection:** after 5 wrong passwords in 15 minutes the account and that IP address are locked for 15 minutes.
- **Sessions:** users are signed out automatically after inactivity (60 minutes by default; change it in Settings). Changing a password, changing a role or disabling a user signs that user out on **every device immediately**. Admins also have a "Sign out on all devices" button for each user.
- **Passwords** need at least 8 characters with letters and numbers, and are stored as bcrypt hashes.
- Other protection: CSRF tokens on every form, prepared SQL statements, and `no-store` headers so the browser doesn't cache private pages. Search engines are told not to index the system.
- Updates **upgrade the database automatically**, so you never need to re-import `database.sql`.

## Folder structure

```
index.php            router (index.php?page=...)
login.php / logout.php / install.php
print.php            receipts, purchase agreements, loan statements, daily sheet
config/              config.php (DB settings), db.php, helpers.php, daily_sheet.php, loans.php, services.php, backup.php
config/backups/      automatic backups made by Start fresh (private)
components/          layout.php (sidebar/topbar/modals), icons.php, loan_form.php, print_daily_sheet.php
pages/               one file per screen
actions/             form handlers (sale.php, purchase.php, product.php, loan.php …)
assets/css/app.css   the whole design (HIRAD green #0A8A4F, navy #141B5E, rainbow blue/red/yellow)
assets/js/app.js     modals, toasts, confirm dialogs, searchable selects
assets/js/chart.umd.min.js   Chart.js (local copy)
assets/images/       logo.png, logo-mark.png, favicon.png
database.sql         schema + default settings + admin user + default categories
docs/demo_data.sql   optional demo data
```

## Logo

The logo files were drawn from the HIRAD sign (green wordmark with the rainbow stripes inside the D). If you have the original logo from your designer, overwrite `assets/images/logo.png` (large, used on the login page) and `assets/images/logo-mark.png` (the square mark in the sidebar and on receipts).

## Backup

Every week: **Shop Settings → Backup & start fresh → Download backup (.sql)**, or in phpMyAdmin select the `orbittech` database, then **Export** → Go.
