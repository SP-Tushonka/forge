<?php

declare(strict_types=1);

use App\Enums\ReportNoteKind;
use App\Enums\ReportStatus;
use App\Enums\TrackingEventType;
use App\Facades\Track;
use App\Models\Mod;
use App\Models\ReportAction;
use App\Models\TrackingEvent;
use App\Models\User;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\Blade;
use Livewire\Livewire;

beforeEach(function (): void {
    $this->withoutDefer();
    $this->admin = User::factory()->admin()->create();
    $this->mod = Mod::factory()->create();
    $this->event = Track::eventSync(TrackingEventType::MOD_DISABLE, $this->mod, isModerationAction: true, reason: 'x');
    $this->toastText = fn (array $params): string => (string) ($params['slots']['text'] ?? '');
});

it('links an action to a report', function (): void {
    $report = pendingReportOn($this->mod);
    $toastText = $this->toastText;

    Livewire::actingAs($this->admin)
        ->test('pages::admin.moderation-actions')
        ->call('openLinkModal', $this->event->id)
        ->set('moderationReportId', $report->id)
        ->call('saveLink')
        ->assertHasNoErrors()
        ->assertSet('showLinkModal', false)
        ->assertDispatched('toast-show', fn (string $event, array $params): bool => $toastText($params) === 'Action linked to Report #'.$report->id.'.');

    expect(ReportAction::query()->count())->toBe(1)
        ->and($report->actions()->sole()->tracking_event_id)->toBe($this->event->id);
});

it('warns and changes nothing when the action is already linked', function (): void {
    $report = pendingReportOn($this->mod);
    ReportAction::factory()->create(['report_id' => $report->id, 'tracking_event_id' => $this->event->id]);
    $toastText = $this->toastText;

    Livewire::actingAs($this->admin)
        ->test('pages::admin.moderation-actions')
        ->call('openLinkModal', $this->event->id)
        ->set('moderationReportId', $report->id)
        ->set('moderationResolveReport', true)
        ->set('linkReason', 'Malware')
        ->call('saveLink')
        ->assertSet('showLinkModal', true)
        ->assertDispatched('toast-show', fn (string $event, array $params): bool => $toastText($params) === 'This action is already linked to Report #'.$report->id.'.');

    expect(ReportAction::query()->count())->toBe(1)
        ->and($report->fresh()->status)->toBe(ReportStatus::PENDING);
});

it('moves a link and writes both timeline entries', function (): void {
    $a = pendingReportOn($this->mod, ['status' => ReportStatus::RESOLVED]);
    $b = pendingReportOn($this->mod);
    ReportAction::factory()->create(['report_id' => $a->id, 'tracking_event_id' => $this->event->id]);
    $toastText = $this->toastText;
    $name = $this->event->event_display_name;

    Livewire::actingAs($this->admin)
        ->test('pages::admin.moderation-actions')
        ->call('openLinkModal', $this->event->id, $a->id)
        ->set('moderationReportId', $b->id)
        ->call('saveLink')
        ->assertHasNoErrors()
        ->assertDispatched('toast-show', fn (string $event, array $params): bool => $toastText($params) === 'Action moved to Report #'.$b->id.'.');

    $noteA = $a->notes()->latest('id')->first();
    $noteB = $b->notes()->latest('id')->first();

    expect(ReportAction::query()->pluck('report_id')->all())->toBe([$b->id])
        ->and($a->fresh()->status)->toBe(ReportStatus::RESOLVED)
        ->and($noteA->body)->toBe(sprintf('Moved action "%s" (#%d) to Report #%d.', $name, $this->event->id, $b->id))
        ->and($noteB->body)->toBe(sprintf('Moved action "%s" (#%d) here from Report #%d.', $name, $this->event->id, $a->id))
        ->and($noteA->kind)->toBe(ReportNoteKind::UPDATE)
        ->and($noteB->kind)->toBe(ReportNoteKind::UPDATE)
        ->and($noteA->user_id)->toBe($this->admin->id)
        ->and($noteB->user_id)->toBe($this->admin->id);
});

it('resolves the picked report with the reason', function (): void {
    $report = pendingReportOn($this->mod);

    Livewire::actingAs($this->admin)
        ->test('pages::admin.moderation-actions')
        ->call('openLinkModal', $this->event->id)
        ->set('moderationReportId', $report->id)
        ->set('moderationResolveReport', true)
        ->set('linkReason', 'Malware')
        ->call('saveLink')
        ->assertHasNoErrors();

    expect($report->fresh()->status)->toBe(ReportStatus::RESOLVED)
        ->and($report->notes()->sole()->body)->toBe('Malware');
});

it('resolves the picked report on a move', function (): void {
    $a = pendingReportOn($this->mod);
    $b = pendingReportOn($this->mod);
    ReportAction::factory()->create(['report_id' => $a->id, 'tracking_event_id' => $this->event->id]);

    Livewire::actingAs($this->admin)
        ->test('pages::admin.moderation-actions')
        ->call('openLinkModal', $this->event->id, $a->id)
        ->set('moderationReportId', $b->id)
        ->set('moderationResolveReport', true)
        ->set('linkReason', 'Handled elsewhere')
        ->call('saveLink')
        ->assertHasNoErrors();

    expect(ReportAction::query()->pluck('report_id')->all())->toBe([$b->id])
        ->and($b->fresh()->status)->toBe(ReportStatus::RESOLVED)
        ->and($b->notes()->where('kind', ReportNoteKind::RESOLVED)->latest('id')->first()?->body)->toBe('Handled elsewhere')
        ->and($a->fresh()->status)->toBe(ReportStatus::PENDING);
});

it('refuses resolving with a blank reason', function (): void {
    $report = pendingReportOn($this->mod);

    Livewire::actingAs($this->admin)
        ->test('pages::admin.moderation-actions')
        ->call('openLinkModal', $this->event->id)
        ->set('moderationReportId', $report->id)
        ->set('moderationResolveReport', true)
        ->set('linkReason', '  ')
        ->call('saveLink')
        ->assertHasErrors(['linkReason' => 'A reason is required to resolve the report.']);

    expect(ReportAction::query()->count())->toBe(0)
        ->and($report->fresh()->status)->toBe(ReportStatus::PENDING);
});

it('refuses entries that are not in the moderation log', function (): void {
    $event = Track::eventSync(TrackingEventType::MOD_DISABLE, $this->mod, isModerationAction: false, reason: 'x');

    expect(fn () => Livewire::actingAs($this->admin)
        ->test('pages::admin.moderation-actions')
        ->call('openLinkModal', $event->id))->toThrow(ModelNotFoundException::class);
});

it('refuses a move to the report it is leaving', function (): void {
    $a = pendingReportOn($this->mod);
    ReportAction::factory()->create(['report_id' => $a->id, 'tracking_event_id' => $this->event->id]);

    Livewire::actingAs($this->admin)
        ->test('pages::admin.moderation-actions')
        ->call('openLinkModal', $this->event->id, $a->id)
        ->set('moderationReportId', $a->id)
        ->call('saveLink')
        ->assertHasErrors(['moderationReportId' => 'Pick a report other than Report #'.$a->id.'.']);

    expect(ReportAction::query()->count())->toBe(1);
});

it('refuses a deleted report', function (): void {
    $report = pendingReportOn($this->mod);

    $component = Livewire::actingAs($this->admin)
        ->test('pages::admin.moderation-actions')
        ->call('openLinkModal', $this->event->id)
        ->set('moderationReportId', $report->id);

    $report->delete();

    $component->call('saveLink')
        ->assertHasErrors(['moderationReportId' => 'The selected report no longer exists.']);

    expect(ReportAction::query()->count())->toBe(0);
});

it('refuses a move whose link was detached meanwhile', function (): void {
    $a = pendingReportOn($this->mod);
    $b = pendingReportOn($this->mod);
    $link = ReportAction::factory()->create(['report_id' => $a->id, 'tracking_event_id' => $this->event->id]);

    $component = Livewire::actingAs($this->admin)
        ->test('pages::admin.moderation-actions')
        ->call('openLinkModal', $this->event->id, $a->id)
        ->set('moderationReportId', $b->id);

    $link->delete();

    $component->call('saveLink')
        ->assertHasErrors(['moderationReportId' => 'This action is no longer linked to Report #'.$a->id.'.']);

    expect(ReportAction::query()->count())->toBe(0)
        ->and($b->notes()->count())->toBe(0);
});

it('leaves the losing report out of the picker during a move', function (): void {
    $this->actingAs($this->admin);
    $a = pendingReportOn($this->mod);
    $b = pendingReportOn(Mod::factory()->create());

    $html = Blade::render('<x-moderation.report-picker :exclude="$exclude" />', ['exclude' => $a->id]);

    expect($html)->not->toContain(e($a->pickerLabel()))
        ->and($html)->toContain(e($b->pickerLabel()));
});

it('warns when the report centre links an action twice', function (): void {
    $report = pendingReportOn($this->mod);
    ReportAction::factory()->create(['report_id' => $report->id, 'tracking_event_id' => $this->event->id]);
    $toastText = $this->toastText;

    Livewire::actingAs($this->admin)
        ->test('pages::admin.report-centre')
        ->call('openLinkActionModal', $report->id)
        ->set('selectedTrackingEventId', $this->event->id)
        ->call('linkExistingAction')
        ->assertDispatched('toast-show', fn (string $event, array $params): bool => $toastText($params) === 'This action is already linked to Report #'.$report->id.'.');

    expect(TrackingEvent::query()->count())->toBe(1)
        ->and(ReportAction::query()->count())->toBe(1);
});
