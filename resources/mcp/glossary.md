# {business.name}: how the data works

Transfers and tours company in Athens. One row in `transfers` = one job (a transfer or a tour) on one
date. Amounts are in euros. Text left empty is `''`, not NULL: test `IFNULL(col, '') = ''`.

## Jobs (`transfers`)
- **TransferType**:
  - `Arrival`: airport or port → hotel.
  - `Departure`: hotel → airport or port.
  - `Transfer`: point to point in Athens.
  - `Long Transfer`: a longer-distance transfer.
  - `Tour`: a day tour; `Tour-2H`: a short tour.
  - `Multiday`: a tour over several days.
  - `School`: school trip.
  - Ignore `Type` and `''`, which are a few broken rows.
- **Status**:
  - `Pending`: booked, not done yet.
  - `Completed`: done. Some future jobs are already `Completed` (e.g. prepaid bookings), so "done" for
    a date range is Completed AND TransferDate ≤ today.
  - `Cash`: the job will be paid in cash; counted like a live job.
  - `Cancelled`: left out of every count except cancellations.
  - `New` / `Edited`: just added / just changed by the operations team.
- **TransferDate / TransferTime**: the pickup. TransferTime is text (`"14:30"`, sometimes `"TBD"`). Sort
  by `TransferTime_sort` (a time; NULL when not a time).
- **From / To**: free text (hotel, airport, port, address).
- **Flight_Ship_Num_From**: flight or ship number.
- **Pax**: passengers, stored as text. Use `CAST(IF(Pax REGEXP '^[0-9]+$', Pax, '0') AS UNSIGNED)`.
- **cID_Customer** → `counterparties.CID`: the customer, i.e. who booked and pays. Customers are mostly
  agencies and platforms (Viator, Get Your Guide, Bokun, Travel Zone…); «Site» is the company's own
  website.
- **CoachCompanyID**: the vehicle that does the job, called «Coach» on screen. It holds a name, not an id:
  - an **own vehicle** when it equals a `vehicles.VehicleName` (VITO 2023, SPRINTER 2022…);
  - otherwise an **outside coach company (partner)**, e.g. TRIANTAFILLOPOULOS;
  - empty means **no vehicle yet**: the job still needs one.
- **Driver**: own vehicles get theirs per day from `vehicle_assignments` (VehicleID, DriverID,
  AssignmentDate). The database function `Get_Driver_name(CoachCompanyID, TransferDate)` gives the
  driver (or the partner's name). The read-only MCP user may not be allowed to run database functions;
  then write it out: the driver from `vehicle_assignments` ⨝ `vehicles` (VehicleName = CoachCompanyID,
  AssignmentDate = TransferDate) ⨝ `drivers`.
- **Assistant**: the tour guide, as a name. `''` or `TBA` means no guide yet. `cID_Assistant` →
  `counterparties`.
- **SupplierCode**: the customer's booking reference.
- **ImportDate**: the day the job was entered (booking date); always filled. Lead time = TransferDate − ImportDate.
  `CreatedTimestamp` is often empty on older jobs, so use ImportDate.
- **Platform / PlatformPrice**: the booking platform and its price.

## Money (per job)
- **SalePrice**: what the customer pays (= sales).
- **PurchasePrice**: what we pay a partner coach or guide.
- **Expense / ExtraIncome**: extra costs (tolls, tickets…) and extra income.
- **PriceRcvd / PricePaid**: money received from the customer / paid to the partner.
- Calculated by the database, for `Completed` jobs only (0 otherwise):
  - **Income** (profit) = SalePrice − PurchasePrice − Expense + ExtraIncome
  - **Assets** (receivable, money the customer still owes) = SalePrice − PriceRcvd
  - **Liabilities** (payable, money we still owe) = PurchasePrice − PricePaid
  - **CashRegister** = PriceRcvd − PricePaid − Expense + ExtraIncome
- **Documents**:
  - **TobeInvoiced**: which document is due — `Απόδειξη` (receipt), `Τιμολόγιο` (invoice), or `Όχι`
    (none).
  - **InvoicedIssued**: `Ναι` once issued.
  - «Documents to issue» = Completed AND TobeInvoiced ≠ `Όχι` AND InvoicedIssued ≠ `Ναι`.
  - **InvoicedRcvd**: the partner's invoice — `Έχω λάβει` (received) / `Δε θα λάβω` (won't come).
- **PaymentType**: how the customer paid (Viator, GYG, Viva, PayPal, Cash, Eurobank…).
- **PaymentOnHoldFlag** = `Ναι`: payment on hold.
- **Issue flags** (`Yes`/`No`): OperationalIssuesFlag and FinancialIssuesFlag (open notes in
  `transfer_notes`), OpenChargesFlag (open charges in `transfer_charges`).

## Other tables
- `counterparties`: customers, partner coaches (IsCoach) and guides (IsAssistant); the name is
  CounterShortName.
- `vehicles`: the own fleet (Passengers = seats, Active, VehicleLicence; `Sold`/`Rental`/`PVT` = not ours).
- `drivers`: Fullname, Active.
- `price_list_transfers`: products and extras sold on a job, copied at the price list's price; SalePrice = their
  sum (procedure `Update_Transfers_Price`). Only a few customers have a price list (`price_list`).
- `transfer_charges`: extra charges and expenses per job.
- `transfer_notes`: issues per job.
- `expenses`: company costs (vehicle, driver, category).
- `fuel_register`: fuel per vehicle and driver.
- `PaymentsReceived`: customer payments.
- `myat_projects` / `myat_tasks`: the office's projects and tasks.

## Good habits
- Leave out `Status = 'Cancelled'` unless the question is about cancellations.
- Sales = SUM(SalePrice) of non-cancelled jobs. Profit = SUM(Income).
- Peak season is April–October; compare a month with the same month last year rather than with the
  month before.
- Customers' names, phones and e-mails are hidden by design. Talk about jobs by #id and give their
  link.
- Prefer the ready tools (day_briefing, kpis, unassigned, to_invoice, fleet_usage, customer_report, booking_pace,
  data_checks);
  use run_sql for anything else.
- Show trends as a chart when there are more than a few numbers.
