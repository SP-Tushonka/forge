<?php

declare(strict_types=1);

use App\Enums\ReportStatus;
use App\Enums\TrackingEventType;
use App\Facades\Track;
use App\Models\Mod;
use App\Models\Report;
use App\Models\ReportAction;
use App\Models\User;
use App\Services\ReportActionService;
use App\Support\ModerationReportLink;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Validation\ValidationException;

beforeEach(function (): void {
    $this->service = resolve(ReportActionService::class);
    $this->actingAs(User::factory()->admin()->create());
    $this->mod = Mod::factory()->create();
    $this->report = Report::factory()->create([
        'reportable_type' => Mod::class,
        'reportable_id' => $this->mod->id,
        'status' => ReportStatus::PENDING,
    ]);
});

it('links every moderation entry written inside the wrapper', function (): void {
    $result = $this->service->linkWhile($this->report->id, false, '', function (): void {
        Track::eventSync(TrackingEventType::MOD_DISABLE, $this->mod, isModerationAction: true, reason: 'x');
        Track::eventSync(TrackingEventType::MOD_UNFEATURE, $this->mod, isModerationAction: true, reason: 'x');
    });

    expect($result->linked)->toBe(2)
        ->and($this->report->actions()->count())->toBe(2)
        ->and($this->report->fresh()->status)->toBe(ReportStatus::PENDING)
        ->and(resolve(ModerationReportLink::class)->report)->toBeNull()
        ->and(resolve(ModerationReportLink::class)->linked)->toBe(0);
});

it('ignores entries that are not moderation actions', function (): void {
    $result = $this->service->linkWhile($this->report->id, false, '', function (): void {
        Track::eventSync(TrackingEventType::MOD_DISABLE, $this->mod, isModerationAction: false);
    });

    expect($result->linked)->toBe(0)
        ->and(ReportAction::query()->count())->toBe(0)
        ->and($result->warning())->toBe('This action was not logged as a moderation action, so it was not linked to the report.');
});

it('runs the action untouched when no report is picked', function (): void {
    $ran = false;

    $result = $this->service->linkWhile(null, true, '', function () use (&$ran): void {
        $ran = true;
        Track::eventSync(TrackingEventType::MOD_DISABLE, $this->mod, isModerationAction: true);
    });

    expect($result)->toBeNull()
        ->and($ran)->toBeTrue()
        ->and(ReportAction::query()->count())->toBe(0);
});

it('resolves the report with the closing note after the action', function (): void {
    $result = $this->service->linkWhile($this->report->id, true, 'Malware', function (): void {
        Track::eventSync(TrackingEventType::MOD_DISABLE, $this->mod, isModerationAction: true, reason: 'Malware');
    });

    expect($result->closedMeanwhile)->toBeFalse()
        ->and($result->warning())->toBeNull()
        ->and($this->report->fresh()->status)->toBe(ReportStatus::RESOLVED)
        ->and($this->report->notes()->sole()->body)->toBe('Malware');
});

it('does not resolve when nothing was linked', function (): void {
    $this->service->linkWhile($this->report->id, true, 'Malware', fn (): null => null);

    expect($this->report->fresh()->status)->toBe(ReportStatus::PENDING)
        ->and($this->report->notes()->count())->toBe(0);
});

it('keeps the link and skips resolving when the report closed meanwhile', function (): void {
    $report = Report::factory()->resolved()->create([
        'reportable_type' => Mod::class,
        'reportable_id' => $this->mod->id,
    ]);
    $notes = $report->notes()->count();

    $result = $this->service->linkWhile($report->id, true, 'Malware', function (): void {
        Track::eventSync(TrackingEventType::MOD_DISABLE, $this->mod, isModerationAction: true, reason: 'Malware');
    });

    expect($result->linked)->toBe(1)
        ->and($result->closedMeanwhile)->toBeTrue()
        ->and($result->warning())->toBe('This report was closed in the meantime.')
        ->and($report->notes()->count())->toBe($notes);
});

it('links to an already closed report without a warning when not resolving', function (): void {
    $report = Report::factory()->dismissed()->create([
        'reportable_type' => Mod::class,
        'reportable_id' => $this->mod->id,
    ]);

    $result = $this->service->linkWhile($report->id, false, '', function (): void {
        Track::eventSync(TrackingEventType::MOD_DISABLE, $this->mod, isModerationAction: true);
    });

    expect($result->linked)->toBe(1)
        ->and($result->warning())->toBeNull()
        ->and($report->fresh()->status)->toBe(ReportStatus::DISMISSED);
});

it('empties the holder when the action throws', function (): void {
    expect(fn () => $this->service->linkWhile($this->report->id, true, 'Malware', function (): void {
        Track::eventSync(TrackingEventType::MOD_DISABLE, $this->mod, isModerationAction: true, reason: 'Malware');

        throw new RuntimeException('boom');
    }))->toThrow(RuntimeException::class, 'boom');

    Track::eventSync(TrackingEventType::MOD_UNFEATURE, $this->mod, isModerationAction: true);

    expect($this->report->actions()->count())->toBe(1)
        ->and(ReportAction::query()->count())->toBe(1)
        ->and($this->report->fresh()->status)->toBe(ReportStatus::PENDING)
        ->and(resolve(ModerationReportLink::class)->report)->toBeNull()
        ->and(resolve(ModerationReportLink::class)->linked)->toBe(0);
});

it('rejects a deleted report before the action runs', function (): void {
    $id = $this->report->id;
    $this->report->delete();
    $ran = false;

    try {
        $this->service->linkWhile($id, false, '', function () use (&$ran): void {
            $ran = true;
        });
        $this->fail('Expected a ValidationException.');
    } catch (ValidationException $validationException) {
        expect($validationException->errors())->toBe(['moderationReportId' => ['The selected report no longer exists.']]);
    }

    expect($ran)->toBeFalse();
});

it('rejects resolving with a blank note before the action runs', function (): void {
    $ran = false;

    try {
        $this->service->linkWhile($this->report->id, true, '  ', function () use (&$ran): void {
            $ran = true;
        });
        $this->fail('Expected a ValidationException.');
    } catch (ValidationException $validationException) {
        expect($validationException->errors())->toBe(['reason' => ['A reason is required to resolve the report.']]);
    }

    expect($ran)->toBeFalse();
});

it('forbids users who cannot update reports', function (): void {
    $this->actingAs(User::factory()->create());
    $ran = false;

    try {
        $this->service->linkWhile($this->report->id, false, '', function () use (&$ran): void {
            $ran = true;
        });
        $this->fail('Expected an AuthorizationException.');
    } catch (AuthorizationException) {
        expect($ran)->toBeFalse();
    }
});
