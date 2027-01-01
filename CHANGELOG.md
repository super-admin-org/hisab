# Changelog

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
