<?php

declare(strict_types=1);

namespace App\View\Components\Mod;

use App\Models\ModIssue;
use App\Models\ModVersion;
use App\Models\ModVersionBuild;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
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
     * Delete counts too, so an owner blocked from mods can still remove what they own.
     */
    public function canManage(): bool
    {
        return Gate::any(['update', 'delete'], $this->version);
    }

    /**
     * The last build can't be removed, so delete alone leaves the row menu empty on a single-build version.
     */
    public function hasBuildMenu(): bool
    {
        return Gate::check('update', $this->version)
            || ($this->version->builds->count() > 1 && Gate::check('delete', $this->version));
    }

    /**
     * Visible builds for everyone. The team and staff also get held ones, so they can test the file.
     */
    public function isDownloadable(ModVersionBuild $build): bool
    {
        return $build->isVisible() || ($build->isHeld() && ! $build->disabled && $this->isTeamOrStaff());
    }

    /**
     * The builds the viewer sees: whoever can manage the version gets all of them, disabled ones included, everyone else
     * only the downloadable ones. Newest SPT first, builds no player can see yet after the released ones, legacy last.
     *
     * @return Collection<int, ModVersionBuild>
     */
    public function builds(): Collection
    {
        $builds = $this->version->builds;

        if (! $this->canManage()) {
            $builds = $builds->filter($this->isDownloadable(...));
        }

        return ModVersionBuild::newestSptFirst($builds);
    }

    /**
     * Whoever can act on a build gets the builds table, everyone else only when there is a choice to make.
     */
    public function showBuildsTable(): bool
    {
        if ($this->hasBuildMenu()) {
            return true;
        }

        return $this->builds()->count() > 1;
    }

    /**
     * The build a single-build card describes.
     */
    public function primaryBuild(): ?ModVersionBuild
    {
        return $this->builds()->first($this->isDownloadable(...));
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

    private function isTeamOrStaff(): bool
    {
        $user = Auth::user();

        return $user instanceof User && ($user->isModOrAdmin() || $this->version->mod->isCollaborator($user));
    }
}
