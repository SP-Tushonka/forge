<?php

declare(strict_types=1);

use App\Actions\Staff\WarnResponsibleUser;
use App\Models\Collaborator;
use App\Models\Comment;
use App\Models\Mod;
use App\Models\ModVersion;
use App\Models\ModVersionBuild;
use App\Models\User;
use App\Models\UserWarning;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;

beforeEach(function (): void {
    Notification::fake();
    $this->staff = User::factory()->admin()->create();
    $this->member = User::factory()->create();
    $this->mod = Mod::factory()->create();
    $this->owner = $this->mod->owner;
    Collaborator::factory()->for($this->mod, 'authorable')->for($this->member, 'user')->create();
    Collaborator::factory()->for($this->mod, 'authorable')->for($this->staff, 'user')->create();
    $this->action = resolve(WarnResponsibleUser::class);
});

it('lists the owner and maintainers without the acting moderator', function (): void {
    $version = ModVersion::factory()->create(['mod_id' => $this->mod->id]);
    $build = ModVersionBuild::factory()->for($version, 'modVersion')->create();
    $expected = collect([$this->owner->id, $this->member->id])->sort()->values()->all();

    foreach ([$this->mod, $version, $build] as $subject) {
        expect($this->action->candidatesFor($this->staff, $subject)->pluck('id')->sort()->values()->all())->toBe($expected);
    }
});

it('lists the author of a comment', function (): void {
    $author = User::factory()->create();
    $comment = Comment::factory()->create([
        'commentable_type' => Mod::class,
        'commentable_id' => $this->mod->id,
        'user_id' => $author->id,
    ]);

    expect($this->action->candidatesFor($this->staff, $comment)->pluck('id')->all())->toBe([$author->id]);
});

it('refuses an empty pick', function (): void {
    expect(fn () => $this->action->targetFor($this->staff, $this->mod, null))
        ->toThrow(ValidationException::class, 'Pick who to warn.');
});

it('refuses a user outside the candidates', function (): void {
    $stranger = User::factory()->create();

    expect(fn () => $this->action->targetFor($this->staff, $this->mod, $stranger->id))
        ->toThrow(ValidationException::class, "This user can't be warned.");
});

it('refuses a candidate the moderator may not warn', function (): void {
    $moderator = User::factory()->moderator()->create();
    $mod = Mod::factory()->for(User::factory()->moderator(), 'owner')->create();

    expect(fn () => $this->action->targetFor($moderator, $mod, $mod->owner->id))
        ->toThrow(ValidationException::class, "This user can't be warned.");
});

it('returns the picked candidate', function (): void {
    expect($this->action->targetFor($this->staff, $this->mod, $this->member->id)->is($this->member))->toBeTrue();
});

it('issues the warning with the action reason and message', function (): void {
    $this->actingAs($this->staff);

    expect($this->action->execute($this->staff, $this->member, 'Malware', 'Your mod was disabled'))->toBeTrue();

    $warning = UserWarning::query()->sole();
    expect($warning->user_id)->toBe($this->member->id)
        ->and($warning->reason)->toBe('Malware')
        ->and($warning->user_message)->toBe('Your mod was disabled');
});

it('reports a refusal instead of throwing', function (): void {
    $this->actingAs($this->staff);
    $this->member->ban();

    expect($this->action->execute($this->staff, $this->member, 'Malware', 'Your mod was disabled'))->toBeFalse()
        ->and(UserWarning::query()->exists())->toBeFalse();
});
