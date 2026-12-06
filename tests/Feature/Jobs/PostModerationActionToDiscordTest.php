<?php

declare(strict_types=1);

use App\Enums\ReportNoteKind;
use App\Enums\ReportReason;
use App\Enums\ReportStatus;
use App\Enums\TrackingEventType;
use App\Facades\Track;
use App\Jobs\PostModerationActionToDiscord;
use App\Models\Addon;
use App\Models\AddonVersion;
use App\Models\Mod;
use App\Models\Report;
use App\Models\ReportNote;
use App\Models\User;
use Illuminate\Http\Client\Request;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

const MODERATION_WEBHOOK = 'https://discord.com/api/webhooks/test-moderation';

beforeEach(function (): void {
    // Keeps TrackService's own dispatch from posting while these tests build jobs by hand.
    Queue::fake();
    config(['discord-alerts.webhook_urls.moderation' => MODERATION_WEBHOOK]);

    $this->actingAs(User::factory()->admin()->create(['name' => 'StaffMember']));
    $this->offender = User::factory()->create(['name' => 'Offender', 'email' => 'old@example.test']);
});

/**
 * @param  array<string, mixed>  $data
 */
function moderationJob(TrackingEventType $type, mixed $trackable = null, array $data = [], ?string $reason = null): PostModerationActionToDiscord
{
    $event = Track::eventSync($type, $trackable, $data, isModerationAction: true, reason: $reason);

    return PostModerationActionToDiscord::forEvent($event, $trackable);
}

/**
 * @return Collection<string, string>
 */
function embedFields(PostModerationActionToDiscord $job): Collection
{
    return collect($job->payload['embeds'][0]['fields'])->pluck('value', 'name');
}

it('builds a ban embed with target, moderator and reason', function (): void {
    $job = moderationJob(TrackingEventType::USER_BAN, $this->offender, reason: 'Malware links');
    $embed = $job->payload['embeds'][0];
    $fields = embedFields($job);

    expect($embed['title'])->toBe('Banned user')
        ->and($embed['color'])->toBe(0xE74C3C)
        ->and($fields->keys()->all())->toBe(['Target', 'Moderator', 'Reason'])
        ->and($fields['Target'])->toContain('Offender')->toContain($this->offender->profile_url)
        ->and($fields['Moderator'])->toBe('StaffMember')
        ->and($fields['Reason'])->toBe('Malware links')
        ->and($job->payload['allowed_mentions'])->toBe(['parse' => []]);
});

it('never includes ip or email addresses', function (): void {
    $ipBan = moderationJob(TrackingEventType::IP_BAN, data: ['ip' => '203.0.113.7', 'user_id' => $this->offender->id], reason: 'Evasion');

    expect(json_encode($ipBan->payload))->not->toContain('203.0.113.7')
        ->and(embedFields($ipBan)->keys()->all())->toBe(['User', 'Moderator', 'Reason'])
        ->and(embedFields($ipBan)['User'])->toContain('Offender');

    $emailChange = moderationJob(TrackingEventType::USER_EMAIL_CHANGE, $this->offender, reason: 'Hijacked');

    expect(json_encode($emailChange->payload))->not->toContain('old@example.test');
});

it('names the banned user and the mod for issue bans', function (): void {
    $mod = Mod::factory()->create(['name' => 'Cool Mod']);

    $fields = embedFields(moderationJob(TrackingEventType::ISSUE_BAN, $mod, ['banned_user_id' => $this->offender->id]));

    expect($fields['Target'])->toContain('Cool Mod')
        ->and($fields['User'])->toContain('Offender');
});

it('keeps the name of deleted content without linking it', function (): void {
    $version = AddonVersion::factory()
        ->for(Addon::factory()->create(['name' => 'Neat Addon']))
        ->create(['version' => '1.2.3']);

    $job = moderationJob(TrackingEventType::ADDON_VERSION_DELETE, $version, reason: 'Malware');
    $version->deleteQuietly();

    expect(embedFields($job)['Target'])->toBe('Neat Addon v1.2.3');
});

it('drops a whitespace-only reason, which discord would reject', function (): void {
    $job = moderationJob(TrackingEventType::USER_WARN, $this->offender, reason: "   \n ");

    expect(embedFields($job)->keys()->all())->toBe(['Target', 'Moderator']);
});

it('escapes markdown in names so they cannot render as links', function (): void {
    $this->offender->update(['name' => 'x](https://evil.test) [y']);

    $target = embedFields(moderationJob(TrackingEventType::USER_BAN, $this->offender))['Target'];

    expect($target)->toStartWith('[x\]\(https://evil.test\) \[y](')
        ->and($target)->not->toContain('](https://evil.test)');
});

it('posts the payload to the moderation webhook', function (): void {
    Http::fake(['discord.com/*' => Http::response('', 204)]);
    $job = moderationJob(TrackingEventType::USER_WARN, $this->offender, reason: 'Rude');

    $job->handle();

    Http::assertSent(fn (Request $request): bool => $request->url() === MODERATION_WEBHOOK && $request->data() === $job->payload);
});

it('releases the job for the retry_after delay when rate limited', function (): void {
    Http::fake(['discord.com/*' => Http::response(['retry_after' => 2.4], 429)]);
    $job = moderationJob(TrackingEventType::USER_WARN, $this->offender)->withFakeQueueInteractions();

    $job->handle();

    $job->assertReleased(delay: 3);
});

it('throws on other discord errors so the queue retries', function (): void {
    Http::fake(['discord.com/*' => Http::response('', 500)]);
    $job = moderationJob(TrackingEventType::USER_WARN, $this->offender);

    expect(fn () => $job->handle())->toThrow(RequestException::class);
});

it('does nothing without a webhook', function (): void {
    Http::fake(['discord.com/*' => Http::response('', 204)]);
    $job = moderationJob(TrackingEventType::USER_WARN, $this->offender);
    config(['discord-alerts.webhook_urls.moderation' => null]);

    $job->handle();

    Http::assertNothingSent();
});

/**
 * @param  array<string, mixed>  $attributes
 */
function closedReport(Mod $mod, ReportStatus $status = ReportStatus::RESOLVED, array $attributes = []): Report
{
    return Report::factory()->create([
        'reportable_type' => Mod::class,
        'reportable_id' => $mod->id,
        'reason' => ReportReason::SPAM,
        'status' => $status,
        ...$attributes,
    ]);
}

function closingNote(Report $report): ReportNote
{
    return $report->notes()->create(['user_id' => auth()->id(), 'kind' => ReportNoteKind::from($report->status->value), 'body' => 'Looked fine']);
}

it('builds a closed report embed', function (ReportStatus $status, string $title, int $color): void {
    $mod = Mod::factory()->create(['name' => 'Cool Mod']);
    $report = closedReport($mod, $status);

    $job = PostModerationActionToDiscord::forReportClosure($report, closingNote($report));
    $embed = $job->payload['embeds'][0];
    $fields = embedFields($job);

    expect($embed['title'])->toBe(sprintf($title, $report->id))
        ->and($embed['color'])->toBe($color)
        ->and($embed['description'])->toContain(route('report-centre'))
        ->and($fields->keys()->all())->toBe(['Target', 'Report reason', 'Moderator', 'Note'])
        ->and($fields['Target'])->toContain('Cool Mod')->toContain($mod->getTrackingUrl())
        ->and($fields['Report reason'])->toBe(ReportReason::SPAM->label())
        ->and($fields['Moderator'])->toBe('StaffMember')
        ->and($fields['Note'])->toBe('Looked fine')
        ->and($job->payload['allowed_mentions'])->toBe(['parse' => []]);
})->with([
    [ReportStatus::RESOLVED, 'Report #%d resolved', 0x2ECC71],
    [ReportStatus::DISMISSED, 'Report #%d dismissed', 0x95A5A6],
]);

it('leaves out the target of a closed report whose content is gone', function (): void {
    $mod = Mod::factory()->create();
    $report = closedReport($mod);
    $mod->delete();
    $report = $report->fresh();

    $job = PostModerationActionToDiscord::forReportClosure($report, closingNote($report));

    expect(embedFields($job)->keys()->all())->toBe(['Report reason', 'Moderator', 'Note']);
});

it('never names the reporter in a closed report embed', function (): void {
    $reporter = User::factory()->create(['name' => 'SecretReporter']);
    $report = closedReport(Mod::factory()->create(), attributes: ['reporter_id' => $reporter->id]);

    $job = PostModerationActionToDiscord::forReportClosure($report, closingNote($report));

    expect(json_encode($job->payload))->not->toContain('SecretReporter');
});

it('escapes markdown in a closed report target', function (): void {
    $report = closedReport(Mod::factory()->create(['name' => 'x](https://evil.test) [y']));

    $target = embedFields(PostModerationActionToDiscord::forReportClosure($report, closingNote($report)))['Target'];

    expect($target)->toStartWith('[x\]\(https://evil.test\) \[y](');
});
