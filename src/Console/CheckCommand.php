<?php

namespace SuperAdmin\Admin\Hisab\Console;

use Illuminate\Console\Command;
use OpenHisab\Ledger;
use SuperAdmin\Admin\Hisab\CurrentCompany;

class CheckCommand extends Command
{
    protected $signature = 'hisab:check {company? : Company id (default: the configured or only company)}';

    protected $description = 'Check the books: balances, numbering, locks, and records changed outside the application';

    public function handle(CurrentCompany $company, Ledger $ledger): int
    {
        $id = (int) ($this->argument('company') ?? $company->id());
        if ($id === 0) {
            $this->error('Give a company id.');

            return self::INVALID;
        }

        $failed = array_filter($company->run($id, fn () => $ledger->integrityChecks($id)));
        foreach ($failed as $check => $rows) {
            $this->error("{$check}: ".count($rows).' problem(s)');
            foreach (array_slice($rows, 0, 10) as $row) {
                $this->line('  '.json_encode($row, JSON_UNESCAPED_UNICODE));
            }
        }
        if ($failed === []) {
            $this->info('All checks passed.');
        }

        return $failed === [] ? self::SUCCESS : self::FAILURE;
    }
}
