# Changelog

## Unreleased

### Added

- Oracle 12.2 or later, with the package `yajra/laravel-oci8`.

### Fixed

- PostgreSQL: `php artisan migrate` failed with `relation "acc.…_company" does not exist` when the connection had a table prefix. Tables in schema `acc` have no prefix.

## 1.2.0

### Added

- Report designer: reports of your own from texts, ready reports, sums of ledgers, formulas and signatures, for several periods side by side. One of them can be the statement that the month close publishes.
- Excel files (XLSX) of every report, with real numbers.
- PDF files of reports, receipts and sheets. They need `composer require mpdf/mpdf`; without it the PDF button is hidden.
- Dues can count as income in the month they are for. What is unpaid is then a receivable, and payments, advances, waivers and cancelled dues settle it. Choose it under Settings; the default stays as it was.
- A QR code on receipts, when `HISAB_PUBLIC` is on.

### Changed

- Run `php artisan migrate` and `php artisan admin:import hisab` again after the update.

## 1.1.0

### Added

- Entries: money received, paid and moved without debits and credits, with approval, sending back, cancelling and correcting, warnings (same entry twice, cash below zero, over budget, fund too small, unusual amount), attached files and numbered receipts.
- Dues: plans for rent, fees and the like, the dues of each month, payment, waiving.
- Payroll: pay components with percentages and formulas, employees, monthly runs with approval and payment, salary sheet. Salaries count when they are paid or in their month.
- Budget, bank reconciliation, and month close with its steps, lock, reopening and a statement that can be published.
- Eleven more reports: monthly statement, heads by month, cash and bank, income and expense, financial position, funds, budget and actual, party statement, dues, receipt register, change log. Every report prints with a letterhead and exports CSV.
- Setup screens: settings, parties, cost centres, cash and bank accounts, funds, heads, statement heads, employees, extra fields, opening balances, and imports from CSV.
- An overview page, and the permissions `ext.hisab.entry`, `ext.hisab.approve` and `ext.hisab.report`.
- Bangla for all screens.

### Changed

- The menu has three groups. Run `php artisan admin:import hisab` again to get them.
- `/hisab` opens the overview.
- Amounts have the commas of the company's country: 12,34,567.00 for Bangladesh. Change it under Settings.
- `hisab:company --nonprofit` makes a first fund, "General fund".

## 1.0.0

### Added

- First version: the OpenHisab accounting core for PostgreSQL, MySQL, MariaDB, SQL Server and SQLite, with screens for vouchers, the chart of accounts, fiscal years and reports. The screens open inside super-admin when it is installed, and on their own otherwise. Runs on Laravel 8.83 to 13 with PHP 8.0 or later.
- A user manual at the bottom of every screen, in English and Bangla.
