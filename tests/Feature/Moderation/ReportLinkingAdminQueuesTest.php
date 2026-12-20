<?php

declare(strict_types=1);

use App\Contracts\SpamChecker;
use App\Enums\ModClaimStatus;
use App\Enums\ModDiscordThreadStatus;
use App\Enums\ReportStatus;
use App\Enums\SpamStatus;
use App\Enums\TrackingEventType;
use App\Models\Comment;
use App\Models\Mod;
use App\Models\ModClaim;
use App\Models\ModDiscordThread;
use App\Models\User;
use Illuminate\Support\Facades\Config;
use Livewire\Livewire;
use Mockery\MockInterface;

beforeEach(function (): void {
    Config::set('akismet.enabled', false);
    Config::set('discord-panel.enabled', true);
    Config::set('discord-panel.guild_id', '1449152187339276000');
    $this->staff = User::factory()->admin()->create();
    $this->actingAs($this->staff);
});

it('links a claim decision', function (): void {
    $mod = Mod::factory()->create(['owner_id' => null]);
    $claim = ModClaim::factory()->escalated()->create(['mod_id' => $mod->id]);
    $report = pendingReportOn($mod);

    Livewire::test('pages::admin.mod-claims')
        ->call('confirm', $claim->id, 'reject')
        ->set('claimReason', 'Token missing')
        ->set('claimUserMessage', 'We could not verify it.')
        ->set('moderationReportId', $report->id)
        ->set('moderationResolveReport', true)
        ->call('decide')
        ->assertHasNoErrors()
        ->assertSet('moderationReportId', null)
        ->assertSet('moderationResolveReport', false);

    expect($claim->fresh()->status)->toBe(ModClaimStatus::Rejected)
        ->and($report->actions()->sole()->trackingEvent->event_name)->toBe(TrackingEventType::MOD_CLAIM_REJECTED->value)
        ->and($report->fresh()->status)->toBe(ReportStatus::RESOLVED);
});

it('links a thread denial', function (): void {
    $request = ModDiscordThread::factory()->create();
    $report = pendingReportOn($request->mod);

    Livewire::test('pages::admin.approvals')
        ->call('confirm', $request->id, 'deny')
        ->set('reason', 'Not a mod thread')
        ->set('moderationReportId', $report->id)
        ->call('deny')
        ->assertHasNoErrors()
        ->assertSet('moderationReportId', null);

    expect($request->fresh()->status)->toBe(ModDiscordThreadStatus::Denied)
        ->and($report->actions()->sole()->trackingEvent->event_name)->toBe(TrackingEventType::DISCORD_THREAD_DENIED->value)
        ->and($report->fresh()->status)->toBe(ReportStatus::PENDING);
});

it('links a spam confirmation and rejects resolving it without a note', function (): void {
    $this->mock(SpamChecker::class, fn (MockInterface $mock) => $mock->shouldIgnoreMissing());

    $comment = Comment::factory()->create([
        'commentable_type' => Mod::class,
        'commentable_id' => Mod::factory()->create()->id,
        'user_id' => User::factory()->create()->id,
    ]);
    $comment->update(['spam_status' => SpamStatus::SPAM]);
    $report = pendingReportOn($comment);

    $page = Livewire::test('pages::admin.spam-review')
        ->call('openActionModal', $comment->id, 'confirm_spam')
        ->set('moderationReportId', $report->id)
        ->set('moderationResolveReport', true)
        ->call('executeAction')
        ->assertHasErrors('actionNote');

    expect($report->actions()->count())->toBe(0);

    $page->set('actionNote', 'Obvious spam')
        ->call('executeAction')
        ->assertHasNoErrors()
        ->assertSet('moderationReportId', null);

    expect($report->actions()->sole()->trackingEvent->event_name)->toBe(TrackingEventType::COMMENT_MARK_SPAM->value)
        ->and($report->fresh()->status)->toBe(ReportStatus::RESOLVED);
});
