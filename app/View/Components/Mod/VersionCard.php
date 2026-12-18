<?php

declare(strict_types=1);

namespace App\View\Components\Mod;

use App\Models\ModIssue;
use App\Models\ModVersion;
use App\Models\ModVersionBuild;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\Component;
use Illuminate\View\View;

final class VersionCard extends Component
{
    /**
     * Create a new component instance.
     *
     * @param  list<ModIssue>  $fixedIssues
     */
    public function __construct(
        public ModVersion $version,
        public ?int $latestVersionId = null,
        public ?bool $showActions = null,
        public array $fixedIssues = [],
    ) {
        //
    }

    /**
     * Whether this version is the latest version of the mod.
     */
    public function isLatest(): bool
    {
        return $this->latestVersionId !== null && $this->version->id === $this->latestVersionId;
    }

    /**
     * The unique modal name for this version's download modal.
     */
    public function modalName(): string
    {
        return 'version-download-'.$this->version->id;
    }

    /**
     * The unique modal name for this version's verification details modal.
     */
    public function verificationModalName(): string
    {
        return 'version-verification-'.$this->version->id;
    }

    /**
     * The builds the viewer sees: the team gets all of them, disabled ones included, everyone else only the visible
     * ones. Newest SPT first, builds no player can see yet after the released ones, legacy last.
     *
     * @return Collection<int, ModVersionBuild>
     */
    public function builds(): Collection
    {
        $builds = $this->version->builds;

        if (! Gate::check('update', $this->version)) {
            $builds = $builds->filter(fn (ModVersionBuild $build): bool => $build->isVisible());
        }

        return ModVersionBuild::newestSptFirst($builds);
    }

    /**
     * Team members always get the builds table, everyone else only when there is a choice to make.
     */
    public function showBuildsTable(): bool
    {
        if (Gate::check('update', $this->version)) {
            return true;
        }

        return $this->builds()->count() > 1;
    }

    /**
     * The build a single-build card describes.
     */
    public function primaryBuild(): ?ModVersionBuild
    {
        return $this->builds()->first(fn (ModVersionBuild $build): bool => $build->isVisible());
    }

    public function buildModalName(ModVersionBuild $build): string
    {
        return 'build-download-'.$build->id;
    }

    public function buildVerificationModalName(ModVersionBuild $build): string
    {
        return 'build-verification-'.$build->id;
    }

    /**
     * Get the view / contents that represent the component.
     */
    public function render(): View
    {
        return view('components.mod.version-card');
    }
}
