<?php

declare(strict_types=1);

use App\Actions\ModIssues\CreateModIssue;
use App\Enums\CollaboratorPermission;
use App\Enums\IssueNotificationLevel;
use App\Enums\ModIssueStatus;
use App\Enums\ModIssueType;
use App\Models\ModIssue;
use App\Models\PublishingBlock;
use App\Models\User;
use App\Notifications\NewModIssueNotification;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Validation\ValidationException;

beforeEach(function (): void {
    Queue::fake();
    Notification::fake();

    $this->mod = modWithIssues();
    $this->author = User::factory()->create();
    $this->mod->addCollaborator($this->author);
    $this->reporter = User::factory()->create();
    $this->versionId = $this->mod->versions()->value('id');
});

function openIssue(object $test, ?ModIssueType $type = null): ModIssue
{
    return resolve(CreateModIssue::class)->execute(
        $test->reporter,
        $test->mod,
        $type ?? ModIssueType::Bug,
        'Crash on load',
        'It crashes as soon as the raid starts.',
        $test->versionId,
    );
}

it('censors the reported title and body', function (): void {
    config()->set('censor.words', 'tackle');

    $issue = resolve(CreateModIssue::class)->execute(
        $this->reporter,
        $this->mod,
        ModIssueType::Bug,
        'Tackle crash',
        'The tackle breaks on load.',
        $this->versionId,
    );

    expect($issue->refresh()->title)->toBe('T∗∗∗∗∗ crash')
        ->and($issue->body)->toBe('The t∗∗∗∗∗ breaks on load.');
});

it('numbers issues per mod and never reuses a deleted number', function (): void {
    $first = openIssue($this);
    $first->delete();

    $second = openIssue($this);

    expect($first->number)->toBe(1)
        ->and($second->number)->toBe(2)
        ->and($second->status)->toBe(ModIssueStatus::New);
});

it('keeps the affected version for bugs and drops it for feature requests', function (): void {
    expect(openIssue($this)->affected_mod_version_id)->toBe($this->versionId)
        ->and(openIssue($this, ModIssueType::Feature)->affected_mod_version_id)->toBeNull();
});

it('stores the affected build for bugs and drops it for feature requests', function (): void {
    $buildId = $this->mod->versions()->firstOrFail()->builds()->value('id');

    $bug = resolve(CreateModIssue::class)->execute($this->reporter, $this->mod, ModIssueType::Bug, 'Crash on load', 'It crashes as soon as the raid starts.', $this->versionId, $buildId);
    $feature = resolve(CreateModIssue::class)->execute($this->reporter, $this->mod, ModIssueType::Feature, 'Add a toggle', 'A switch for the new behaviour would help.', $this->versionId, $buildId);

    expect($bug->affected_mod_version_build_id)->toBe($buildId)
        ->and($bug->affectedBuild->is($this->mod->versions()->firstOrFail()->builds()->sole()))->toBeTrue()
        ->and($feature->affected_mod_version_build_id)->toBeNull();
});

it('subscribes the reporter and triagers, and notifies the triagers', function (): void {
    $issue = openIssue($this);

    expect($issue->isUserSubscribed($this->reporter))->toBeTrue()
        ->and($issue->isUserSubscribed($this->author))->toBeTrue()
        ->and($issue->isUserSubscribed($this->mod->owner))->toBeTrue();

    Notification::assertSentTo([$this->mod->owner, $this->author], NewModIssueNotification::class);
    Notification::assertNotSentTo($this->reporter, NewModIssueNotification::class);
});

it('notifies and subscribes only the owner and TriageIssues holders on a new issue', function (): void {
    $lua = User::factory()->create();
    $mira = User::factory()->create();
    $this->mod->addCollaborator($lua, [CollaboratorPermission::TriageIssues]);
    $this->mod->addCollaborator($mira, array_values(array_filter(
        CollaboratorPermission::applicableTo($this->mod),
        fn (CollaboratorPermission $permission): bool => $permission !== CollaboratorPermission::TriageIssues,
    )));

    $issue = openIssue($this);

    expect($issue->isUserSubscribed($lua))->toBeTrue()
        ->and($issue->isUserSubscribed($mira))->toBeFalse();

    Notification::assertSentTo([$this->mod->owner, $lua], NewModIssueNotification::class);
    Notification::assertNotSentTo($mira, NewModIssueNotification::class);
});

it('leaves a blocked owner out of the triagers', function (): void {
    PublishingBlock::factory()->for($this->mod->owner)->create();

    $issue = openIssue($this);

    expect($issue->isUserSubscribed($this->mod->owner))->toBeFalse();
    Notification::assertNotSentTo($this->mod->owner, NewModIssueNotification::class);
    Notification::assertSentTo($this->author, NewModIssueNotification::class);
});

it('leaves a blocked teammate out of the triagers', function (): void {
    PublishingBlock::factory()->for($this->author)->create();

    $issue = openIssue($this);

    expect($issue->isUserSubscribed($this->author))->toBeFalse();
    Notification::assertNotSentTo($this->author, NewModIssueNotification::class);
    Notification::assertSentTo($this->mod->owner, NewModIssueNotification::class);
});

it('refuses a type the mod does not accept', function (): void {
    $this->mod->update(['disabled_issue_types' => [ModIssueType::Question->value]]);

    expect(fn (): ModIssue => openIssue($this, ModIssueType::Question))
        ->toThrow(ValidationException::class);
});

it('leaves out triagers who muted the mod or switched issue notifications off', function (): void {
    $this->author->mute($this->mod);
    $this->mod->owner->update(['issue_notifications' => IssueNotificationLevel::Off]);

    $issue = openIssue($this);

    expect($issue->isUserSubscribed($this->author))->toBeFalse();
    Notification::assertNothingSent();
});
