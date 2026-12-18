<?php

declare(strict_types=1);

use App\Enums\TrackingEventType;
use App\Facades\Track;
use App\Models\Mod;
use App\Models\ModVersion;
use App\Models\ModVersionBuild;
use App\Models\Scopes\PublishedScope;
use App\Models\VirusTotalLink;
use App\Rules\NoBuildOverlap;
use App\Services\ModVersionBuildService;
use App\Traits\Livewire\ManagesBuildFields;
use Flux\Flux;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Component;

/**
 * @property-read bool $modGuidRequired
 */
new class extends Component
{
    use ManagesBuildFields {
        updatedSptVersionConstraint as protected refreshMatchingSptVersions;
    }

    #[Locked]
    public int $modId;

    #[Locked]
    public ?int $versionId = null;

    #[Locked]
    public ?int $buildId = null;

    public Mod $mod;

    public bool $showBuildForm = false;

    public function mount(int $modId): void
    {
        $this->modId = $modId;
        $this->mod = Mod::query()->withoutGlobalScope(PublishedScope::class)->findOrFail($modId);
    }

    #[Computed]
    public function version(): ?ModVersion
    {
        return $this->versionId === null
            ? null
            : $this->mod->versions()->withoutGlobalScope(PublishedScope::class)->findOrFail($this->versionId);
    }

    /**
     * Opened from the versions tab's "Add Build" and a build row's "Edit Build".
     */
    #[On('open-build-form')]
    public function open(int $versionId, ?int $buildId = null): void
    {
        $version = $this->mod->versions()->withoutGlobalScope(PublishedScope::class)->findOrFail($versionId);
        $build = $buildId === null ? null : $version->builds()->with('virusTotalLinks')->findOrFail($buildId);

        $this->authorizeBuild($version, $build);

        $this->resetValidation();
        $this->reset('link', 'sptVersionConstraint', 'newModGuid', 'guidSaved');
        $this->versionId = $version->id;
        $this->buildId = $build?->id;
        $this->modGuid = $this->mod->guid ?? '';
        unset($this->version);

        $this->virusTotalLinks = [['url' => '', 'label' => '']];

        if ($build instanceof ModVersionBuild) {
            $this->link = $build->link;
            $this->sptVersionConstraint = $build->spt_version_constraint;
            $this->virusTotalLinks = $build->virusTotalLinks
                ->map(fn (VirusTotalLink $virusTotalLink): array => ['url' => $virusTotalLink->url, 'label' => $virusTotalLink->label ?? ''])
                ->values()
                ->all() ?: $this->virusTotalLinks;
        }

        $this->updatedSptVersionConstraint();
        $this->showBuildForm = true;
    }

    /**
     * Show the matching SPT versions and any overlap with the version's other builds while typing.
     */
    public function updatedSptVersionConstraint(): void
    {
        $this->refreshMatchingSptVersions();

        $version = $this->version;

        if ($version instanceof ModVersion) {
            $this->validateOnly('sptVersionConstraint', [
                'sptVersionConstraint' => [new NoBuildOverlap($version, $this->buildId)],
            ]);
        }
    }

    #[Computed]
    public function canEditMod(): bool
    {
        return Gate::allows('update', $this->mod);
    }

    public function save(): void
    {
        $version = $this->version;

        abort_unless($version instanceof ModVersion, 404);

        $build = $this->buildId === null ? null : $version->builds()->findOrFail($this->buildId);
        $editing = $build instanceof ModVersionBuild;

        $this->authorizeBuild($version, $build);

        $needsGuid = $this->modGuidRequired && ($this->modGuid === '' || $this->modGuid === '0') && ! $this->guidSaved;

        if ($needsGuid && ! $this->canEditMod) {
            $this->addError('newModGuid', __('A build for SPT 4.0 or above needs the mod to have a GUID first.'));

            return;
        }

        $rules = $this->buildFieldRules();
        $rules['sptVersionConstraint'] = [...Arr::wrap($rules['sptVersionConstraint'] ?? []), new NoBuildOverlap($version, $build?->id)];

        if ($needsGuid) {
            $rules['newModGuid'] = ['required', 'string', 'max:255', 'regex:'.Mod::GUID_REGEX, 'unique:mods,guid'];
        }

        $this->validate($rules, $this->buildFieldMessages());

        DB::transaction(function () use ($version, $build, $needsGuid): void {
            if ($needsGuid && $this->newModGuid !== '' && $this->newModGuid !== '0') {
                $this->mod->guid = $this->newModGuid;
                $this->mod->save();
            }

            $attributes = [
                'link' => $this->link,
                'content_length' => $this->downloadLinkRule?->contentLength,
                'spt_version_constraint' => $this->sptVersionConstraint,
            ];

            if ($build instanceof ModVersionBuild) {
                $build->update($attributes);
            } else {
                $build = $version->builds()->create($attributes);
            }

            $this->saveVirusTotalLinks($build);

            resolve(ModVersionBuildService::class)->syncLegacyColumns($version);
        });

        Track::event(TrackingEventType::VERSION_EDIT, $version);

        $this->showBuildForm = false;
        Flux::toast(
            heading: $editing ? __('Build Saved') : __('Build Added'),
            text: $editing
                ? __('Your changes to this build are saved.')
                : __('The build is now listed under version :version.', ['version' => $version->version]),
            variant: 'success',
        );

        $this->dispatch('mod-builds-updated');
    }

    private function authorizeBuild(ModVersion $version, ?ModVersionBuild $build): void
    {
        if ($build instanceof ModVersionBuild) {
            $this->authorize('update', $build);

            return;
        }

        $this->authorize('create', [ModVersionBuild::class, $version]);
    }
};
