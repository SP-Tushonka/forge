<?php

declare(strict_types=1);

namespace App\Traits\Livewire;

use App\Models\Mod;
use App\Models\ModVersionBuild;
use App\Models\Scopes\PublishedSptVersionScope;
use App\Models\SptVersion;
use App\Rules\DirectDownloadLink;
use App\Rules\SemverConstraint as SemverConstraintRule;
use App\Rules\SingleMinorVersionRange;
use App\Support\VersionMatcher;
use Exception;
use Flux\Flux;

/**
 * The download link, SPT range, GUID prompt and VirusTotal fields of one build. The host component needs a public
 * `Mod $mod`.
 *
 * @property-read bool $modGuidRequired
 */
trait ManagesBuildFields
{
    public string $link = '';

    public string $sptVersionConstraint = '';

    /**
     * @var array<int, array{url: string, label: string}>
     */
    public array $virusTotalLinks = [];

    /**
     * @var array<int, array{version: string, color_class: string, is_published: bool, publish_date: ?string}>
     */
    public array $matchingSptVersions = [];

    public string $modGuid = '';

    public string $newModGuid = '';

    public bool $guidSaved = false;

    /**
     * Kept to read the content length once validation has fetched it.
     */
    private ?DirectDownloadLink $downloadLinkRule = null;

    /**
     * Get whether mod GUID is required based on SPT version constraint.
     */
    public function getModGuidRequiredProperty(): bool
    {
        if ($this->sptVersionConstraint === '' || $this->sptVersionConstraint === '0') {
            return false;
        }

        try {
            $validSptVersions = SptVersion::allValidVersions(includeUnpublished: true);
            $compatibleSptVersions = VersionMatcher::satisfiedBy($validSptVersions, $this->sptVersionConstraint);

            foreach ($compatibleSptVersions as $version) {
                if (VersionMatcher::satisfies($version, '>=4.0.0')) {
                    return true;
                }
            }
        } catch (Exception) {
            return false;
        }

        return false;
    }

    /**
     * Update the matching SPT versions when the constraint changes.
     */
    public function updatedSptVersionConstraint(): void
    {
        $this->guidSaved = false;

        if ($this->sptVersionConstraint === '' || $this->sptVersionConstraint === '0') {
            $this->matchingSptVersions = [];

            return;
        }

        try {
            $validSptVersions = SptVersion::allValidVersions(includeUnpublished: true);
            $compatibleSptVersions = VersionMatcher::satisfiedBy($validSptVersions, $this->sptVersionConstraint);

            $this->matchingSptVersions = SptVersion::query()
                ->withoutGlobalScope(PublishedSptVersionScope::class)
                ->whereIn('version', $compatibleSptVersions)
                ->select(['version', 'color_class', 'publish_date'])
                ->orderByDesc('version_major')
                ->orderByDesc('version_minor')
                ->orderByDesc('version_patch')
                ->orderBy('version_labels')
                ->get()
                ->map(
                    fn (SptVersion $version): array => [
                        'version' => $version->version,
                        'color_class' => $version->color_class,
                        'is_published' => ! is_null($version->publish_date) && $version->publish_date->lte(now()),
                        'publish_date' => $version->publish_date?->format('Y-m-d H:i:s'),
                    ],
                )
                ->all();
        } catch (Exception) {
            $this->matchingSptVersions = [];
        }
    }

    /**
     * Save the GUID to the mod without refreshing the page.
     */
    public function saveGuid(): void
    {
        $this->authorize('update', $this->mod);

        $this->validate(
            [
                'newModGuid' => ['required', 'string', 'max:255', 'regex:'.Mod::GUID_REGEX, 'unique:mods,guid,'.$this->mod->id],
            ],
            [
                'newModGuid.required' => 'The mod GUID is required.',
                'newModGuid.regex' => 'The mod GUID must use reverse domain notation (e.g., com.username.modname) with only lowercase letters, numbers, hyphens, and dots.',
            ],
        );

        $this->mod->guid = $this->newModGuid;
        $this->mod->save();

        $this->modGuid = $this->mod->guid ?? '';
        $this->guidSaved = true;

        Flux::toast(heading: 'GUID Saved', text: 'Mod GUID has been successfully saved.', variant: 'success');
    }

    public function addVirusTotalLink(): void
    {
        $this->virusTotalLinks[] = ['url' => '', 'label' => ''];
    }

    public function removeVirusTotalLink(int $index): void
    {
        unset($this->virusTotalLinks[$index]);
        $this->virusTotalLinks = array_values($this->virusTotalLinks);
    }

    /**
     * Replace the build's VirusTotal links with the non-empty ones entered.
     */
    protected function saveVirusTotalLinks(ModVersionBuild $build): void
    {
        $build->virusTotalLinks()->delete();

        foreach ($this->virusTotalLinks as $virusTotalLink) {
            if (! empty($virusTotalLink['url'])) {
                $build->virusTotalLinks()->create([
                    'url' => $virusTotalLink['url'],
                    'label' => empty($virusTotalLink['label']) ? '' : $virusTotalLink['label'],
                ]);
            }
        }
    }

    /**
     * @return array<string, mixed>
     */
    protected function buildFieldRules(): array
    {
        $this->downloadLinkRule = new DirectDownloadLink();

        return [
            'virusTotalLinks' => 'required|array|min:1',
            'virusTotalLinks.*.url' => 'required|string|url|starts_with:https://www.virustotal.com/',
            'virusTotalLinks.*.label' => 'nullable|string|max:255',
            'sptVersionConstraint' => ['required', 'string', 'max:75', new SemverConstraintRule(), new SingleMinorVersionRange()],
            // Capped at the link column size (varchar 255): an over-long signed asset URL would otherwise pass
            // validation and 500 at insert. bail skips the network HEAD check once a cheaper rule fails.
            'link' => ['bail', 'required', 'string', 'max:255', 'url', 'starts_with:https://,http://', $this->downloadLinkRule],
        ];
    }

    /**
     * @return array<string, string>
     */
    protected function buildFieldMessages(): array
    {
        $messages = [
            'newModGuid.required' => 'A mod GUID is required for versions compatible with SPT 4.0.0 or above.',
            'newModGuid.regex' => 'The mod GUID must use reverse domain notation (e.g., com.username.modname) with only lowercase letters, numbers, and dots.',
            'newModGuid.unique' => 'This mod GUID is already in use by another mod.',
            'virusTotalLinks.required' => 'At least one VirusTotal link is required.',
            'virusTotalLinks.min' => 'At least one VirusTotal link is required.',
            'virusTotalLinks.*.url.required' => 'Please enter a valid VirusTotal URL.',
            'virusTotalLinks.*.url.url' => 'Please enter a valid URL (e.g., https://www.virustotal.com/...).',
            'virusTotalLinks.*.url.starts_with' => 'The URL must start with https://www.virustotal.com/',
            'virusTotalLinks.*.label.max' => 'The label must not exceed 255 characters.',
        ];

        foreach (array_keys($this->virusTotalLinks) as $index) {
            $messages[sprintf('virusTotalLinks.%d.url.required', $index)] = 'Please provide a VirusTotal URL.';
            $messages[sprintf('virusTotalLinks.%d.url.url', $index)] = 'Please provide a valid URL.';
            $messages[sprintf('virusTotalLinks.%d.url.starts_with', $index)] = 'The URL must be from VirusTotal (https://www.virustotal.com/).';
        }

        return $messages;
    }
}
