<?php

declare(strict_types=1);

use App\Models\Addon;
use App\Models\Comment;
use App\Models\Mod;
use App\Models\ModVersion;
use App\Models\ModVersionBuild;
use App\Models\SptVersion;
use App\Models\User;

beforeEach(function (): void {
    config()->set('honeypot.enabled', false);
    fake()->seed(20261220);
});

function modalShotsDir(): string
{
    $dir = getenv('MODAL_SHOTS_DIR') ?: 'C:/Users/Alejandro/VSC/SPT/.superpowers/sdd/2026-12-20-report-linked-moderation/screenshots/before';
    is_dir($dir) || mkdir($dir, 0755, true);

    return mb_rtrim(str_replace('\\', '/', $dir), '/');
}

function saveModalShot(mixed $page, string $name): void
{
    $page->wait(1.5);
    $html = $page->script(<<<'JS'
        (() => {
            const dialog = document.querySelector('dialog[open]');
            if (!dialog) return null;
            return (dialog.closest('ui-modal') ?? dialog).outerHTML;
        })()
        JS);
    expect($html)->not->toBeNull();

    $page->screenshot(false, "modal-shots-{$name}");
    copy(base_path('tests/Browser/Screenshots/modal-shots-'.$name.'.png'), modalShotsDir()."/{$name}.png");
    file_put_contents(modalShotsDir()."/{$name}.html", $html);
}

function openFluxModal(mixed $page, string $name): mixed
{
    for ($i = 0; $i < 40; $i++) {
        if ($page->script("(() => { try { window.Flux.modal('{$name}').show(); return document.querySelector('dialog[open]') !== null; } catch (e) { return false; } })()")) {
            break;
        }
        $page->wait(0.25);
    }

    return $page;
}

function clickCommentMenuItem(mixed $page, int $commentId, string $label): mixed
{
    $page->click("[data-test=\"comment-actions-{$commentId}\"]")->wait(1);
    $page->script(<<<JS
        (() => {
            const item = [...document.querySelectorAll('[data-flux-menu-item], ui-menu-item, [role="menuitem"]')]
                .find((el) => el.offsetParent !== null && el.textContent.trim() === '{$label}');
            item.click();
            return true;
        })()
        JS);

    return $page;
}

function modalShotsMod(?User $owner = null): Mod
{
    $mod = Mod::factory()->create([
        'name' => 'Modal Shot Mod',
        'owner_id' => $owner?->id ?? User::factory()->create(['name' => 'Modal Owner'])->id,
        'disabled' => false,
        'published_at' => now()->subHour(),
        'comments_disabled' => false,
    ]);
    $spt = SptVersion::factory()->create(['version' => '4.0.0']);
    $version = ModVersion::factory()->for($mod)->create([
        'version' => '1.0.0',
        'disabled' => false,
        'published_at' => now()->subHour(),
        'spt_version_constraint' => $spt->version,
    ]);
    ModVersionBuild::factory()->count(2)->create(['mod_version_id' => $version->id]);

    return $mod;
}

function modalShotsComments(Mod $mod, ?User $author = null): Comment
{
    return Comment::factory()->create([
        'user_id' => ($author ?? User::factory()->create(['name' => 'Commenter']))->id,
        'commentable_type' => Mod::class,
        'commentable_id' => $mod->id,
        'created_at' => now()->subHour(),
        'updated_at' => now()->subHour(),
        'body' => 'A comment for the modal shots.',
    ]);
}

it('captures every moderation modal', function (string $variant): void {
    $admin = User::factory()->admin()->create(['name' => 'Modal Admin', 'timezone' => 'UTC']);
    $this->actingAs($admin);

    if ($variant === 'mod-publish') {
        $mod = modalShotsMod($admin);
        $mod->update(['published_at' => null]);
        $page = visit(route('mod.show', [$mod->id, $mod->slug]))->on()->desktop()->resize(1280, 900);
        $page = openFluxModal($page, "mod-action-publish-{$mod->id}");
    } elseif (in_array($variant, ['mod-disable', 'mod-delete', 'mod-feature'], true)) {
        $mod = modalShotsMod();
        $page = visit(route('mod.show', [$mod->id, $mod->slug]))->on()->desktop()->resize(1280, 900);
        $page = openFluxModal($page, 'mod-action-'.mb_substr($variant, 4)."-{$mod->id}");
    } elseif ($variant === 'addon-detach') {
        $mod = modalShotsMod();
        $addon = Addon::factory()->for($mod)->published()->withVersions(1)->create(['name' => 'Modal Shot Addon']);
        $page = visit(route('addon.show', [$addon->id, $addon->slug]))->on()->desktop()->resize(1280, 900);
        $page = openFluxModal($page, "addon-action-detach-{$addon->id}");
    } elseif ($variant === 'mod-version-delete') {
        $mod = modalShotsMod();
        $version = $mod->versions()->first();
        $page = visit(route('mod.show', [$mod->id, $mod->slug]).'#versions')->on()->desktop()->resize(1280, 900);
        $page->wait(1);
        $page = openFluxModal($page, "mod-version-action-delete-{$version->id}");
    } elseif ($variant === 'build-remove') {
        $mod = modalShotsMod();
        $build = $mod->versions()->first()->builds()->first();
        $page = visit(route('mod.show', [$mod->id, $mod->slug]).'#versions')->on()->desktop()->resize(1280, 900);
        $page->wait(1);
        $page = openFluxModal($page, "mod-build-action-remove-{$build->id}");
    } else {
        $mod = modalShotsMod();
        $own = $variant === 'comment-owner-remove';
        $comment = modalShotsComments($mod, $own ? $admin : null);
        if ($variant === 'comment-hard-delete') {
            Comment::factory()->reply($comment)->create([
                'user_id' => User::factory()->create(['name' => 'Replier'])->id,
                'created_at' => now()->subMinutes(30),
                'updated_at' => now()->subMinutes(30),
                'body' => 'A reply to the comment.',
            ]);
        }
        $page = visit(route('mod.show', [$mod->id, $mod->slug]).'#comments')->on()->desktop()->resize(1280, 900);
        $page->waitForText('A comment for the modal shots.');
        $page = match ($variant) {
            'comment-soft-delete' => clickCommentMenuItem($page, $comment->id, 'Soft Delete'),
            'comment-hard-delete' => clickCommentMenuItem($page, $comment->id, 'Hard Delete Thread'),
            'comment-pin' => clickCommentMenuItem($page, $comment->id, 'Pin Comment'),
            'comment-owner-remove' => $page->click("[data-test=\"delete-button-{$comment->id}\"]"),
        };
    }

    saveModalShot($page, $variant);
})->with([
    'mod-disable', 'mod-delete', 'mod-feature', 'mod-publish', 'addon-detach', 'mod-version-delete', 'build-remove',
    'comment-soft-delete', 'comment-hard-delete', 'comment-pin', 'comment-owner-remove',
]);
