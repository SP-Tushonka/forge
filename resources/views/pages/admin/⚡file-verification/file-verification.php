<?php

declare(strict_types=1);

use App\Enums\VerificationTrigger;
use App\Models\AddonVersion;
use App\Models\Mod;
use App\Models\ModVersion;
use App\Models\ModVersionBuild;
use App\Models\VerificationResult;
use App\Services\ModVersionBuildService;
use App\Support\DataTransferObjects\FileTreeNode;
use App\Support\DataTransferObjects\VerificationCheck;
use App\Support\VersionMatcher;
use Flux\Flux;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Pagination\LengthAwarePaginator;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;
use Livewire\WithPagination;

new #[Layout('layouts::base')] #[Title('File Verification - The Forge')] class extends Component
{
    use WithPagination;

    private const int MAX_TREE_FILES = 1000;

    /**
     * What a result's row name reads from its build.
     */
    private const array BUILD_RELATIONS = ['build.latestSptVersion', 'build.modVersion.mod'];

    /**
     * Filter properties.
     */
    public string $statusFilter = '';

    /**
     * Modal state for viewing result details.
     */
    public bool $showDetailModal = false;

    public ?int $selectedResultId = null;

    /**
     * Modal state for queueing a new verification.
     */
    public bool $showQueueModal = false;

    public string $queueSearch = '';

    public ?int $queueModId = null;

    public ?int $queueBuildId = null;

    /**
     * Initialize the component.
     */
    public function mount(): void
    {
        abort_unless((bool) auth()->user()?->isAdmin(), 403, 'Access denied. Staff privileges required.');
    }

    /**
     * Get paginated verification results.
     *
     * @return LengthAwarePaginator<int, VerificationResult>
     */
    #[Computed]
    public function results(): LengthAwarePaginator
    {
        $query = VerificationResult::query()
            ->select([
                'id',
                'verifiable_type',
                'verifiable_id',
                'mod_version_build_id',
                'status',
                'trigger',
                'download_ok',
                'archive_ok',
                'file_tree',
                'created_at',
                'updated_at',
            ])
            ->with([
                'verifiable' => function (Relation $relation): void {
                    if ($relation instanceof MorphTo) {
                        $relation->morphWith([
                            ModVersion::class => ['mod'],
                            AddonVersion::class => ['addon'],
                        ]);
                    }
                },
                ...self::BUILD_RELATIONS,
            ]);

        if ($this->statusFilter !== '' && $this->statusFilter !== '0') {
            $query->where('status', $this->statusFilter);
        }

        return $query->latest()->paginate(25);
    }

    /**
     * Get the selected verification result for the detail modal.
     */
    #[Computed]
    public function selectedResult(): ?VerificationResult
    {
        if ($this->selectedResultId === null) {
            return null;
        }

        return VerificationResult::query()->with(['verifiable', ...self::BUILD_RELATIONS])->find($this->selectedResultId);
    }

    /**
     * Get the selected result's checks as value objects for display.
     *
     * @return list<VerificationCheck>
     */
    #[Computed]
    public function selectedChecks(): array
    {
        return $this->selectedResult?->displayChecks() ?? [];
    }

    /**
     * Get the selected result's archive file tree as nested nodes, capped for rendering.
     *
     * @return list<FileTreeNode>
     */
    #[Computed]
    public function selectedFileTree(): array
    {
        return FileTreeNode::buildTree(array_slice($this->selectedResult->file_tree ?? [], 0, self::MAX_TREE_FILES));
    }

    /**
     * Get the total number of files in the selected result's archive.
     */
    #[Computed]
    public function selectedFileCount(): int
    {
        return count($this->selectedResult->file_tree ?? []);
    }

    /**
     * Get the number of files omitted from the rendered tree.
     */
    #[Computed]
    public function selectedHiddenFileCount(): int
    {
        return max(0, $this->selectedFileCount - self::MAX_TREE_FILES);
    }

    /**
     * Mods with at least one downloadable build whose name matches the queue search term.
     *
     * @return Collection<int, Mod>
     */
    #[Computed]
    public function queueModResults(): Collection
    {
        $term = mb_trim($this->queueSearch);

        if (mb_strlen($term) < 2) {
            return new Collection;
        }

        return Mod::query()
            ->whereLike('name', '%'.$term.'%')
            ->whereHas('versions.builds', fn (Builder $query): Builder => $query->where('link', '!=', ''))
            ->orderBy('name')
            ->limit(10)
            ->get();
    }

    /**
     * The mod selected in the queue modal.
     */
    #[Computed]
    public function queueSelectedMod(): ?Mod
    {
        return $this->queueModId === null ? null : Mod::query()->find($this->queueModId);
    }

    /**
     * The selected mod's versions with downloadable builds, newest first, each with only those builds loaded.
     *
     * @return Collection<int, ModVersion>
     */
    #[Computed]
    public function queueModVersions(): Collection
    {
        $mod = $this->queueSelectedMod;

        if ($mod === null) {
            return new Collection;
        }

        $hasLink = fn (Builder|Relation $query): Builder|Relation => $query->where('link', '!=', '');

        return $mod->versions()
            ->whereHas('builds', $hasLink)
            ->with(['builds' => $hasLink, 'builds.latestSptVersion'])
            ->get();
    }

    /**
     * The queue modal's status note for a build: why it cannot be verified, or its verification status.
     */
    public function queueBuildStatus(ModVersionBuild $build): string
    {
        $minimum = config()->string('verification.min_spt_version', '4.0.0');

        if (! VersionMatcher::intersects($build->spt_version_constraint, '>='.$minimum)) {
            return sprintf('Not eligible (below SPT %s)', $minimum);
        }

        return $build->verification_status?->label() ?? 'Unverified';
    }

    /**
     * Open the queue modal with a fresh mod search and selection.
     */
    public function openQueueModal(): void
    {
        $this->reset('queueSearch', 'queueModId', 'queueBuildId');
        $this->showQueueModal = true;
    }

    /**
     * Close the queue modal and clear the mod search and selection.
     */
    public function closeQueueModal(): void
    {
        $this->showQueueModal = false;
        $this->reset('queueSearch', 'queueModId', 'queueBuildId');
    }

    /**
     * Select the mod whose builds can be queued, clearing any previously selected build.
     */
    public function selectQueueMod(int $modId): void
    {
        $this->queueModId = $modId;
        $this->queueBuildId = null;
    }

    /**
     * Clear the selected mod and return to the mod search.
     */
    public function clearQueueMod(): void
    {
        $this->reset('queueModId', 'queueBuildId');
    }

    /**
     * Queue a manual verification for the selected build.
     */
    public function queueSelectedBuild(): void
    {
        if ($this->queueBuildId === null) {
            return;
        }

        $build = ModVersionBuild::query()->findOrFail($this->queueBuildId);

        if ($build->link === '') {
            Flux::toast(heading: 'Error', text: 'This build has no download link to verify.', variant: 'danger');
            $this->closeQueueModal();

            return;
        }

        if (! $build->isEligibleForVerification()) {
            Flux::toast(heading: 'Not Eligible', text: $this->ineligibleVersionMessage(), variant: 'warning');
            $this->closeQueueModal();

            return;
        }

        $result = VerificationResult::dispatchFor($build, VerificationTrigger::Manual);

        if ($result instanceof VerificationResult) {
            Flux::toast(heading: 'Verification Queued', text: 'A verification job has been queued for this build.', variant: 'success');
        } else {
            Flux::toast(heading: 'Already Pending', text: 'A verification is already pending for this build.', variant: 'warning');
        }

        $this->closeQueueModal();
    }

    /**
     * Show the detail modal for a specific result.
     */
    public function showDetails(int $resultId): void
    {
        $this->selectedResultId = $resultId;
        $this->showDetailModal = true;
    }

    /**
     * Close the detail modal.
     */
    public function closeModal(): void
    {
        $this->showDetailModal = false;
        $this->selectedResultId = null;
    }

    /**
     * Re-verify the build or addon version a verification result belongs to.
     */
    public function reverify(int $resultId): void
    {
        $target = $this->targetOf(VerificationResult::query()->findOrFail($resultId));

        if ($target === null) {
            Flux::toast(heading: 'Error', text: 'The associated version no longer exists.', variant: 'danger');

            return;
        }

        if ($target instanceof ModVersionBuild && ! $target->isEligibleForVerification()) {
            Flux::toast(heading: 'Not Eligible', text: $this->ineligibleVersionMessage(), variant: 'warning');

            return;
        }

        $result = VerificationResult::dispatchFor($target, VerificationTrigger::Manual);

        if ($result instanceof VerificationResult) {
            Flux::toast(heading: 'Verification Dispatched', text: 'Re-verification job has been dispatched.', variant: 'success');
        } else {
            Flux::toast(heading: 'Already Pending', text: 'A verification is already pending for this version.', variant: 'warning');
        }
    }

    /**
     * Delete a verification result and refresh the denormalized verification status of its build or addon version.
     */
    public function deleteResult(int $resultId): void
    {
        $result = VerificationResult::query()->find($resultId);

        if ($result === null) {
            Flux::toast(heading: 'Error', text: 'The verification result no longer exists.', variant: 'danger');

            return;
        }

        $target = $this->targetOf($result);

        $result->delete();

        $target?->refreshVerificationStatus();

        if ($target instanceof ModVersionBuild) {
            resolve(ModVersionBuildService::class)->syncLegacyColumns($target->modVersion);
        }

        if ($this->selectedResultId === $resultId) {
            $this->closeModal();
        }

        Flux::toast(heading: 'Verification Deleted', text: 'The verification result has been deleted.', variant: 'success');
    }

    /**
     * Get the display name for a verifiable entity, naming a mod version's build when the result has one.
     */
    public function getVerifiableName(VerificationResult $result): string
    {
        if ($result->build !== null) {
            return $result->build->getTrackingTitle();
        }

        /** @var ModVersion|AddonVersion|null $verifiable */
        $verifiable = $result->verifiable;

        if ($verifiable instanceof ModVersion) {
            return ($verifiable->mod->name ?? 'Unknown Mod').' v'.$verifiable->version;
        }

        if ($verifiable instanceof AddonVersion) {
            return ($verifiable->addon->name ?? 'Unknown Addon').' v'.$verifiable->version;
        }

        return 'Deleted';
    }

    /**
     * Get the type label for a verifiable entity.
     */
    public function getVerifiableType(VerificationResult $result): string
    {
        return match ($result->verifiable_type) {
            ModVersion::class => 'Mod',
            AddonVersion::class => 'Addon',
            default => 'Unknown',
        };
    }

    /**
     * Get the event listeners.
     *
     * @return array<string, string>
     */
    public function getListeners(): array
    {
        return [
            'echo-private:admin.verification,VerificationResultUpdated' => '$refresh',
        ];
    }

    /**
     * Reset pagination when filter changes.
     */
    public function updatedStatusFilter(): void
    {
        $this->resetPage();
    }

    /**
     * The toast message shown when a mod version is not eligible for verification.
     */
    private function ineligibleVersionMessage(): string
    {
        return sprintf(
            'Verification only runs for versions compatible with SPT %s or newer.',
            config()->string('verification.min_spt_version', '4.0.0'),
        );
    }

    /**
     * What a result verified: its build, its addon version, or the default build of a version whose run predates builds.
     */
    private function targetOf(VerificationResult $result): ModVersionBuild|AddonVersion|null
    {
        if ($result->build !== null) {
            return $result->build;
        }

        $verifiable = $result->verifiable;

        return match (true) {
            $verifiable instanceof ModVersion => $verifiable->defaultBuild,
            $verifiable instanceof AddonVersion => $verifiable,
            default => null,
        };
    }
};
