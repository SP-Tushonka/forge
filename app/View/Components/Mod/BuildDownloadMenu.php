<?php

declare(strict_types=1);

namespace App\View\Components\Mod;

use App\Models\ModVersion;
use App\Models\ModVersionBuild;
use App\Models\SptVersion;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\View\Component;
use Illuminate\View\View;

final class BuildDownloadMenu extends Component
{
    /**
     * Create a new component instance.
     *
     * @param  Collection<int, ModVersionBuild>  $builds
     * @param  Collection<int, mixed>  $dependencies
     */
    public function __construct(
        public string $name,
        public ModVersion $version,
        public Collection $builds,
        public string $versionDescriptionHtml,
        public CarbonImmutable $versionUpdatedAt,
        public Collection $dependencies = new Collection,
    ) {
        //
    }

    /**
     * The unique modal name for a build's download modal.
     */
    public function modalName(ModVersionBuild $build): string
    {
        return $this->name.'-build-'.$build->id;
    }

    /**
     * The SPT versions the viewer can see this build covering, newest first.
     *
     * @return list<string>
     */
    public function sptVersions(ModVersionBuild $build): array
    {
        return array_values($build->visibleSptVersions->map(fn (SptVersion $sptVersion): string => $sptVersion->version)->all());
    }

    /**
     * Get the view / contents that represent the component.
     */
    public function render(): View
    {
        return view('components.mod.build-download-menu');
    }
}
