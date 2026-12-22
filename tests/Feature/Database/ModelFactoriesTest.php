<?php

declare(strict_types=1);

use App\Models\CollaboratorGrant;
use App\Models\ModIssueEvent;
use App\Models\ModSptLineDailyDownload;
use App\Models\NotificationMute;
use App\Models\ReportNote;
use Illuminate\Database\Eloquent\Model;

it('creates a row from the factory', function (string $model): void {
    $row = $model::factory()->create();

    expect($row)->toBeInstanceOf(Model::class)
        ->and($row->exists)->toBeTrue();
})->with([
    CollaboratorGrant::class,
    ModIssueEvent::class,
    ModSptLineDailyDownload::class,
    NotificationMute::class,
    ReportNote::class,
]);
