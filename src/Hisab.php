<?php

namespace SuperAdmin\Admin\Hisab;

use SuperAdmin\Admin\Admin;
use SuperAdmin\Admin\Extension;

/**
 * The super-admin extension. Loaded only when super-admin is installed.
 */
class Hisab extends Extension
{
    public $migrations = __DIR__.'/../database/migrations';

    public static function boot()
    {
        Admin::extend('hisab', __CLASS__);

        if (static::getInstance()->disabled()) {
            return false;
        }
        if (! app()->routesAreCached()) {
            parent::routes(fn ($router) => Screens::routes($router));
        }

        return true;
    }

    /**
     * {@inheritdoc}
     */
    public static function import()
    {
        parent::createMenu('Accounting', 'hisab', 'icon-book', 0, [
            ['title' => 'Vouchers', 'path' => 'hisab/vouchers', 'icon' => 'icon-file-alt'],
            ['title' => 'Chart of accounts', 'path' => 'hisab/accounts', 'icon' => 'icon-list'],
            ['title' => 'Trial balance', 'path' => 'hisab/reports/trial-balance', 'icon' => 'icon-balance-scale'],
            ['title' => 'Ledger', 'path' => 'hisab/reports/ledger', 'icon' => 'icon-book-open'],
            ['title' => 'Day book', 'path' => 'hisab/reports/day-book', 'icon' => 'icon-calendar-day'],
            ['title' => 'Receipts and payments', 'path' => 'hisab/reports/receipts-payments', 'icon' => 'icon-exchange-alt'],
            ['title' => 'Fiscal years', 'path' => 'hisab/years', 'icon' => 'icon-calendar'],
        ]);

        parent::createPermission('Accounting', 'ext.hisab', 'hisab*');
    }
}
