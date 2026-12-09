<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\ModVersionBuildService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Description('Catch up mod version builds with versions written by old code; run after every deploy and rollback')]
#[Signature('app:reconcile-builds')]
final class ReconcileBuildsCommand extends Command
{
    public function handle(ModVersionBuildService $service): int
    {
        $result = $service->reconcile();

        $this->info(sprintf(
            'Created %d builds, copied old-code edits onto %d builds, attached %d verification results.',
            $result['created'],
            $result['pulled'],
            $result['attached'],
        ));

        return Command::SUCCESS;
    }
}
