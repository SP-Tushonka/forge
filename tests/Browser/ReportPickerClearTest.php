<?php

declare(strict_types=1);

use App\Models\Mod;
use App\Models\ReportAction;
use App\Models\User;

it('re-enables confirm and sends no report after the picker is cleared', function (): void {
    config()->set('honeypot.enabled', false);
    $this->actingAs(User::factory()->admin()->create(['timezone' => 'UTC']));
    $mod = modWithIssues(['name' => 'Clearable Picker Mod']);
    pendingReportOn($mod);

    $confirm = 'dialog[open] button:has-text("Delete")';

    $page = visit(route('mod.show', [$mod->id, $mod->slug]))->on()->desktop()->resize(1280, 900);

    $page->click('[x-data*="menuLoaded"] button[aria-haspopup] >> nth=0')
        ->click('button[role=menuitem]:has-text("Delete Mod")')
        ->waitForText('Related report (optional)')
        ->click('dialog[open] ui-select input')
        ->click('dialog[open] ui-option:has-text("Clearable Picker Mod")')
        ->click('dialog[open] ui-checkbox[label="Resolve report"]')
        ->assertButtonDisabled($confirm)
        ->click('dialog[open] [aria-label="Clear selected"]')
        ->type('dialog[open] textarea >> nth=0', 'No longer needed')
        ->type('dialog[open] textarea >> nth=1', 'No longer needed')
        ->assertButtonEnabled($confirm)
        ->assertMissing('dialog[open] :text("Resolve report")');

    expect($page->script('Livewire.all().filter((c) => c.$wire.moderationReportId !== undefined).map((c) => c.$wire.moderationReportId)'))->each->toBeNull();

    $page->click($confirm)
        ->waitForText('Mod Deleted')
        ->assertNoJavaScriptErrors();

    expect(Mod::query()->whereKey($mod->id)->exists())->toBeFalse()
        ->and(ReportAction::query()->count())->toBe(0);
});
