Hisab: accounting for Laravel
========================

[![Packagist](https://img.shields.io/github/license/super-admin-org/hisab?style=flat-square&color=brightgreen)](https://packagist.org/packages/super-admin-org/hisab)
[![Total Downloads](https://img.shields.io/packagist/dt/super-admin-org/hisab?style=flat-square)](https://packagist.org/packages/super-admin-org/hisab)

Double-entry books for a Laravel application. It works on its own, and as a [super-admin](https://super-admin.org) extension when super-admin is installed.

- Vouchers that one person enters and another approves. Posting gives a gap-free number.
- Posted vouchers are never edited: they are reversed. A check finds records changed behind the application's back.
- Chart of accounts, fiscal years with period locks, several companies, funds for nonprofits.
- Money received, paid and moved, entered without debits and credits: with approval, warnings, attached bills and numbered receipts.
- Rent, fees and other monthly dues; payroll; budgets; bank reconciliation; month close with a published statement.
- Fifteen reports, from the trial balance to the change log. Each prints with your letterhead and exports Excel, CSV and PDF.
- A designer for reports of your own, from texts, ready reports and sums of ledgers.
- Receipts with a QR code that opens a page to check them.
- Opening balances and lists imported from CSV. English and Bangla.
- Posting from your own code, by voucher or by business event with an idempotency key.

## Documentation

- For developers: [installation, configuration and PHP API](https://super-admin.org/laravel/extension-hisab/)
- For the people who use the screens: [user manual](https://super-admin.org/laravel/manual/hisab/), in English and [Bangla](https://super-admin.org/bn/laravel/manual/hisab/). Each screen also shows its steps at the bottom.

## Requirements

- PHP 8.0 or later, Laravel 8.83 to 13
- PostgreSQL, MySQL 8, MariaDB, SQL Server 2017 or later, Oracle 12.2 or later, or SQLite (see [Databases](#databases))
- For the screens inside the panel: super-admin 2.0 or later

On PostgreSQL the database user that migrates needs `CREATEROLE`. Without it, ask the database administrator to run `CREATE ROLE hisab_app NOLOGIN NOBYPASSRLS;` first.

## Installation

```
$ composer require super-admin-org/hisab

$ php artisan migrate

$ php artisan hisab:company ACME "Acme Ltd" --start=2026-07-01
```

`hisab:company` creates the company, its chart of accounts and its first fiscal year. Useful options:

| Option | Meaning |
|---|---|
| `--currency=USD --country=US` | Default: BDT and BD |
| `--chart=C --chart=BD` | `C` core, `BD` Bangladesh taxes, `RE` real estate. Default: `C` |
| `--nonprofit` | Nonprofit chart with fund accounting |
| `--go-live=2026-10-01` | The books start inside the year; earlier months are locked |
| `--single-user` | One person may approve their own vouchers |

If the books live in another database than the default one, set `HISAB_DB_CONNECTION` to its connection name before you migrate.

The tables take the table prefix of the connection. On PostgreSQL they are in a schema of their own, `acc`, and have no prefix.

### PDF files

Reports and receipts print from the browser. To add a PDF button as well, for English and Bangla, install mPDF:

```
$ composer require mpdf/mpdf
```

### With super-admin

```
$ php artisan admin:import hisab
```

This adds the menu and four permissions. Open `http://your-host/admin/hisab`.

| Permission | For |
|---|---|
| `ext.hisab` | Everything, with the setup |
| `ext.hisab.entry` | Entering: money, dues, payroll, bank, month close |
| `ext.hisab.approve` | Approving what others entered |
| `ext.hisab.report` | Reading only |

### Without super-admin

The screens are off until you turn them on in `.env`:

```
HISAB_WEB=true
```

Then say who may use them, in `app/Providers/AppServiceProvider.php`. Until you do, every user gets a 403:

```php
Gate::define('hisab', fn (User $user) => $user->is_accountant);
```

Open `http://your-host/hisab`. To change the address or middleware, publish the config file:

```
$ php artisan vendor:publish --tag=hisab-config
```

You can also leave the screens off and use only the code below.

## First steps in the screens

1. **Setup > Income and expense heads**: press the button that makes a head for every ledger, or add your own.
2. **Setup > Opening balances**: what you have and owe on the first day.
3. **Daily work > Entries**: enter money. Another user approves it under **Approvals**.

Dues count as income when they are paid. To count them in the month they are for, and keep what is unpaid as a receivable, change **Dues count as income** under **Setup > Settings**. You can change it at any time: dues that exist already keep their way.

For a company with one person, create it with `--single-user`. For an existing one, change the two approval settings under **Setup > Settings**.

Files that users attach are kept on the disk `HISAB_FILES_DISK`, by default `local`. Use a disk that the web server does not serve.

Published statements and the check of a receipt are pages without sign-in, behind a long random address. They are off until you set `HISAB_PUBLIC=true`. Receipts then carry a QR code of their address.

## Upgrading

```
$ composer update super-admin-org/hisab

$ php artisan migrate

$ php artisan admin:import hisab
```

Import again to get the new menu and permissions: it duplicates nothing. Your vouchers and the code that posts them stay as they are.

From 1.0: a nonprofit company from 1.0 has no fund yet: add the first one under **Setup > Funds** before you enter money.

## Usage in code

```php
use OpenHisab\Data\VoucherDraft;
use OpenHisab\Data\VoucherLine;
use OpenHisab\Ledger;
use SuperAdmin\Admin\Hisab\CurrentCompany;

$number = app(CurrentCompany::class)->run($companyId, function () use ($companyId) {
    $ledger = app(Ledger::class);

    $id = $ledger->createDraft(new VoucherDraft($companyId, 'JV', '2026-08-10', 'Cash drawn from bank', [
        VoucherLine::debit('120501', '1500.00'),
        VoucherLine::credit('120511', '1500.00'),
    ]), 'user:1');
    $ledger->submit($id, 'user:1');
    $ledger->approve($id, 'user:2');

    return $ledger->post($id, 'user:2')->number;
});
```

Always call the ledger inside `CurrentCompany::run()`. Amounts are strings, never floats. A broken rule throws `OpenHisab\LedgerException` with a code such as `UNBALANCED` or `PERIOD_LOCKED`, and changes nothing. All operations are listed in [`OpenHisab\Ledger`](core/Ledger.php).

## Several companies

Tell the screens which company a request works in:

```php
CurrentCompany::resolveUsing(fn () => auth()->user()?->company_id);
```

The screens and reports filter every query by company. The ledger methods that take a voucher id, such as `approve($id)`, do not check whose voucher it is: when the id comes from a user, check that it belongs to the company first, as the screens do.

On PostgreSQL you can add a second line of defence: migrate as one database user, and let the application log in as another who is a member of `hisab_app`. That user sees no company until one is named, so set `HISAB_COMPANY_ID` or use `resolveUsing()`.

## Databases

The screens, reports and PHP API are the same on every database. The [database guide](https://super-admin.org/laravel/extension-hisab-databases/) has the setup of each one, backups and troubleshooting.

| Database | `DB_CONNECTION` | PHP extension | Amounts | Notes |
|---|---|---|---|---|
| PostgreSQL | `pgsql` | `pdo_pgsql` | Exact | Can itself keep companies apart. Migrating needs `CREATEROLE` |
| MySQL 8 | `mysql` | `pdo_mysql` | Exact | Use `utf8mb4` and InnoDB |
| MariaDB | `mariadb`, before Laravel 11 `mysql` | `pdo_mysql` | Exact | Use `utf8mb4` and InnoDB |
| SQL Server 2017 or later | `sqlsrv` | `pdo_sqlsrv` | Exact | |
| Oracle 12.2 or later | `oracle` | `oci8` | 15 digits | Needs `yajra/laravel-oci8` |
| SQLite | `sqlite` | `pdo_sqlite` | 15 digits | For development and small books |

Guidelines:

- Choose the database before you migrate. Changing the connection later opens new, empty books and moves nothing.
- Read the tables if you like, but never write to them. Change the books through the screens or the PHP API.
- Never run `migrate:fresh`, `migrate:refresh` or `migrate:rollback` on real books: they can delete them.
- Back up before every update. On PostgreSQL include the schemas `acc` and `app`. After a restore run `php artisan hisab:check`.

### A database of its own

If the application uses a database that is not in the list, such as MongoDB, or the books need their own backups, add a second connection to `config/database.php` and name it in `.env` before you migrate:

```
HISAB_DB_CONNECTION=books
```

`php artisan migrate` then finds that connection by itself. Two databases do not share a transaction: save your own record first, and post afterwards with `postEvent()` and an idempotency key.

### Oracle

Laravel has no driver for Oracle. Install the PHP extension `oci8` and [yajra/laravel-oci8](https://github.com/yajra/laravel-oci8), in the version for your Laravel, before you migrate:

```
$ composer require yajra/laravel-oci8
```

- The user of the connection needs the rights to create tables, sequences and triggers, and a quota on its tablespace.
- Keep the date formats that the package sets for the session.
- Dates without a time are stored as text, `2026-07-01`, because an Oracle `DATE` always has a time.
- Amounts are exact to 15 digits, as on SQLite.

### SQLite

SQLite has no decimal type: amounts are exact to 15 digits, which is 9,999,999,999,999.99. It also lets one process work in the books at a time, and the others wait.

## Checking the books

```
$ php artisan hisab:check
```

It checks balances, numbering and locks, finds records changed outside the application, and fails with exit code 1 when something is wrong, so it can run in the scheduler.

License
------------
Licensed under [The MIT License (MIT)](LICENSE).
