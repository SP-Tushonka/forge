<?php

declare(strict_types=1);

use App\Models\AltWatch;
use App\Models\User;

it('ends a watch from its page', function (): void {
    $admin = User::factory()->admin()->create();
    $watch = AltWatch::factory()->create();
    $this->actingAs($admin);

    $page = visit(route('admin.alt-monitoring.watches.show', $watch))
        ->on()->desktop()
        ->assertSee('End watch');

    // Playwright dismisses window.confirm, which wire:confirm reads as a no.
    $page->script('window.confirm = () => true');

    $page->click('End watch')
        ->waitForText('Watch ended.')
        ->assertDontSee('End watch')
        ->assertNoJavaScriptErrors();

    expect($watch->refresh()->ended_at)->not->toBeNull()
        ->and($watch->ended_by)->toBe($admin->id);
});
