# OpenRestoPro ERP — REST API v1 (for the Android app)

Base URL: `https://<domain>/api/v1` (local: `http://127.0.0.1:8090/api/v1`)

* Send `Accept: application/json` on every request.
* Authenticate with `Authorization: Bearer <token>` (from `/auth/login`). Tokens don't expire; they're revoked by
  logout, or by changing the password on the website (signs out every device).
* Money = number in rupees (2 decimals). Dates = `YYYY-MM-DD`. Months = `YYYY-MM`. Timestamps = ISO-8601.
* Errors are always JSON: `401` not signed in · `403` not allowed (managers can't delete or back up) ·
  `404` not found · `422` validation → `{"message": "...", "errors": {"field": ["..."]}}` · `429` too many requests.
* File uploads (bill photo, staff photo) use `multipart/form-data`. To **edit** with a file, send
  `POST` to the item URL with `_method=PUT` (PHP can't read files from a real PUT).
* Rate limits: login 20/min per IP (and 5 wrong passwords → 15 min lock per identifier); everything else 240/min.

---

## Auth

| Method | Path | Body | Returns |
|---|---|---|---|
| POST | `/auth/login` | `identifier` (mobile / username / email), `password`, `device_name` | `{token, token_type, user, meta}` |
| POST | `/auth/logout` | — | revokes this device's token |
| GET | `/me` | — | `{user, meta}` |
| GET | `/meta` | — | business name, currency, FY start month, payment modes, attendance codes, staff payment types |

`user.can.delete` / `user.can.backups` tell the app which buttons to show (owner only).

**v2:** users with role `cashier` get `403` on every v1 endpoint below (they only use the sales endpoints, coming with the POS).
Collections carry `from_bills` `{cash, upi, online}` — the part of the day's totals that came from POS bills. `PUT /collections/{id}`
still takes **day totals**; a total lower than its `from_bills` amount is rejected with `422`.

## Dashboard

`GET /dashboard` → today's collection & expenses, attendance marked, month sales/expenses/profit,
`owed_to_vendors`, `customers_owe` (khata), `salary_owed`, `last_14_days {labels, values}`, `by_category`.

## Cash collection

| Method | Path | Notes |
|---|---|---|
| GET | `/collections?month=2026-11` | `{month, totals{cash,upi,online,total,days}, data[]}` |
| POST | `/collections` | `date`, `cash`, `upi`, `online`, `note` — one entry per date (422 if it exists) |
| PUT | `/collections/{id}` | same body |
| DELETE | `/collections/{id}` | owner only |

## Expenses

| Method | Path | Notes |
|---|---|---|
| GET | `/expenses?month=&category_id=&vendor_id=(id\|none)&status=(paid\|due)&q=` | `{totals, by_category, data[]}` |
| GET | `/expenses/{id}` | |
| POST | `/expenses` | `date`, `category_id`, `vendor_id?`, `amount`, `paid` (true/false), `payment_mode` (if paid: cash/upi/bank/card), `note?`, `bill?` (jpg/png/webp/pdf ≤ 5 MB) |
| PUT | `/expenses/{id}` | same + `remove_bill` |
| POST | `/expenses/{id}/mark-paid` | `payment_mode` — pays what's still open on the bill |
| DELETE | `/expenses/{id}` | owner only |
| GET | `/expenses/{id}/bill` | the photo/PDF (needs the token) |
| GET / POST | `/expense-categories` | POST `name` |
| PUT | `/expense-categories/{id}` | `name?`, `color?` (#rrggbb), `is_active?` |

Expense fields: `amount`, `paid_at_purchase`, `paid_total` (incl. vendor khata payments), `balance`, `status` (paid/partial/unpaid).

## Vendors & khata

| Method | Path | Notes |
|---|---|---|
| GET | `/vendors?show=active\|due\|all&q=` | `{total_owed, data[]}`; `balance` negative = advance |
| POST / PUT | `/vendors`, `/vendors/{id}` | `name`, `mobile?`, `address?`, `default_category_id?`, `opening_balance?`, `note?`, `is_active?` |
| GET | `/vendors/{id}` | vendor + `open_bills[]` |
| GET | `/vendors/{id}/statement?from=&to=` | `{balance, opening, rows[{type: bill\|payment, date, title, debit, credit, balance, status?}], closing, billed, paid}` |
| POST | `/vendors/{id}/payments` | `date`, `amount`, `payment_mode`, `note?` → settles oldest bills first; returns new `balance` |
| PUT / DELETE | `/vendor-payments/{id}` | DELETE owner only |
| DELETE | `/vendors/{id}` | owner; vendors with history are deactivated (`deactivated: true`) |

## Customer khata

`/meta` → `api {khata, revenue, attendance_month, khata_edit, staff_delete}` tells the app which of these newer endpoints the server has.

| Method | Path | Notes |
|---|---|---|
| GET | `/khata?show=due\|late\|advance\|all&q=` | `totals{due, advance}`, `counts{}`, `data[{id, name, mobile, balance, next_due, late, last_date}]` (balance + = customer owes) |
| POST | `/khata/customers` | `name`, `mobile?` → `{id, name, existing}`; an existing mobile opens that customer |
| GET | `/khata/{customer}` | `balance`, `given`, `got`, `next_due`, `reminder{text, sms}`, `share{url, enabled, has_pin}`, `pdf_url`, `rows[]` newest first with `running` |
| POST | `/khata/{customer}/entries` | multipart: `type` credit\|payment, `amount`, `date`, `due_date?`, `mode` (payment: cash\|upi\|card…), `note?`, `photo?` → `{data, balance, message{text, sms}}` |
| PUT | `/khata/entries/{id}` | same fields without `type`, plus `remove_photo?`; with a photo send POST + `_method=PUT`. Credit from a bill: only `due_date` and `note` change |
| GET | `/khata/entries/{id}/message` | the ready WhatsApp / SMS text again |
| DELETE | `/khata/entries/{id}` | owner only; 422 for credit that belongs to a bill |
| PUT / DELETE | `/khata/{customer}` | PUT `name`, `mobile?`; DELETE owner only, 422 while the khata has entries |
| POST | `/khata/{customer}/reminded` | remembers when the last reminder was sent |
| POST | `/khata/{customer}/share` | `enabled?`, `regenerate?`, `pin?` (4 digits), `remove_pin?` |
| GET | `/khata/{customer}/pdf`, `/khata/entries/{id}/photo` | file downloads |

## Staff, attendance, salary

| Method | Path | Notes |
|---|---|---|
| GET | `/staff?show=active\|left\|all` | each with `balance` (+ to pay / − advance) and `today` status |
| POST / PUT | `/staff`, `/staff/{id}` | `name`, `mobile?`, `designation?`, `joining_date`, `leaving_date?`, `salary_type` (monthly/daily), `salary_amount`, `opening_balance?` (− = they owe you), `id_type?`, `id_number?`, `address?`, `emergency_contact?`, `note?`, `is_active?`, `photo?` |
| GET | `/staff/{id}?month=` | profile + month breakdown (`counts`, `paid_days`, `work_value`, `opening`, `closing`, `payments[]`) |
| DELETE | `/staff/{id}` | owner; staff with history are marked as left (`deactivated: true`) |
| GET | `/staff/{id}/ledger?fy=2026` | monthly carry-forward rows + full-year `totals` |
| GET | `/staff/{id}/attendance?month=` | `{"2026-11-01": "P", …}` |
| GET / POST | `/staff/{id}/payments` | `date`, `type` (salary/advance/bonus/deduction), `amount`, `payment_mode` (not for deduction), `for_month?`, `note?` |
| PUT / DELETE | `/staff-payments/{id}` | DELETE owner only |
| POST | `/staff/{id}/share` | `regenerate?`, `pin?` ("1234" sets), `remove_pin?` (true clears) → `{share_url, has_pin}` |
| DELETE | `/staff/{id}/share` | turns the link off |
| GET | `/attendance?date=` | daily register: `[{staff_id, name, designation, photo_url, status}]`, `unmarked` |
| GET | `/attendance/month?month=` | `missed` + `days[{date, staff, marked}]` up to today — find and fill missed days |
| PUT | `/attendance` | `staff_id`, `date`, `status` (P/H/A/L/O or null to clear) |
| POST | `/attendance/mark-all` | `date` → marks everyone unmarked as P |

## Insights

| Method | Path | Notes |
|---|---|---|
| GET | `/revenue?preset=&group=day\|week\|month` | preset today\|week\|month\|last_month\|30d\|fy\|year\|custom (+ `from`, `to`) → `totals`, `summary{average, best, digital_share, previous, growth}`, `series`, `weekdays`, `rows`, `downloads{pdf, xlsx, csv}` |
| GET | `/ledger?from=&to=&source=&account=&direction=` | master ledger: `opening, closing, summary, accounts{cash,bank,online}, data[]` |
| GET | `/reports/{type}` | `monthly?month=` · `yearly?fy=` · `sales?from&to` · `expenses?from&to` · `vendor_dues` · `salary?month=` · Advanced mode also: `day_end?date=` · `item_sales` · `hourly` · `gst_summary` · `bills` (all `?from&to`) → `{title, subtitle, kpis, sections, notes, downloads{pdf,xlsx}}` |
| GET | `/reports/{type}.pdf` / `.xlsx` | same params; file download |
| GET | `/analytics?fy=` | annual summary: months, totals, compare, mom, cumulative, weekday, categories, best/worst days, insights |
| GET / POST | `/backups` | owner only; POST = back up now (restore is website-only on purpose) |

## v2 sales (Advanced mode only, `404` in Simple mode)

`/meta` carries `sales {mode, features{tables,delivery,advance,stock}, gst, gst_inclusive, round_off, delivery_charge,
order_types[], pay_modes[], stages{delivery,advance}, print{width,footer,logo,auto,kot}}` and `user.can.back_office`
(false for cashiers). Cashiers may use every endpoint below except `cancel` and `day-end`.

| Method | Path | Notes |
|---|---|---|
| GET | `/sales/catalog` | `categories[]`, `items[] {id, name, category_id, code, barcode, unit, price, gst_rate, food_type, photo_url, stock, low, variants[{id,name,price,barcode,stock}]}` (`stock` null = not tracked) |
| GET | `/sales/customers/lookup?mobile=` | `{data: {id,name,mobile,address} \| null}` |
| GET | `/sales/tables` | `data[] {id, name, area, seats, order: {id,total,items,guests,since} \| null}` |
| GET | `/sales/orders?tab=` | `bills` (`date=` or `q=`) · `running` · `delivery` · `advance` · `held` |
| POST | `/sales/orders` | body `cart[{item_id, variant_id?, qty, note?, kot_no?}]`, `mode` complete\|open\|hold, `payments[{mode,amount}]`, `credit?` (₹ put on the customer's khata; mode complete, needs name + mobile; payments + credit = total), `credit_due?` "Y-m-d", `type`, `discount_value`, `discount_type` amt\|pct, `customer_name`, `customer_mobile`, `note`, `table_id`, `guests`, `delivery_address`, `delivery_charge`, `due_at` "Y-m-d H:i", `details{flavour,weight,shape,message,eggless,instructions}` → `{data: order, print: lines[], kot: lines[]}` |
| PUT | `/sales/orders/{id}` | same body, for held/open orders (send `kot_no` back on lines already sent to the kitchen) |
| GET | `/sales/orders/{id}` | order incl. `public_url`, `whatsapp_url`, `pdf_url` |
| POST | `/sales/orders/{id}/kot` | numbers unsent lines → `{kot_no, order, print: lines[]}` |
| POST | `/sales/orders/{id}/stage` | `{stage}` (delivery / advance steps) |
| POST | `/sales/orders/{id}/move` | `{table_id}` |
| POST | `/sales/orders/{id}/cancel` | `{reason}`, owner only |
| GET | `/sales/orders/{id}/print?kind=receipt\|kot&kot=&width=58\|80` | `{width: 32\|48, lines[]}` |
| GET | `/sales/orders/{id}/pdf` | A5 PDF |
| GET | `/sales/day-end?date=` | day-end report + `print: lines[]` (owner/manager) |

**Print lines** are ready for ESC/POS: `{t: text, a: L|C|R, b: bold, s: 1|2 (double size)}` or `{hr: "-"|"="}` (a full-width
rule). Text is plain ASCII (₹ → "Rs.") and already fits the width (32 characters for 58 mm, 48 for 80 mm; half for `s: 2`).

## Example

```bash
curl -X POST https://<domain>/api/v1/auth/login -H "Accept: application/json" \
     -d identifier=9876543210 -d password=•••• -d device_name="Pixel 8"
# → {"token":"3|Zx…","token_type":"Bearer","user":{…},"meta":{…}}

curl https://<domain>/api/v1/dashboard -H "Accept: application/json" -H "Authorization: Bearer 3|Zx…"
```
