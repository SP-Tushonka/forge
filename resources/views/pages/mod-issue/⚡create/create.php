<?php

declare(strict_types=1);

use App\Actions\ModIssues\CreateModIssue;
use App\Enums\ModIssueType;
use App\Livewire\Concerns\RendersMarkdownPreview;
use App\Models\Mod;
use App\Models\ModIssue;
use App\Models\Scopes\PublishedScope;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Spatie\Honeypot\Http\Livewire\Concerns\HoneypotData;
use Spatie\Honeypot\Http\Livewire\Concerns\UsesSpamProtection;

new #[Layout('layouts::base')] class extends Component
{
    use RendersMarkdownPreview;
    use UsesSpamProtection;

    public HoneypotData $honeypotData;

    #[Locked]
    public Mod $mod;

    public string $type = '';

    public string $title = '';

    public string $body = '';

    public string $affected = '';

    /**
     * Set once the issue exists. The form submits through Alpine rather than wire:submit, so Livewire does not lock
     * it while saving, and a double click queues a second save() behind the first.
     */
    #[Locked]
    public bool $submitted = false;

    public function mount(int $modId, string $slug): void
    {
        $this->honeypotData = new HoneypotData;
        $this->mod = Mod::query()->withoutGlobalScope(PublishedScope::class)->findOrFail($modId);

        Gate::authorize('create', [ModIssue::class, $this->mod]);

        if ($this->mod->slug !== $slug) {
            $this->redirectRoute('mod.issue.create', ['modId' => $this->mod->id, 'slug' => $this->mod->slug]);

            return;
        }

        $this->type = ($this->allowedTypes[0] ?? ModIssueType::Bug)->value;
        $this->body = $this->issueType()->template();
        $this->affected = (string) array_key_first($this->affectedOptions);
    }

    /**
     * A ban or issues being switched off takes effect on an open form too.
     */
    public function hydrate(): void
    {
        Gate::authorize('create', [ModIssue::class, $this->mod]);
    }

    /**
     * The types this mod accepts. The owner can switch any of them off.
     *
     * @return list<ModIssueType>
     */
    #[Computed]
    public function allowedTypes(): array
    {
        return $this->mod->enabledIssueTypes();
    }

    public function issueType(): ModIssueType
    {
        return ModIssueType::tryFrom($this->type) ?? ModIssueType::Bug;
    }

    /**
     * The template only swaps while the body is still a template or empty, so switching type never discards what
     * they wrote.
     */
    public function updatedType(string $value): void
    {
        if (mb_trim($this->body) !== '' && ! in_array($this->body, ModIssueType::templates(), true)) {
            return;
        }

        $this->body = (ModIssueType::tryFrom($value) ?? ModIssueType::Bug)->template();
    }

    /**
     * Versions the reporter can see, newest first, keyed "{versionId}" or, for a version with several visible builds,
     * "{versionId}:{buildId}" per build. Staff and the mod's team may file against versions that are not public yet,
     * and see every enabled build.
     *
     * @return array<string, string>
     */
    #[Computed]
    public function affectedOptions(): array
    {
        $user = Auth::user();
        $isTeamOrStaff = $user instanceof User && ($user->isModOrAdmin() || $this->mod->isCollaborator($user));

        $versions = $this->mod->versions()
            ->unless($isTeamOrStaff, function (Builder $query): void {
                $query->where(function (Builder $visible): void {
                    $visible->publiclyVisible()->orWhere(function (Builder $legacy): void {
                        $legacy->legacyPubliclyVisible();
                    });
                });
            })
            ->with(['builds' => function (HasMany $builds) use ($isTeamOrStaff): void {
                if ($isTeamOrStaff) {
                    $builds->where('disabled', false);
                } else {
                    $builds->visible();
                }
            }, 'builds.latestSptVersion'])
            ->get(['id', 'version']);

        $options = [];

        foreach ($versions as $version) {
            if ($version->builds->count() < 2) {
                $options[(string) $version->id] = 'v'.$version->version;

                continue;
            }

            foreach ($version->builds as $build) {
                $options[$version->id.':'.$build->id] = 'v'.$version->version.' ('.$build->label().')';
            }
        }

        return $options;
    }

    public function save(): void
    {
        if ($this->submitted) {
            return;
        }

        Gate::authorize('create', [ModIssue::class, $this->mod]);
        $this->protectAgainstSpam();

        /** @var User $user */
        $user = Auth::user();
        $rateLimited = ! $user->isModOrAdmin() && ! $this->mod->isCollaborator($user);
        $key = 'mod-issues:'.$user->id;

        if ($rateLimited && RateLimiter::tooManyAttempts($key, config()->integer('mod-issues.rate_limiting.max_attempts'))) {
            $this->addError('title', __('You are opening issues too quickly. Try again in :minutes minutes.', [
                'minutes' => (int) ceil(RateLimiter::availableIn($key) / 60),
            ]));

            return;
        }

        $this->validate([
            'type' => [
                'required',
                Rule::enum(ModIssueType::class),
                Rule::in(array_map(fn (ModIssueType $type): string => $type->value, $this->allowedTypes)),
            ],
            'title' => ['required', 'string', 'min:5', 'max:'.config()->integer('mod-issues.validation.title_max')],
            'body' => ['required', 'string', 'min:10', 'max:'.config()->integer('mod-issues.validation.body_max'), Rule::notIn(ModIssueType::templates())],
            'affected' => [
                Rule::requiredIf($this->issueType()->requiresAffectedVersion()),
                'nullable',
                'string',
                Rule::in(array_keys($this->affectedOptions)),
            ],
        ], [
            'body.not_in' => __('Fill in the template before opening the issue.'),
            'type.in' => __('This mod is not accepting that kind of issue.'),
        ]);

        if ($rateLimited) {
            RateLimiter::hit($key, config()->integer('mod-issues.rate_limiting.decay_seconds'));
        }

        [$versionId, $buildId] = array_pad(explode(':', $this->affected), 2, '');

        $issue = resolve(CreateModIssue::class)->execute(
            $user,
            $this->mod,
            ModIssueType::from($this->type),
            mb_trim($this->title),
            mb_trim($this->body),
            $versionId === '' ? null : (int) $versionId,
            $buildId === '' ? null : (int) $buildId,
        );

        $this->submitted = true;
        $this->redirect($issue->url());
    }
};
