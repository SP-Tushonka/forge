<?php

declare(strict_types=1);

namespace App\Traits\Livewire;

use App\Enums\ModIssueType;
use App\Enums\VersionChange;
use App\Enums\VersionTagColor;
use App\Jobs\GenerateThumbnailVariants;
use App\Models\Mod;
use App\Models\ModVersion;
use App\Models\ModVersionBuild;
use App\Models\Scopes\PublishedScope;
use App\Models\SourceCodeLink;
use App\Models\SptVersion;
use App\Services\ThumbnailService;
use App\Support\VersionMatcher;
use Carbon\CarbonImmutable;
use Exception;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Locked;

/**
 * The mod detail field set, shared by the public mod edit page and the staff Mod tool.
 *
 * Properties are declared here rather than in a Livewire form object on purpose: a form object
 * namespaces every binding and error key under "form.", which would rename all of these fields
 * and invalidate the existing test suite.
 *
 * @phpstan-ignore trait.unused
 */
trait EditsMod
{
    public ?UploadedFile $thumbnail = null;

    public string $name = '';

    public string $guid = '';

    public string $teaser = '';

    public string $description = '';

    public string $license = '';

    public string $category = '';

    /** @var array<int, array{key: string, url: string, label: string|null}> */
    public array $sourceCodeLinks = [];

    public ?string $publishedAtDate = null;

    public ?string $publishedAtTime = null;

    /** Set when the form is filled. A date left empty by a block must not be saved once the block is lifted. */
    #[Locked]
    public bool $publishingWasRefused = false;

    public bool $containsAds = false;

    public bool $commentsDisabled = false;

    /** @var array<string, string> */
    public array $commentVersionColors = [];

    public bool $disableProfileBindingNotice = false;

    public bool $cheatNotice = false;

    public bool $addonsDisabled = false;

    public bool $listsDisabled = false;

    public bool $issuesEnabled = false;

    /**
     * The issue types this mod accepts, as enum values. Stored inverted on the mod, so a type added later is
     * accepted until the owner switches it off.
     *
     * @var list<string>
     */
    public array $allowedIssueTypes = [];

    /**
     * Add a new source code link input.
     */
    public function addSourceCodeLink(): void
    {
        if (count($this->sourceCodeLinks) < 4) {
            $this->sourceCodeLinks[] = ['key' => uniqid('link-'), 'url' => '', 'label' => ''];
        }
    }

    /**
     * Remove a source code link input.
     */
    public function removeSourceCodeLink(int $index): void
    {
        if (count($this->sourceCodeLinks) > 1) {
            array_splice($this->sourceCodeLinks, $index, 1);
        }
    }

    /**
     * Remove the pending upload from the form. Does not affect the stored thumbnail.
     */
    public function removeThumbnail(): void
    {
        $this->thumbnail = null;
        $this->resetErrorBag('thumbnail');
    }

    /**
     * Hydrate every field from the mod.
     */
    protected function setModFields(Mod $mod): void
    {
        $this->name = $mod->name;
        $this->guid = $mod->guid ?? '';
        $this->teaser = $mod->teaser;
        $this->description = $mod->description;
        $this->license = (string) $mod->license_id;
        $this->category = (string) ($mod->category_id ?? '');

        $this->sourceCodeLinks = $mod->sourceCodeLinks
            ->values()
            ->map(
                fn (SourceCodeLink $link, int $index): array => [
                    'key' => 'link-'.$index,
                    'url' => $link->url,
                    'label' => $link->label,
                ],
            )
            ->all();

        // Ensure at least one empty link input if no links exist
        if ($this->sourceCodeLinks === []) {
            $this->sourceCodeLinks[] = ['key' => 'link-0', 'url' => '', 'label' => ''];
        }

        $this->publishingWasRefused = $mod->publishingRefused();

        if ($mod->published_at) {
            $publishedAtLocal = Date::parse($mod->published_at)
                ->setTimezone(auth()->user()->timezone ?? 'UTC');
            $this->publishedAtDate = $publishedAtLocal->format('Y-m-d');
            $this->publishedAtTime = $publishedAtLocal->format('H:i');
        }

        $this->containsAds = (bool) $mod->contains_ads;
        $this->commentsDisabled = (bool) $mod->comments_disabled;
        foreach (VersionChange::cases() as $change) {
            $this->commentVersionColors[$change->value] = $mod->getCommentVersionTagColor($change)->value;
        }

        $this->disableProfileBindingNotice = (bool) $mod->profile_binding_notice_disabled;
        $this->cheatNotice = (bool) $mod->cheat_notice;
        $this->addonsDisabled = (bool) $mod->addons_disabled;
        $this->listsDisabled = (bool) $mod->lists_disabled;
        $this->issuesEnabled = (bool) $mod->issues_enabled;
        $this->allowedIssueTypes = array_map(fn (ModIssueType $type): string => $type->value, $mod->enabledIssueTypes());
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, mixed>
     */
    protected function modRules(Mod $mod): array
    {
        // GUID is required if any existing mod version targets SPT >= 4.0.0
        $guidRules = [
            $this->guidRequiredFor($mod) ? 'required' : 'nullable',
            'string',
            'max:255',
            'regex:'.Mod::GUID_REGEX,
            'unique:mods,guid,'.$mod->id,
        ];

        return [
            'thumbnail' => 'nullable|mimes:jpg,jpeg,png,webp,gif,avif|max:2048',
            'name' => 'required|string|max:75',
            'guid' => $guidRules,
            'teaser' => 'required|string|max:255',
            'description' => 'required|string',
            'license' => 'required|exists:licenses,id',
            'category' => 'required|exists:mod_categories,id',
            'sourceCodeLinks' => 'required|array|min:1|max:4',
            'sourceCodeLinks.*.url' => 'required|url|starts_with:https://,http://',
            'sourceCodeLinks.*.label' => 'nullable|string|max:50',
            'publishedAtDate' => 'nullable|date',
            'publishedAtTime' => 'nullable|date_format:H:i',
            'containsAds' => 'boolean',
            'commentsDisabled' => 'boolean',
            'commentVersionColors' => 'required|array:'.implode(',', array_keys(VersionChange::defaultTagColors())),
            'commentVersionColors.*' => ['required', Rule::enum(VersionTagColor::class)],
            'disableProfileBindingNotice' => 'boolean',
            'cheatNotice' => 'boolean',
            'addonsDisabled' => 'boolean',
            'listsDisabled' => 'boolean',
            'issuesEnabled' => 'boolean',
            'allowedIssueTypes' => [Rule::requiredIf($this->issuesEnabled), 'array'],
            'allowedIssueTypes.*' => [Rule::enum(ModIssueType::class)],
        ];
    }

    /**
     * Get custom validation messages.
     *
     * @return array<string, string>
     */
    protected function modMessages(): array
    {
        return [
            'sourceCodeLinks.required' => 'At least one source code link is required.',
            'sourceCodeLinks.min' => 'At least one source code link is required.',
            'sourceCodeLinks.max' => 'You can add a maximum of 4 source code links.',
            'sourceCodeLinks.*.url.required' => 'Please enter a valid URL for the source code.',
            'sourceCodeLinks.*.url.url' => 'Please enter a valid URL (e.g., https://github.com/username/repo).',
            'sourceCodeLinks.*.url.starts_with' => 'The URL must start with https:// or http://',
            'sourceCodeLinks.*.label.max' => 'The label must not exceed 50 characters.',
            'allowedIssueTypes.required' => 'Keep at least one issue type enabled, or switch the issue tracker off.',
        ];
    }

    /**
     * Whether any build of any version targets SPT 4.0.0+, which makes the GUID required.
     */
    protected function guidRequiredFor(Mod $mod): bool
    {
        $constraints = ModVersionBuild::query()
            ->whereIn('mod_version_id', ModVersion::query()
                ->withoutGlobalScope(PublishedScope::class)
                ->where('mod_id', $mod->id)
                ->select('id'))
            ->distinct()
            ->pluck('spt_version_constraint');

        return $constraints->contains(fn (string $constraint): bool => $this->constraintSatisfiesSpt4OrAbove($constraint));
    }

    /**
     * Combine the date and time inputs into a single UTC value.
     */
    protected function publishedAtValue(Mod $mod, string $timezone): ?CarbonImmutable
    {
        // The form's date may predate the block. Keeping the stored one also leaves alone a mod that was published
        // while the owner held a role.
        if ($this->publishingWasRefused || $mod->publishingRefused()) {
            return $mod->published_at;
        }

        if ($this->publishedAtDate === null || $this->publishedAtDate === '') {
            return null;
        }

        $dateTimeString = $this->publishedAtDate.' '.($this->publishedAtTime ?? '00:00');

        return Date::parse($dateTimeString, $timezone)->setTimezone('UTC')->second(0);
    }

    /**
     * Whether the license has to be proven again on this save.
     */
    protected function requiresLicenseReverification(Mod $mod, ?CarbonImmutable $publishedAt): bool
    {
        if (! $publishedAt instanceof CarbonImmutable || ! $this->customLicenseSelected) {
            return false;
        }

        if ($mod->published_at === null || $mod->license_id !== (int) $this->license) {
            return true;
        }

        $stored = $mod->sourceCodeLinks()->pluck('url')->all();
        $submitted = $this->sourceCodeUrls();
        sort($stored);
        sort($submitted);

        return $stored !== $submitted;
    }

    /**
     * The non empty source code links entered on the form.
     *
     * @return list<string>
     */
    protected function sourceCodeUrls(): array
    {
        $urls = array_map(static fn (array $link): string => $link['url'], $this->sourceCodeLinks);

        return array_values(array_filter($urls, static fn (string $url): bool => mb_trim($url) !== ''));
    }

    /**
     * Write every field, the thumbnail and the source code links.
     */
    protected function applyModFields(Mod $mod, string $timezone): Mod
    {
        $mod->name = $this->name;
        // Slug from the stored (censored) name so a censored word never leaks into the URL
        $mod->slug = Str::slug($mod->name);
        $mod->guid = $this->guid;
        $mod->teaser = $this->teaser;
        $mod->description = $this->description;
        $mod->license_id = (int) $this->license;
        $mod->category_id = (int) $this->category;
        $mod->contains_ads = $this->containsAds;
        $mod->comments_disabled = $this->commentsDisabled;
        // Only overrides are stored, so a mod left on the defaults follows any later change to them.
        $colorOverrides = array_diff_assoc($this->commentVersionColors, VersionChange::defaultTagColors());
        $mod->comment_version_colors = $colorOverrides === [] ? null : $colorOverrides;
        $mod->profile_binding_notice_disabled = $this->disableProfileBindingNotice;
        $mod->cheat_notice = $this->cheatNotice;
        $mod->addons_disabled = $this->addonsDisabled;
        $mod->lists_disabled = $this->listsDisabled;
        $mod->issues_enabled = $this->issuesEnabled;
        // Only the opt-outs are stored, so a type added later is accepted without the owner touching this page.
        $optedOut = array_values(array_diff(
            array_map(fn (ModIssueType $type): string => $type->value, ModIssueType::cases()),
            $this->allowedIssueTypes,
        ));
        $mod->disabled_issue_types = $optedOut === [] ? null : $optedOut;
        $mod->published_at = $this->publishedAtValue($mod, $timezone);

        if ($this->thumbnail instanceof UploadedFile) {
            /** @var string $diskName */
            $diskName = config('filesystems.asset_upload', 'public');

            // Delete the old thumbnail file from storage
            if ($mod->thumbnail) {
                Storage::disk($diskName)->delete($mod->thumbnail);
            }

            $thumbnailPath = $this->thumbnail->storePublicly(path: 'mods', options: $diskName);
            if ($thumbnailPath !== false) {
                $mod->thumbnail = $thumbnailPath;
            }

            $fileContents = $this->thumbnail->get();
            if ($fileContents !== false) {
                $mod->thumbnail_hash = md5($fileContents);
            }
        }

        $mod->save();

        // Generate resized thumbnail variants in the background.
        if ($this->thumbnail instanceof UploadedFile) {
            dispatch(new GenerateThumbnailVariants($mod));
        }

        $mod->sourceCodeLinks()->delete();
        foreach ($this->sourceCodeLinks as $link) {
            if (! empty($link['url'])) {
                $mod->sourceCodeLinks()->create([
                    'url' => $link['url'],
                    'label' => $link['label'] ?? '',
                ]);
            }
        }

        return $mod;
    }

    /**
     * Delete the stored thumbnail and its generated variants.
     */
    protected function deleteStoredThumbnail(Mod $mod): void
    {
        if (! $mod->thumbnail) {
            return;
        }

        /** @var string $diskName */
        $diskName = config('filesystems.asset_upload', 'public');
        Storage::disk($diskName)->delete($mod->thumbnail);
        resolve(ThumbnailService::class)->deleteVariants($diskName, $mod->thumbnail_variants);

        $mod->thumbnail = '';
        $mod->thumbnail_hash = '';
        $mod->thumbnail_variants = null;
        $mod->save();
    }

    /**
     * Check if a version constraint includes SPT 4.0.0 or above.
     */
    private function constraintSatisfiesSpt4OrAbove(string $constraint): bool
    {
        try {
            // Get all valid SPT versions
            $allSptVersions = SptVersion::allValidVersions();

            // Get versions that match the constraint
            $matchingVersions = VersionMatcher::satisfiedBy($allSptVersions, $constraint);

            // Check if any matching version is >= 4.0.0
            foreach ($matchingVersions as $version) {
                if (VersionMatcher::satisfies($version, '>=4.0.0')) {
                    return true;
                }
            }
        } catch (Exception) {
            // If there's an error parsing the constraint, assume it doesn't require GUID
            return false;
        }

        return false;
    }
}
