<?php

declare(strict_types=1);

use App\Enums\CollaboratorPermission;
use App\Models\Addon;
use App\Models\CollaboratorInvitation;
use App\Models\DiscordThread;
use App\Models\Message;
use App\Models\Mod;
use App\Models\ModDiscordThread;
use App\Models\ModVersion;
use App\Models\OAuthConnection;
use App\Models\Report;
use App\Models\SptVersion;
use App\Models\User;
use App\Services\DeviceService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;
use Pest\Browser\Api\AwaitableWebpage;
use Pest\Browser\Playwright\Playwright;
use Tests\TestCase;

Playwright::setTimeout(15_000);

// Adopt the CI-recorded Tia baseline when the local dependency graph is missing or stale.
pest()->tia()->always()->locally()->baselined()->filtered();

pest()->extend(TestCase::class)
    ->beforeEach(function (): void {
        Str::createRandomStringsNormally();
        Str::createUuidsNormally();
        Http::preventStrayRequests();
        Process::preventStrayProcesses();
        Sleep::fake();

        // A browser sends its device cookie back on every request. The test client does not, yet keeps the session
        // between requests, so a signed-in session bound to one device would be signed out on its next request.
        $this->withCookie(DeviceService::COOKIE, str_repeat('z', 43));

        $this->freezeTime();
    })
    ->in('Browser', 'Feature', 'Unit');

pest()->use(LazilyRefreshDatabase::class)->in('Feature', 'Unit');

pest()->use(RefreshDatabase::class)->in('Browser');

// Tag every test under tests/Browser with the "browser" group so the suite can be filtered locally with
// `--group=browser` or `--exclude-group=browser`, mirroring the dedicated browser job in CI.
pest()->group('browser')->in('Browser');

/**
 * Waits for a browser action's write to reach the database. It waits through the page, which hands control back to the
 * in-process server; a plain sleep would block the very request being waited on.
 */
function waitForWrite(AwaitableWebpage $page, Closure $landed, float $seconds = 10): void
{
    $deadline = microtime(true) + $seconds;

    while (! $landed() && microtime(true) < $deadline) {
        $page->wait(0.1);
    }
}

function visibleMod(): Mod
{
    $mod = Mod::factory()->create(['disabled' => false, 'published_at' => now()->subHour()]);
    $sptVersion = SptVersion::factory()->create();
    ModVersion::factory()->for($mod)->create([
        'disabled' => false,
        'published_at' => now()->subHour(),
        'spt_version_constraint' => $sptVersion->version,
    ]);

    return $mod;
}

function panelMod(array $thread = [], string $state = 'approved'): Mod
{
    $mod = visibleMod();
    $row = ModDiscordThread::factory()->for($mod)->for(DiscordThread::factory()->create($thread), 'thread');
    ($state === 'approved' ? $row->approved() : $row)->create(['status' => $state]);

    return $mod;
}

function discordUser(int ...$ids): User
{
    $user = User::factory()->create();
    foreach ($ids as $id) {
        OAuthConnection::factory()->for($user)->create(['provider' => 'discord', 'provider_id' => (string) $id]);
    }

    return $user;
}

/**
 * The content of every entry in the user's Moderator chat, oldest first.
 *
 * @return list<string>
 */
function moderatorChatEntriesFor(User $user): array
{
    return Message::with(['conversation.user1', 'conversation.user2'])->orderBy('id')->get()
        ->filter(fn (Message $message): bool => $message->conversation->moderatorChatUser()?->id === $user->id)
        ->pluck('content')
        ->values()
        ->all();
}

/**
 * A publicly visible mod with issues switched on. The legacy version (empty SPT constraint) keeps it visible to guests
 * without seeding SPT versions.
 *
 * @param  array<string, mixed>  $attributes
 */
function modWithIssues(array $attributes = []): Mod
{
    $mod = Mod::factory()->create(['issues_enabled' => true, 'published_at' => now()->subDay(), ...$attributes]);

    ModVersion::factory()->recycle($mod)->create([
        'version' => '1.0.0',
        'spt_version_constraint' => '',
        'published_at' => now()->subDay(),
        'disabled' => false,
    ]);

    return $mod;
}

/**
 * One user per team role around a mod or addon: the owner, a member holding only the given box, a member holding every
 * other applicable box, a pending invitee offered every box, a stranger, a moderator and an admin. The users it creates
 * have MFA, so a create ability turns on the box alone.
 *
 * @return array{owner: User, holder: User, member: User, invitee: User, stranger: User, moderator: User, admin: User}
 */
function collaboratorRoles(Mod|Addon $subject, CollaboratorPermission $permission): array
{
    $holder = User::factory()->withMfa()->create();
    $subject->addCollaborator($holder, [$permission]);

    $member = User::factory()->withMfa()->create();
    $subject->addCollaborator($member, array_values(array_filter(
        CollaboratorPermission::applicableTo($subject),
        fn (CollaboratorPermission $other): bool => $other !== $permission,
    )));

    $invitee = User::factory()->withMfa()->create();
    CollaboratorInvitation::factory()->for($subject, 'authorable')->for($invitee, 'user')
        ->withPermissions(CollaboratorPermission::applicableTo($subject))->create();

    return [
        'owner' => $subject->owner,
        'holder' => $holder,
        'member' => $member,
        'invitee' => $invitee,
        'stranger' => User::factory()->withMfa()->create(),
        'moderator' => User::factory()->withMfa()->moderator()->create(),
        'admin' => User::factory()->withMfa()->admin()->create(),
    ];
}

/**
 * Which of the roles the gate lets through, keyed like the roles.
 *
 * @param  array<string, User>  $roles
 * @return array<string, bool>
 */
function rolesAllowed(array $roles, string $ability, mixed $arguments): array
{
    return array_map(fn (User $user): bool => Gate::forUser($user)->allows($ability, $arguments), $roles);
}

/**
 * @param  array<string, mixed>  $attributes
 */
function pendingReportOn(Model $reportable, array $attributes = []): Report
{
    return Report::factory()->create([
        'reportable_type' => $reportable::class,
        'reportable_id' => $reportable->id,
        ...$attributes,
    ]);
}
