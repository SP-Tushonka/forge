<?php

declare(strict_types=1);

use App\Enums\ReportStatus;
use App\Enums\TrackingEventType;
use App\Models\Comment;
use App\Models\Mod;
use App\Models\User;
use Livewire\Livewire;

beforeEach(function (): void {
    $this->withoutDefer();
});

function commentOnMod(Mod $mod): Comment
{
    return Comment::factory()->create([
        'commentable_type' => Mod::class,
        'commentable_id' => $mod->id,
        'user_id' => User::factory()->create()->id,
    ]);
}

it('links a staff soft-delete to a report on the comment and resolves it', function (): void {
    $mod = Mod::factory()->create();
    $comment = commentOnMod($mod);
    $report = pendingReportOn($comment);

    Livewire::actingAs(User::factory()->admin()->create())
        ->test('comment-component', ['commentable' => $mod])
        ->call('confirmSoftDeleteComment', $comment->id)
        ->set('moderationReason', 'Abusive')
        ->set('moderationUserMessage', 'Your comment was removed')
        ->set('moderationReportId', $report->id)
        ->set('moderationResolveReport', true)
        ->call('softDeleteComment')
        ->assertHasNoErrors()
        ->assertSet('moderationReportId', null)
        ->assertSet('moderationResolveReport', false);

    expect($comment->fresh()->isDeleted())->toBeTrue()
        ->and($report->actions()->sole()->trackingEvent->event_name)->toBe(TrackingEventType::COMMENT_SOFT_DELETE->value)
        ->and($report->fresh()->status)->toBe(ReportStatus::RESOLVED);
});

it('links a staff pin but shows no picker to the comment owner', function (): void {
    $owner = User::factory()->create();
    $mod = Mod::factory()->create(['owner_id' => $owner->id]);
    $comment = commentOnMod($mod);
    $report = pendingReportOn($comment);

    Livewire::actingAs($owner)
        ->test('comment-component', ['commentable' => $mod])
        ->call('confirmPinComment', $comment->id)
        ->assertSet('showPinModal', true)
        ->assertDontSee('Related report (optional)');

    Livewire::actingAs(User::factory()->admin()->create())
        ->test('comment-component', ['commentable' => $mod])
        ->call('confirmPinComment', $comment->id)
        ->assertSee('Related report (optional)')
        ->set('moderationReportId', $report->id)
        ->call('pinComment')
        ->assertHasNoErrors();

    expect($report->actions()->sole()->trackingEvent->event_name)->toBe(TrackingEventType::COMMENT_PIN->value);
});

it('clears a stale pick when opening a staff confirm for another comment', function (): void {
    $mod = Mod::factory()->create();
    $first = commentOnMod($mod);
    $second = commentOnMod($mod);
    $report = pendingReportOn($first);

    Livewire::actingAs(User::factory()->admin()->create())
        ->test('comment-component', ['commentable' => $mod])
        ->set('moderationReportId', $report->id)
        ->set('moderationResolveReport', true)
        ->call('confirmSoftDeleteComment', $second->id)
        ->assertSet('showSoftDeleteModal', true)
        ->assertSet('moderationReportId', null)
        ->assertSet('moderationResolveReport', false);
});

it('clears the picker when a staff ruling refuses the delete', function (): void {
    $author = User::factory()->create();
    $mod = Mod::factory()->create();
    $comment = Comment::factory()->create([
        'commentable_type' => Mod::class,
        'commentable_id' => $mod->id,
        'user_id' => $author->id,
        'staff_moderated_at' => now(),
    ]);
    $report = pendingReportOn($comment);

    Livewire::actingAs($author)
        ->test('comment-component', ['commentable' => $mod])
        ->set('moderationReportId', $report->id)
        ->set('moderationResolveReport', true)
        ->call('confirmDeleteComment', $comment->id)
        ->assertSet('showStaffModeratedModal', true)
        ->assertSet('moderationReportId', null)
        ->assertSet('moderationResolveReport', false);
});
