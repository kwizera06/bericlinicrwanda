# Plan: role dashboards, verified with Playwright until all pass

Working rule: **one worker (me), no parallel agents.** I change one thing, run its test, and only then move on.
Nothing is called done until the full Playwright run is green and the database is clean afterwards.

## 1. What exists now

| Piece | File | State |
|---|---|---|
| Shared UI parts (cards, tables, bars, columns, donut, date filter) | `medlink/includes/dash_ui.php` | written, in use |
| One definition of billed / collected / expenses | `medlink/includes/dash_metrics.php` | written; expenses column bug fixed (`amount`, not `total`) |
| Role router | `medlink/dashboard.php` | rewritten (old 450-line generic body removed; it is in git history) |
| Clinical dashboard (doctor, nurse, admin) | `medlink/includes/dashboard_clinical.php` | audited: every CSS class and JS function is used; only 2 unused CSS variables removed |
| 11 role files | `medlink/includes/dash/*.php` | all written, all pass the query-error harness |
| Query-error harness | `tests/dash-harness.php` | renders a dashboard with the real database and lists every failed query; sample rows are always rolled back |
| Browser tests | `tests/dental/*.spec.js`, `playwright.dental.config.js` | dental, login landing, dashboards (labels need updating, see step 3) |

Role → dashboard: admin = clinical + `admin_extra` · doctor, nurse = clinical · receptionist and cashier = `cashier` · accountant · storekeeper · pharmacist · lab_tech = `lab` · procurement · hr_manager = `hr` · clinical_director · managing_director.

## 2. Known problems to fix first (found while reviewing)

1. **Cashier "Collected by me" can show the wrong person.** `payment_records.created_by` holds an **employee** id, not a user id (see `handlers/patients/billing.php` ~line 1238). `cashier.php` compares it to the logged-in **user** id. Fix: map user → employee the same way billing does (`users.employee_id` = `employees.employee_no`), and fall back to user id when that is how billing stored it.
2. Three files were verified only for "no query errors", not for correct numbers: **cashier**, **pharmacist**, **admin_extra**. Each needs a sample-data check (step 3).
3. `dashboards.spec.js` expects labels that differ from the real cards (for example "Outstanding patient balances" vs the real "Patient balances owed"). Align the test to the real labels, not the other way round.
4. Pharmacist uses store 1005 because the pharmacy handler itself hardcodes it. Keep it, but note it for production.

## 3. Order of work (each step ends with its check)

| # | Step | Check that must pass |
|---|---|---|
| 1 | Fix the cashier user → employee mapping | harness with a payment row recorded by employee id; "Collected by me" shows it for the right user and not for another |
| 2 | Sample-data check of pharmacist (prescription, dispensing log, sale, low stock) | numbers equal the rows inserted |
| 3 | Sample-data check of admin_extra (billed + expenses + visits in the last 30 days) | both graphs show the inserted values |
| 4 | Re-run the harness for all 11 files, with and without sample data | every one prints `no errors` |
| 5 | Update `dashboards.spec.js` to the real labels; add per-role "must not see" checks | see section 4 |
| 6 | Run the full Playwright suite | all green (section 5) |
| 7 | Fix whatever fails at its root cause, re-run only the failed test, then the full suite again | full suite green twice in a row |
| 8 | Clean up and report | section 6 |

## 4. Playwright test matrix

All accounts use the shared test password. Run: `DENTAL_PASS=123456 npx playwright test -c playwright.dental.config.js`

**A. Login landing** (`login-landing.spec.js`): receptionist → registration form; finance → invoices; admin and doctor → dashboard.

**B. Every dashboard** (`dashboards.spec.js`), for each role: logs in, opens `dashboard.php`, then checks
- the sidebar, header and footer are present (the layout is not broken);
- no PHP text such as `Fatal error`, `Warning:`, `Notice:`, `SQLSTATE`, `Stack trace`;
- no JavaScript error in the browser;
- the role's own cards and panels are visible (labels from the real files);
- what the role must **not** see is absent;
- the page opens in under 5 seconds.

| Role (account) | Must see | Must not see |
|---|---|---|
| Accountant (`finance@`) | Billed, Collected, Patient balances owed, Insurance claims pending, Owed by insurer | stock or lab items |
| Receptionist (`receptionist@`) | Collected by me, Invoices waiting, Payments today | claims, expenses, balances owed by insurer |
| Storekeeper (`storekeeper@`) | Stock value, Expiring in 90 days, Below minimum | Billed |
| Pharmacist (`pharmacist@`) | Waiting to dispense, Dispensed, Sales | Stock value of other stores, Billed |
| Lab tech (`labtech@`) | Tests waiting for a sample, Results waiting for verification | Billed |
| Procurement (`procurement@`) | Requests awaiting approval, Open purchase orders | Billed |
| HR (`hr@`) | Total employees, Pending leave requests | Billed |
| Clinical director (`clinicaldirector@`) | Bed occupancy, Repeated-illness alerts, Inpatients by ward | Expenses |
| Managing director (`managingdirector@`) | Net result, Outstanding receivables, Department performance | none (sees everything) |
| Admin (`admin@`) | the existing clinical cards **plus** "Last 30 days", Revenue vs expenses, Visits per department | none |
| Doctor (`doctorgeneral@`) | the clinical dashboard unchanged | Last 30 days, Billed |

**C. Date filter** (accountant): valid range is kept in the form; garbage dates fall back without an error; the Today / Week / Month links work.

**D. Numbers, not only labels.** Browser tests cannot create rows safely on a shared database, so correctness of the figures is proven by the harness with rolled-back sample rows (steps 1 to 4). For the two money roles I also add one Playwright test that inserts a tagged invoice and payment with SQL, checks the card value on screen, and deletes the rows in `afterAll`.

**E. Regression**: the 10 dental scenarios and the login-landing tests must still pass, because `dashboard.php` and `consult_schema.php` are shared.

## 5. Done means

- Harness: all 11 dashboards print `no errors`, with and without sample data.
- Playwright: every test green, twice in a row. The one skipped dental scenario (needs a non-dental visit) stays skipped and is reported as skipped.
- Each dashboard opens in under 5 seconds and uses a handful of queries (no query inside a loop).
- Database after the run: no leftover test invoices, payments, plans or stock movements; Dental store still at 100 per item.

## 6. Rules while testing

- **A failure means a root cause fix** in the dashboard code, never a loosened test. A test may change only when its expectation was wrong, and I say so.
- If the **same test fails twice** after a fix, I stop and call the reviewer on the diff instead of retrying.
- Tests that write data tag every row (`PW-`) and remove it in `afterAll`; I verify with a count query at the end.
- Screenshots of failures go to `test-results/`, which I delete after the run.
- I report faithfully: anything skipped, anything unverified, and anything I changed outside the dashboards.

## 7. After it is green (for production)

Files to copy: `dashboard.php`, `login.php`, `includes/dash_ui.php`, `includes/dash_metrics.php`, `includes/dashboard_clinical.php`, `includes/dash/` (all 11 files), plus the earlier dental files listed in the previous deployment note. No database change is needed for the dashboards: they only read existing tables.
Do not copy `medlink/var/`, the Playwright files, `tests/`, `package.json` or the xlsx files.
