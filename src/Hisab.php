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

    /** What version 1.0 put straight under "Accounting". */
    private const OLD_ITEMS = [
        'hisab/vouchers', 'hisab/accounts', 'hisab/reports/trial-balance', 'hisab/reports/ledger', 'hisab/reports/day-book', 'hisab/reports/receipts-payments', 'hisab/years',
    ];

    /**
     * {@inheritdoc}
     */
    public static function import()
    {
        $root = parent::createMenu('Accounting', 'hisab', 'icon-book');
        $model = config('admin.database.menu_model');
        foreach (Screens::menu() as $title => $group) {
            $paths = array_keys($group['items']);
            $parent = parent::createMenu($title, $paths[0], $group['icon'], $root->getKey());
            $model::query()->where('parent_id', $root->getKey())->where('id', '<>', $parent->getKey())->whereIn('uri', array_intersect($paths, self::OLD_ITEMS))
                ->update(['parent_id' => $parent->getKey()]);
            foreach ($group['items'] as $path => [$name, $icon]) {
                parent::createMenu($name, $path, $icon, $parent->getKey());
            }
        }

        $paths = fn (string ...$paths) => implode("\n/", $paths);
        parent::createPermission('Accounting', 'ext.hisab', 'hisab*');
        // For people who do a part of the work. None of them includes the setup.
        parent::createPermission('Accounting: enter', 'ext.hisab.entry', $paths('hisab', 'hisab/overview', 'hisab/entries*', 'hisab/receipts/*', 'hisab/dues*', 'hisab/payroll*', 'hisab/bank*', 'hisab/close*', 'hisab/vouchers')
            ."\nGET:/hisab/vouchers/*");
        parent::createPermission('Accounting: approve', 'ext.hisab.approve', $paths('hisab', 'hisab/overview', 'hisab/approvals*', 'hisab/vouchers/*'));
        parent::createPermission('Accounting: read', 'ext.hisab.report', $paths('hisab', 'hisab/overview', 'hisab/reports/*', 'hisab/entries', 'hisab/entries/*', 'hisab/receipts/*', 'hisab/payroll', 'hisab/payroll/*', 'hisab/bank', 'hisab/bank/*', 'hisab/close', 'hisab/budget', 'hisab/dues', 'hisab/vouchers', 'hisab/vouchers/*'), ['GET']);
    }
}
