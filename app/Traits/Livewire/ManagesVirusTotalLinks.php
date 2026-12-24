<?php

declare(strict_types=1);

namespace App\Traits\Livewire;

use App\Models\AddonVersion;
use App\Models\ModVersionBuild;
use App\Models\VirusTotalLink;
use App\Rules\VirusTotalFileLink;

/**
 * The VirusTotal links of one build or addon version.
 */
trait ManagesVirusTotalLinks
{
    /**
     * @var array<int, array{url: string, label: string}>
     */
    public array $virusTotalLinks = [];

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
     * @param  bool  $isChecked  whether the file check covers what is being saved
     * @return array<string, mixed>
     */
    protected function virusTotalRules(bool $isChecked, ModVersionBuild|AddonVersion|null $editing = null): array
    {
        $urlRules = ['bail', 'required', 'string', 'max:255', 'url', 'starts_with:https://www.virustotal.com/'];

        if ($isChecked && config()->boolean('verification.auto_enabled')) {
            /** @var list<string> $savedUrls */
            $savedUrls = $editing?->virusTotalLinks()->pluck('url')->all() ?? [];
            $urlRules[] = new VirusTotalFileLink($savedUrls);
        }

        return [
            'virusTotalLinks' => 'required|array|min:1|max:25',
            'virusTotalLinks.*.url' => $urlRules,
            'virusTotalLinks.*.label' => 'nullable|string|max:255',
        ];
    }

    /**
     * @return array<string, string>
     */
    protected function virusTotalMessages(): array
    {
        return [
            'virusTotalLinks.required' => 'At least one VirusTotal link is required.',
            'virusTotalLinks.min' => 'At least one VirusTotal link is required.',
            'virusTotalLinks.max' => 'At most 25 VirusTotal links are allowed.',
            'virusTotalLinks.*.url.required' => 'Please enter a valid VirusTotal URL.',
            'virusTotalLinks.*.url.url' => 'Please enter a valid URL (e.g., https://www.virustotal.com/...).',
            'virusTotalLinks.*.url.starts_with' => 'The URL must start with https://www.virustotal.com/',
            'virusTotalLinks.*.url.max' => 'The URL must not exceed 255 characters.',
            'virusTotalLinks.*.label.max' => 'The label must not exceed 255 characters.',
        ];
    }

    /**
     * The hashes of the files the entered links are scans of.
     *
     * @return list<string>
     */
    protected function typedScans(): array
    {
        return VirusTotalLink::scansIn(array_column($this->virusTotalLinks, 'url'));
    }

    /**
     * Replace the target's VirusTotal links with the non-empty ones entered. Other scans hide it until they are checked,
     * or an author could swap them after passing.
     */
    protected function saveVirusTotalLinks(ModVersionBuild|AddonVersion $target): void
    {
        $scansBefore = $target->linkedScans();

        $target->virusTotalLinks()->delete();

        foreach ($this->virusTotalLinks as $virusTotalLink) {
            if (! empty($virusTotalLink['url'])) {
                $target->virusTotalLinks()->create([
                    'url' => $virusTotalLink['url'],
                    'label' => empty($virusTotalLink['label']) ? '' : $virusTotalLink['label'],
                ]);
            }
        }

        $isChecked = $target instanceof AddonVersion || ModVersionBuild::canCheckRange($target->spt_version_constraint);

        if ($isChecked && config()->boolean('verification.auto_enabled') && $target->linkedScans() !== $scansBefore) {
            $target->markHeld()->save();
        }
    }
}
