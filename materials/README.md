# SGIR Materials — Warehouse Inventory

A separate inventory system for the Materials Man / Warehouse Manager, served from `/materials`.
It has its own logins, roles, session cookie and tables (`mat_*`). It does not use the Feedback dashboard's
users. It only shares the `.env` database settings.

## First run
1. Upload the `materials/` folder with the rest of the site. No SQL import is needed.
2. Open `https://your-site/materials/`. On first load the tables are created and the
   **SGIR Item Master** (`data/item_master.csv`, 1,369 items) is loaded as the opening stock.
3. You'll be sent to **first-run.php** to create the first administrator. This page locks itself
   as soon as one account exists, so do this right after deploying.
4. Go to **Users & Access** and add warehouse managers, toolpushers and other staff.

Super Administrator notes:
- On upgrade, the oldest active Administrator is promoted to Super Administrator. New installs create one on first run.
  At least one active Super Administrator must always remain.
- **Sign in as** (Users & Access) lets you see and use the system as that person. A banner shows who you're
  signed in as, with **Return to my account**. Stock movements and changes made this way are labelled with your
  name ("by …, signed in as them"), and the start and end are in the Activity Log.

## Adding people
- With an email address, the new person gets a welcome email with their username and a link to set their own
  password (valid 3 days). The temporary password is then optional. **Resend welcome email** is on their Edit panel.
- Anyone with an email address can sign in with either their username or their email. Each email can belong to
  only one account.

## Forgotten username or password
- **Forgot username or password?** on the sign-in page emails the account's username and a one-time
  reset link (valid 60 minutes) to the address on file. Users can enter either their username or their email.
- This only works for accounts that have an email address. Users can add one under **My account**, and
  administrators can set it under **Users & Access**. Administrators can also reset anyone's password there.
- In `.env`, set `APP_URL` (e.g. `https://www.example.com`) so reset links always point at your site, and
  `SMTP_HOST`, `SMTP_PORT`, `SMTP_SECURE`, `SMTP_USER`, `SMTP_PASS` for a real mailbox on your domain
  (Hostinger: `smtp.hostinger.com`, `465`, `ssl`). Without SMTP it falls back to PHP `mail()`, which many
  hosts silently drop.
- Every request is recorded in the Activity Log (`mat_audit_log`): `recovery_request` (sent),
  `recovery_mail_failed` (with the mail server's error), or `recovery_skipped` (no email, disabled, or too soon).

## Access levels
| Role | Can do |
|---|---|
| Super Administrator | Everything an Administrator can do, plus complete control of all accounts (including Administrators and other Super Administrators) and **Sign in as** any other user |
| Administrator | Everything, plus categories, Excel import, the activity log, and Warehouse Manager / View Only accounts |
| Warehouse Manager | Receive and issue stock, stock-count corrections, create and edit items |
| View Only | See stock levels, item history, vouchers and exports (for toolpushers, rig managers and others) |

## Daily use
- **Receive Stock** records how the stock arrived (purchase order delivery, transfer from another rig, return from crew, found in a count) along with the supplier and PO/waybill number.
- **Issue Stock** records how the stock left the store (issued to crew, transfer out, returned to supplier, damaged, lost), plus **who collected it**, the department, who authorized it and the requisition number.
- One slip can hold several items. Every slip gets a number (`RV-…` for receipts, `IS-…` for issues, `SC-…` for stock counts) and a printable voucher with signature lines.
- Stock can never go negative. If any line on a slip would do that, nothing on the slip is saved.
- Set a **re-order level** on an item to see it under "Needs re-ordering" on the dashboard.
- Both the Inventory list and Movement History export to CSV, which opens in Excel.

## Updating from Excel
**Admin → Import Excel** accepts the same layout as the Item Master (.xlsx or .csv):
`Item Name | Description | Unit | Quantity`. You can choose to add new items only, or to
replace quantities after a physical count (each change is logged as a correction).
