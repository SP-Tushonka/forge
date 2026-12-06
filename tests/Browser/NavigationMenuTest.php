<?php

declare(strict_types=1);

// Issue #134: the page saved for the back button must not keep the open dropdown's scroll lock on <html>.
it('keeps the page interactive after going back from a navigation dropdown link', function (): void {
    $mod = modWithIssues();

    visit($mod->detail_url)->on()->desktop()
        ->click('nav ui-dropdown > button:has-text("Mods")')
        ->click('[data-flux-navmenu-item][href$="/mods"]')
        ->assertPathIs('/mods')
        ->back()
        ->assertPathIs((string) parse_url($mod->detail_url, PHP_URL_PATH))
        ->assertScript('getComputedStyle(document.documentElement).pointerEvents', 'auto');
});
