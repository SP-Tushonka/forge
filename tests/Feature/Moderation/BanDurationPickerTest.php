<?php

declare(strict_types=1);

use App\Enums\ReportStatus;
use App\Models\Mod;
use App\Models\Report;
use App\Models\User;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

beforeEach(function (): void {
    $this->freezeSecond();
    $this->staff = User::factory()->admin()->create();
    $this->target = User::factory()->create();
    $this->actingAs($this->staff);
});

/**
 * Opens a ban dialog with everything but the length filled in.
 *
 * @return array{Testable, string} the page and the method that submits the ban
 */
function banDialog(string $dialog, User $target): array
{
    return match ($dialog) {
        'profile' => [
            Livewire::test('user.ban-action', ['user' => $target])->set('reason', 'Spam'),
            'ban',
        ],
        'user management' => [
            Livewire::test('pages::admin.user-management')->call('showBanUser', $target->id)->set('banReason', 'Spam'),
            'banUser',
        ],
        'report centre' => [
            Livewire::test('pages::admin.report-centre')
                ->call('openActionModal', Report::factory()->create([
                    'reportable_type' => Mod::class,
                    'reportable_id' => Mod::factory()->create(['owner_id' => $target->id])->id,
                    'status' => ReportStatus::PENDING,
                    'assignee_id' => auth()->id(),
                ])->id, 'ban_user')
                ->set('actionNote', 'Spam'),
            'executeAction',
        ],
    };
}

dataset('ban dialogs', ['profile', 'user management', 'report centre']);

it('offers the lengths in order', function (string $dialog): void {
    [$page] = banDialog($dialog, $this->target);

    $page->assertSeeInOrder(['1 Hour', '24 Hours', '7 Days', '14 Days', '30 Days', 'Permanent', 'Custom']);
})->with('ban dialogs');

it('bans for the chosen length', function (string $dialog, string $duration, string $amount, string $unit, int $hours): void {
    [$page, $submit] = banDialog($dialog, $this->target);

    $page->set(['banDuration' => $duration, 'customBanAmount' => $amount, 'customBanUnit' => $unit])
        ->call($submit)
        ->assertHasNoErrors();

    expect($this->target->bans()->sole()->expired_at?->toIso8601String())->toBe(now()->addHours($hours)->toIso8601String());
})->with('ban dialogs')->with([
    'a preset' => ['14_days', '', 'hours', 336],
    'a custom length' => ['custom', '36', 'hours', 36],
    'a preset picked after typing a custom length' => ['7_days', '99', 'days', 168],
]);

it('accepts custom lengths up to the limits', function (string $amount, string $unit, int $hours): void {
    [$page, $submit] = banDialog('profile', $this->target);

    $page->set(['banDuration' => 'custom', 'customBanAmount' => $amount, 'customBanUnit' => $unit])
        ->call($submit)
        ->assertHasNoErrors();

    expect($this->target->bans()->sole()->expired_at?->toIso8601String())->toBe(now()->addHours($hours)->toIso8601String());
})->with([['1', 'hours', 1], ['1440', 'hours', 1440], ['1', 'days', 24], ['60', 'days', 1440]]);

it('refuses custom lengths outside the limits', function (string $amount, string $unit, string $field): void {
    [$page, $submit] = banDialog('profile', $this->target);

    $page->set(['banDuration' => 'custom', 'customBanAmount' => $amount, 'customBanUnit' => $unit])
        ->call($submit)
        ->assertHasErrors([$field]);

    expect($this->target->fresh()->isBanned())->toBeFalse();
})->with([
    ['', 'hours', 'customBanAmount'],
    ['0', 'hours', 'customBanAmount'],
    ['-1', 'days', 'customBanAmount'],
    ['1441', 'hours', 'customBanAmount'],
    ['61', 'days', 'customBanAmount'],
    ['1.5', 'days', 'customBanAmount'],
    ['abc', 'hours', 'customBanAmount'],
    ['5', 'weeks', 'customBanUnit'],
]);

it('shows the limits when a custom length is refused', function (string $dialog): void {
    [$page, $submit] = banDialog($dialog, $this->target);

    $page->set(['banDuration' => 'custom', 'customBanAmount' => '100', 'customBanUnit' => 'days'])
        ->call($submit)
        ->assertHasErrors(['customBanAmount'])
        ->assertSee('Enter a whole number, from 1 to 1440 hours or 1 to 60 days.');

    expect($this->target->fresh()->isBanned())->toBeFalse();
})->with('ban dialogs');

it('refuses a missing or unknown length', function (string $dialog, string $duration): void {
    [$page, $submit] = banDialog($dialog, $this->target);

    $page->set('banDuration', $duration)
        ->call($submit)
        ->assertHasErrors(['banDuration']);

    expect($this->target->fresh()->isBanned())->toBeFalse();
})->with('ban dialogs')->with(['', '3_days']);

it('starts clean after a custom ban', function (string $dialog): void {
    [$page, $submit] = banDialog($dialog, $this->target);

    $page->set(['banDuration' => 'custom', 'customBanAmount' => '5', 'customBanUnit' => 'days'])
        ->call($submit)
        ->assertHasNoErrors()
        ->assertSet('banDuration', '')
        ->assertSet('customBanAmount', '')
        ->assertSet('customBanUnit', 'hours');
})->with('ban dialogs');

it('starts clean for the next ban after a refused length', function (string $dialog): void {
    [$page, $submit] = banDialog($dialog, $this->target);

    $page->set(['banDuration' => 'custom', 'customBanAmount' => '100', 'customBanUnit' => 'days'])
        ->call($submit)
        ->assertHasErrors(['customBanAmount']);

    $dialog === 'user management'
        ? $page->call('showBanUser', User::factory()->create()->id)
        : $page->call('openActionModal', $page->get('activeReportId'), 'ban_user');

    $page->assertHasNoErrors()
        ->assertSet('customBanAmount', '')
        ->assertSet('customBanUnit', 'hours');
})->with(['user management', 'report centre']);

it('offers keeping the current end only when changing a ban', function (string $dialog): void {
    [$page, $submit] = banDialog($dialog, $this->target);

    $page->assertDontSee('Keep the current end')
        ->set('banDuration', 'keep')
        ->call($submit)
        ->assertHasErrors(['banDuration']);

    expect($this->target->fresh()->isBanned())->toBeFalse();
})->with('ban dialogs');
