<?php

declare(strict_types=1);

use App\Enums\CollaboratorPermission;
use App\Enums\ModIssueStatus;
use App\Enums\ModIssueType;
use App\Models\ModIssue;
use App\Models\User;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;

beforeEach(function (): void {
    Queue::fake();
    Notification::fake();
    $this->withoutDefer();

    $this->mod = modWithIssues();
    $this->owner = $this->mod->owner;
    $this->issue = ModIssue::factory()->for($this->mod)->create();
});

it('refuses anyone but managers and staff', function (): void {
    Livewire::actingAs(User::factory()->create())
        ->test('mod-issue.manage-panel', ['issueId' => $this->issue->id])
        ->assertForbidden();
});

it('moves the issue along and tells the page', function (): void {
    Livewire::actingAs($this->owner)
        ->test('mod-issue.manage-panel', ['issueId' => $this->issue->id])
        ->set('status', ModIssueStatus::InProgress->value)
        ->call('saveStatus')
        ->assertHasNoErrors()
        ->assertDispatched('mod-issue-updated');

    expect($this->issue->fresh()?->status)->toBe(ModIssueStatus::InProgress);
});

it('asks which issue a duplicate duplicates', function (): void {
    Livewire::actingAs($this->owner)
        ->test('mod-issue.manage-panel', ['issueId' => $this->issue->id])
        ->set('status', ModIssueStatus::Duplicate->value)
        ->call('saveStatus')
        ->assertHasErrors('duplicateOfId');
});

it('saves a normalised fixed version and rejects nonsense', function (): void {
    Livewire::actingAs($this->owner)
        ->test('mod-issue.manage-panel', ['issueId' => $this->issue->id])
        ->set('fixedVersion', 'v2.0.0')
        ->call('saveDetails')
        ->assertHasNoErrors()
        ->assertSet('fixedVersion', '2.0.0')
        ->set('fixedVersion', 'next week')
        ->call('saveDetails')
        ->assertHasErrors('fixedVersion');
});

it('keeps an issue own type in the dropdown after the owner switches that type off', function (): void {
    $this->issue->update(['type' => ModIssueType::Question]);
    $this->mod->update(['disabled_issue_types' => [ModIssueType::Question->value]]);

    Livewire::actingAs($this->owner)
        ->test('mod-issue.manage-panel', ['issueId' => $this->issue->id])
        ->assertSee('Question')
        ->assertSee('Bug');
});

it('locks and deletes, and lets staff restore', function (): void {
    $panel = Livewire::actingAs($this->owner)->test('mod-issue.manage-panel', ['issueId' => $this->issue->id]);

    $panel->call('toggleLock');
    expect($this->issue->fresh()?->isLocked())->toBeTrue();

    $panel->call('deleteIssue');
    expect($this->issue->fresh()?->trashed())->toBeTrue();

    Livewire::actingAs(User::factory()->moderator()->create())
        ->test('mod-issue.manage-panel', ['issueId' => $this->issue->id])
        ->call('restoreIssue');

    expect($this->issue->fresh()?->trashed())->toBeFalse();
});

it('gates lock and delete buttons separately in the issue manage panel', function (): void {
    $triager = User::factory()->create();
    $this->mod->addCollaborator($triager, [CollaboratorPermission::TriageIssues]);

    Livewire::actingAs($triager)
        ->test('mod-issue.manage-panel', ['issueId' => $this->issue->id])
        ->assertSeeHtml('data-test="issue-status-select"')
        ->assertDontSeeHtml('data-test="issue-lock-toggle"')
        ->assertDontSeeHtml('data-test="issue-delete"')
        ->call('toggleLock')
        ->assertForbidden();

    expect($this->issue->fresh()?->isLocked())->toBeFalse();
});

it('lets a member holding only Lock issues lock without triaging', function (): void {
    $locker = User::factory()->create();
    $this->mod->addCollaborator($locker, [CollaboratorPermission::LockIssues]);

    $panel = Livewire::actingAs($locker)
        ->test('mod-issue.manage-panel', ['issueId' => $this->issue->id])
        ->assertSeeHtml('data-test="issue-lock-toggle"')
        ->assertDontSeeHtml('data-test="issue-status-select"')
        ->assertDontSeeHtml('data-test="issue-delete"');

    $panel->call('toggleLock');
    expect($this->issue->fresh()?->isLocked())->toBeTrue();

    $panel->set('status', ModIssueStatus::InProgress->value)
        ->call('saveStatus')
        ->assertForbidden();
});

it('shows a BanFromIssues-only member just the Ban reporter control', function (): void {
    $banner = User::factory()->create();
    $this->mod->addCollaborator($banner, [CollaboratorPermission::BanFromIssues]);

    Livewire::actingAs($banner)
        ->test('mod-issue.manage-panel', ['issueId' => $this->issue->id])
        ->assertOk()
        ->assertSeeHtml('data-test="issue-ban-reporter"')
        ->assertDontSeeHtml('data-test="issue-status-select"')
        ->assertDontSeeHtml('data-test="issue-lock-toggle"')
        ->assertDontSeeHtml('data-test="issue-delete"')
        ->assertDontSeeHtml('data-test="issue-manage-nothing"');
});

it('tells a BanFromIssues-only member when the reporter cannot be banned', function (): void {
    $banner = User::factory()->create();
    $reporter = User::factory()->create();
    $this->mod->addCollaborator($banner, [CollaboratorPermission::BanFromIssues]);
    $this->mod->addCollaborator($reporter, [CollaboratorPermission::PinComments]);
    $issue = ModIssue::factory()->for($this->mod)->for($reporter)->create();

    Livewire::actingAs($banner)
        ->test('mod-issue.manage-panel', ['issueId' => $issue->id])
        ->assertOk()
        ->assertSeeHtml('data-test="issue-manage-nothing"')
        ->assertDontSeeHtml('data-test="issue-ban-reporter"');
});
