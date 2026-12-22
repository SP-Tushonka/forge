<?php

declare(strict_types=1);

use App\Models\Comment;
use App\Models\Mod;
use App\Models\User;
use App\Models\UserWarning;

const WARN_PICKER_SELECT = 'dialog[open] ui-select >> nth=1';

function warnPickerState(): string
{
    return 'Livewire.all().filter((c) => c.$wire.moderationWarn !== undefined)';
}

it('sends the author when the single checkbox is ticked', function (): void {
    config()->set('honeypot.enabled', false);
    $this->actingAs(User::factory()->admin()->create(['timezone' => 'UTC']));
    $author = User::factory()->create(['name' => 'Solo Author']);
    $mod = modWithIssues(['name' => 'Commented Mod']);
    $comment = Comment::factory()->create([
        'commentable_id' => $mod->id,
        'commentable_type' => Mod::class,
        'user_id' => $author->id,
        'body' => 'A comment that earns a warning.',
    ]);

    $page = visit($mod->detail_url.'#comments')
        ->on()->desktop()->resize(1280, 900)
        ->waitForText($comment->body);

    $page->click('@comment-actions-'.$comment->id)
        ->click('.comment-container-'.$comment->id.' [role=menuitem]:has-text("Soft Delete")')
        ->waitForText('Warn Solo Author')
        ->click('dialog[open] :text("Warn Solo Author")')
        ->waitForText('active warning')
        ->type('dialog[open] textarea >> nth=0', 'Rule violation')
        ->type('dialog[open] textarea >> nth=1', 'Please keep it civil')
        ->click('dialog[open] button:has-text("Soft-delete Comment")')
        ->waitForText('Comment was deleted on')
        ->assertNoJavaScriptErrors();

    $warning = UserWarning::query()->where('user_id', $author->id)->sole();

    expect($warning->reason)->toBe('Rule violation')
        ->and($warning->user_message)->toBe('Please keep it civil');
});

it('clears a ticked warning when another modal opens', function (): void {
    config()->set('honeypot.enabled', false);
    $this->actingAs(User::factory()->admin()->create(['timezone' => 'UTC']));
    $mod = modWithIssues(['name' => 'Team Mod']);
    $mod->owner->update(['name' => 'Team Owner']);
    $maintainer = User::factory()->create(['name' => 'Team Maintainer']);
    $mod->addCollaborator($maintainer);

    $confirm = 'dialog[open] button:has-text("Disable")';

    $page = visit(route('mod.show', [$mod->id, $mod->slug]))->on()->desktop()->resize(1280, 900);

    $page->click('[x-data*="menuLoaded"] button[aria-haspopup] >> nth=0')
        ->click('button[role=menuitem]:has-text("Disable Mod")')
        ->waitForText('Warn a team member')
        ->type('dialog[open] textarea >> nth=0', 'Malware')
        ->type('dialog[open] textarea >> nth=1', 'Your mod was disabled')
        ->assertButtonEnabled($confirm)
        ->click('dialog[open] :text("Warn a team member")')
        ->waitForText('Who to warn')
        ->assertSeeIn('dialog[open]', 'Pick a user...')
        ->assertButtonDisabled($confirm)
        ->click(WARN_PICKER_SELECT)
        ->click('dialog[open] ui-option:has-text("Team Maintainer")')
        ->assertDontSeeIn('dialog[open]', 'Pick a user...')
        ->assertButtonEnabled($confirm)
        ->keys('dialog[open]', 'Escape')
        ->click('[x-data*="menuLoaded"] button[aria-haspopup] >> nth=0')
        ->click('button[role=menuitem]:has-text("Delete Mod")')
        ->waitForText('Permanent deletion')
        ->assertMissing('dialog[open] :text("Who to warn")')
        ->assertNoJavaScriptErrors();

    $state = $page->script(warnPickerState().'.map((c) => [c.$wire.moderationWarn, c.$wire.moderationWarnUserId])');

    expect($state)->not->toBeEmpty()
        ->and(collect($state)->flatten(1)->filter(fn ($value): bool => $value !== false && $value !== null))->toBeEmpty();
});

it('does not let a greyed-out candidate be picked', function (): void {
    config()->set('honeypot.enabled', false);
    $this->actingAs(User::factory()->moderator()->create(['timezone' => 'UTC']));
    $mod = modWithIssues(['name' => 'Greyed Mod']);
    $mod->owner->update(['name' => 'Plain Owner']);
    $fellowMod = User::factory()->moderator()->create(['name' => 'Fellow Moderator']);
    $mod->addCollaborator($fellowMod);

    $confirm = 'dialog[open] button:has-text("Disable")';

    $page = visit(route('mod.show', [$mod->id, $mod->slug]))->on()->desktop()->resize(1280, 900);

    $page->click('[x-data*="menuLoaded"] button[aria-haspopup] >> nth=0')
        ->click('button[role=menuitem]:has-text("Disable Mod")')
        ->waitForText('Warn a team member')
        ->type('dialog[open] textarea >> nth=0', 'Malware')
        ->type('dialog[open] textarea >> nth=1', 'Your mod was disabled')
        ->click('dialog[open] :text("Warn a team member")')
        ->waitForText('Who to warn')
        ->click(WARN_PICKER_SELECT)
        ->assertSeeIn('dialog[open]', "Fellow Moderator (can't be warned)")
        ->click('dialog[open] ui-option:has-text("Fellow Moderator")', ['force' => true])
        ->assertSeeIn('dialog[open]', 'Pick a user...')
        ->assertButtonDisabled($confirm)
        ->assertNoJavaScriptErrors();
});
