<?php

declare(strict_types=1);

use App\Enums\FikaCompatibility;
use App\Enums\TrackingEventType;
use App\Facades\Track;
use App\Livewire\Concerns\RendersMarkdownPreview;
use App\Models\Mod;
use App\Models\ModCategory;
use App\Models\ModVersion;
use App\Models\ModVersionBuild;
use App\Models\Scopes\PublishedScope;
use App\Models\SptVersion;
use App\Rules\Semver as SemverRule;
use App\Rules\SemverConstraint as SemverConstraintRule;
use App\Services\SptVersionService;
use App\Support\VersionMatcher;
use Flux\Flux;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Validate;
use Livewire\Component;
use Spatie\Honeypot\Http\Livewire\Concerns\HoneypotData;
use Spatie\Honeypot\Http\Livewire\Concerns\UsesSpamProtection;

new #[Layout('layouts::base')] class extends Component
{
    use RendersMarkdownPreview;
    use UsesSpamProtection;

    /**
     * The honeypot data to be validated.
     */
    public HoneypotData $honeypotData;

    /**
     * The mod being edited.
     */
    public Mod $mod;

    /**
     * The mod version being edited.
     */
    public ModVersion $modVersion;

    /**
     * The version number.
     */
    public string $version = '';

    /**
     * The description of the mod version.
     */
    #[Validate('required|string')]
    public string $description = '';

    /**
     * The published at date of the mod version.
     */
    #[Validate('nullable|date')]
    public ?string $publishedAtDate = null;

    /**
     * The published at time of the mod version.
     */
    #[Validate('nullable|date_format:H:i')]
    public ?string $publishedAtTime = null;

    /**
     * Whether to pin the mod version to unpublished SPT versions.
     */
    public bool $pinToSptVersions = false;

    /**
     * The Fika compatibility status for this mod version.
     */
    public string $fikaCompatibilityStatus = 'unknown';

    /**
     * The mod dependencies to be created.
     *
     * @var array<int, array{id: string, modId: string, constraint: string}>
     */
    public array $dependencies = [];

    /**
     * The matching mod versions for each dependency constraint.
     *
     * @var array<int, array<int, array{id: int, mod_name: string, version: string}>>
     */
    public array $matchingDependencyVersions = [];

    /**
     * The mod category ID (for checking if category is set).
     */
    public ?int $modCategoryId = null;

    /**
     * The new category ID to set on the mod if needed.
     */
    public string $newModCategoryId = '';

    /**
     * Whether the category has been successfully saved.
     */
    public bool $categorySaved = false;

    /**
     * Mount the component.
     */
    public function mount(Mod $mod, ModVersion $modVersion): void
    {
        $this->honeypotData = new HoneypotData();

        $this->mod = $mod;
        $this->modVersion = $modVersion;
        $this->modCategoryId = $mod->category_id;

        $this->authorize('update', [$this->modVersion, $this->mod]);

        $this->version = $modVersion->version;
        $this->description = $modVersion->description;
        $this->fikaCompatibilityStatus = $modVersion->fika_compatibility->value;
        if ($modVersion->published_at) {
            $publishedAtLocal = Date::parse($modVersion->published_at)
                ->setTimezone(auth()->user()->timezone ?? 'UTC');
            $this->publishedAtDate = $publishedAtLocal->format('Y-m-d');
            $this->publishedAtTime = $publishedAtLocal->format('H:i');
        }

        $this->loadExistingDependencies();

        $this->loadExistingPinning();
    }

    /**
     * Setting the GUID or category edits the mod itself, which takes Edit details, not just the right to upload.
     */
    #[Computed]
    public function canEditMod(): bool
    {
        return Gate::allows('update', $this->mod);
    }

    #[Computed]
    public function lockedByCheck(): bool
    {
        return $this->modVersion->isLockedFor(auth()->user());
    }

    /**
     * Whether the typed number differs from the stored one, in the form the model saves it.
     */
    public function versionChanged(): bool
    {
        return mb_ltrim(mb_trim($this->version), 'vV') !== $this->modVersion->version;
    }

    /**
     * Save the category to the mod without refreshing the page.
     */
    public function saveCategory(): void
    {
        $this->authorize('update', $this->mod);

        // Validate the category
        $this->validate(
            [
                'newModCategoryId' => 'required|exists:mod_categories,id',
            ],
            [
                'newModCategoryId.required' => 'Please select a category.',
                'newModCategoryId.exists' => 'The selected category is invalid.',
            ],
        );

        // Save the category to the mod
        $this->mod->category_id = (int) $this->newModCategoryId;
        $this->mod->save();

        // Update the component state
        $this->modCategoryId = (int) $this->newModCategoryId;
        $this->categorySaved = true;

        // Show success message
        Flux::toast(heading: 'Category Saved', text: 'Mod category has been successfully saved.', variant: 'success');
    }

    /**
     * Add a new dependency.
     */
    public function addDependency(): void
    {
        $uniqueId = uniqid();
        $this->dependencies[] = [
            'id' => $uniqueId,
            'modId' => '',
            'constraint' => '',
        ];
        $this->matchingDependencyVersions[count($this->dependencies) - 1] = [];
    }

    /**
     * Remove a dependency.
     */
    public function removeDependency(int $index): void
    {
        unset($this->dependencies[$index]);
        unset($this->matchingDependencyVersions[$index]);
        $this->dependencies = array_values($this->dependencies);
        $this->matchingDependencyVersions = array_values($this->matchingDependencyVersions);
    }

    /**
     * Update a dependency's mod ID.
     */
    public function updateDependencyModId(int $index, string $modId): void
    {
        if (isset($this->dependencies[$index])) {
            $this->dependencies[$index]['modId'] = $modId;

            // Auto-populate constraint with latest version if the constraint is currently empty.
            if ($modId !== '' && $this->dependencies[$index]['constraint'] === '') {
                $versions = ModVersion::versionNumbers((int) $modId);
                if ($versions !== []) {
                    $this->dependencies[$index]['constraint'] = '~'.$versions[0];
                }
            }

            $this->updateMatchingDependencyVersions($index);
        }
    }

    /**
     * Update a dependency's constraint.
     */
    public function updateDependencyConstraint(int $index, string $constraint): void
    {
        if (isset($this->dependencies[$index])) {
            $this->dependencies[$index]['constraint'] = $constraint;
            $this->updateMatchingDependencyVersions($index);
        }
    }

    /**
     * Update the matching versions for a dependency constraint.
     */
    public function updatedDependencies(mixed $value, ?string $property = null): void
    {
        if ($property === null) {
            return;
        }

        // Extract the index from the property path
        if (preg_match('/^(\d+)\.(constraint|modId)$/', $property, $matches)) {
            $index = (int) $matches[1];

            // Update matching versions when either modId or constraint changes
            $this->updateMatchingDependencyVersions($index);
        }
    }

    /**
     * Every build of the version, with what its label reads.
     *
     * @return Collection<int, ModVersionBuild>
     */
    #[Computed]
    public function builds(): Collection
    {
        return $this->modVersion->builds()->with(['latestSptVersion', 'sptVersions'])->get();
    }

    /**
     * The unpublished SPT versions covered by the enabled builds.
     *
     * @return array<int, array{id: int, version: string, color_class: string}>
     */
    public function getUnpublishedSptVersions(): array
    {
        return $this->builds
            ->reject(fn (ModVersionBuild $build): bool => $build->disabled)
            ->flatMap(fn (ModVersionBuild $build): Collection => $build->sptVersions)
            ->unique('id')
            ->reject(fn (SptVersion $sptVersion): bool => $sptVersion->is_published)
            ->map(fn (SptVersion $sptVersion): array => [
                'id' => $sptVersion->id,
                'version' => $sptVersion->version,
                'color_class' => $sptVersion->color_class,
            ])
            ->values()
            ->all();
    }

    /**
     * Check if any enabled build covers an unpublished SPT version.
     */
    public function hasUnpublishedSptVersions(): bool
    {
        return $this->getUnpublishedSptVersions() !== [];
    }

    /**
     * Get all mod categories ordered by title.
     *
     * @return Collection<int, ModCategory>
     */
    #[Computed]
    public function categories(): Collection
    {
        return ModCategory::cachedOrdered();
    }

    /**
     * Save the mod version changes.
     */
    public function save(): void
    {
        $this->authorize('update', [$this->modVersion, $this->mod]);

        // Validate the honeypot data.
        $this->protectAgainstSpam();

        // The model strips a "v" prefix on save, so the duplicate check must see the stored form.
        $this->version = mb_ltrim(mb_trim($this->version), 'vV');

        $validated = $this->validate();
        if (! $validated) {
            return;
        }

        // Additional validation for matching versions
        if (! $this->validateDependenciesHaveMatchingVersions()) {
            return;
        }

        $versionChanged = $this->versionChanged();

        if ($versionChanged && $this->modVersion->isLockedFor(auth()->user())) {
            $this->addError('version', __('Being checked, try again in a moment.'));

            return;
        }

        // Combine date and time into a single published_at value, converting from user timezone to UTC.
        $publishedAtCarbon = null;
        if ($this->publishedAtDate !== null && $this->publishedAtDate !== '') {
            $userTimezone = auth()->user()->timezone ?? 'UTC';
            $dateTimeString = $this->publishedAtDate.' '.($this->publishedAtTime ?? '00:00');
            $publishedAtCarbon = Date::parse($dateTimeString, $userTimezone)->setTimezone('UTC')->second(0);
        }

        /** @var array{version: string, description: string} $validated */
        DB::transaction(function () use ($validated, $publishedAtCarbon): void {
            $this->modVersion->version = $validated['version'];
            $this->modVersion->description = $validated['description'];
            $this->modVersion->fika_compatibility = FikaCompatibility::from($this->fikaCompatibilityStatus);
            $this->modVersion->published_at = $publishedAtCarbon;

            $this->modVersion->save();

            $this->syncPins();

            // A held build's SPT row only exists for the pin.
            resolve(SptVersionService::class)->resolve($this->modVersion);

            // Update dependencies
            $this->modVersion->dependencies()->delete();
            foreach ($this->dependencies as $dependency) {
                if (! empty($dependency['modId']) && ($dependency['constraint'] !== '' && $dependency['constraint'] !== '0')) {
                    // Skip self-dependencies
                    if ((int) $dependency['modId'] === $this->mod->id) {
                        continue;
                    }

                    $this->modVersion->dependencies()->create([
                        'dependent_mod_id' => $dependency['modId'],
                        'constraint' => $dependency['constraint'],
                    ]);
                }
            }
        });

        Track::event(TrackingEventType::VERSION_EDIT, $this->modVersion);

        // Not the version's held_at: an older build that stays public would leave it empty.
        $held = $versionChanged && $this->modVersion->builds()->where('disabled', false)->whereNotNull('held_at')->exists();

        Flux::toast(
            heading: 'Version Updated',
            text: $held
                ? __('It goes public once it passes the file check.')
                : 'Mod version has been successfully updated.',
            variant: 'success',
        );

        $this->redirect($this->modVersion->mod->detail_url, navigate: true);
    }

    /**
     * Get custom validation rules for dependencies.
     *
     * @return array<string, mixed>
     */
    protected function rules(): array
    {
        $rules = [];

        // Add mod category validation if mod doesn't have one and hasn't been saved already
        if (($this->modCategoryId === null || $this->modCategoryId === 0) && ! $this->categorySaved) {
            $rules['newModCategoryId'] = ['required', 'exists:mod_categories,id'];
        }

        foreach ($this->dependencies as $index => $dependency) {
            // If either field is filled, both are required
            if (! empty($dependency['modId']) || ! empty($dependency['constraint'])) {
                $rules[sprintf('dependencies.%d.modId', $index)] = 'required|exists:mods,id';
                $rules[sprintf('dependencies.%d.constraint', $index)] = ['required', 'string', new SemverConstraintRule()];
            } else {
                $rules[sprintf('dependencies.%d.modId', $index)] = 'nullable|exists:mods,id';
                $rules[sprintf('dependencies.%d.constraint', $index)] = ['nullable', 'string', new SemverConstraintRule()];
            }
        }

        $rules['version'] = [
            'required',
            'string',
            'max:50',
            new SemverRule(),
            Rule::unique('mod_versions', 'version')->where('mod_id', $this->mod->id)->ignore($this->modVersion->id),
        ];

        return $rules;
    }

    /**
     * Get custom validation messages.
     *
     * @return array<string, string>
     */
    protected function messages(): array
    {
        $messages = [
            'version.unique' => __('Version :version already exists on this mod. To add a download for another SPT version, use "Add Build" on that version in the Versions tab.', ['version' => $this->version]),
            'newModCategoryId.required' => 'A category is required before publishing a mod version.',
            'newModCategoryId.exists' => 'The selected category is invalid.',
        ];

        foreach (array_keys($this->dependencies) as $index) {
            $messages[sprintf('dependencies.%d.modId.required', $index)] = 'Please select a mod.';
            $messages[sprintf('dependencies.%d.modId.exists', $index)] = 'The selected mod does not exist.';
            $messages[sprintf('dependencies.%d.constraint.required', $index)] = 'Please specify a version constraint.';
            $messages[sprintf('dependencies.%d.constraint.string', $index)] = 'This version constraint is invalid.';
        }

        return $messages;
    }

    /**
     * Validate dependencies have matching versions.
     */
    protected function validateDependenciesHaveMatchingVersions(): bool
    {
        $hasErrors = false;

        foreach ($this->dependencies as $index => $dependency) {
            // Skip if both fields are empty (optional dependency)
            if (empty($dependency['modId']) && empty($dependency['constraint'])) {
                continue;
            }

            // Check if there are matching versions
            if (($dependency['modId'] !== '' && $dependency['modId'] !== '0') && ($dependency['constraint'] !== '' && $dependency['constraint'] !== '0') && (! isset($this->matchingDependencyVersions[$index]) || $this->matchingDependencyVersions[$index] === [])) {
                $this->addError(sprintf('dependencies.%d.constraint', $index), 'No matching versions found. Please adjust the version constraint.');
                $hasErrors = true;
            }
        }

        return ! $hasErrors;
    }

    /**
     * Unticking unpins every SPT version. Ticking keeps an existing pin set, so a later build never extends it, and
     * otherwise pins the unpublished versions the enabled builds cover.
     */
    private function syncPins(): void
    {
        $pinned = $this->modVersion->sptVersions()->wherePivot('pinned_to_spt_publish', true)->get();

        if (! $this->pinToSptVersions) {
            foreach ($pinned as $sptVersion) {
                $this->modVersion->sptVersions()->updateExistingPivot($sptVersion->id, ['pinned_to_spt_publish' => false]);
            }

            return;
        }

        if ($pinned->isNotEmpty()) {
            return;
        }

        foreach ($this->getUnpublishedSptVersions() as $sptVersion) {
            $this->modVersion->sptVersions()->syncWithoutDetaching([$sptVersion['id'] => ['pinned_to_spt_publish' => true]]);
        }
    }

    /**
     * Load existing dependencies from the database.
     */
    private function loadExistingDependencies(): void
    {
        $this->dependencies = [];
        $this->matchingDependencyVersions = [];

        foreach ($this->modVersion->dependencies as $index => $dependency) {
            $this->dependencies[] = [
                'id' => uniqid(),
                'modId' => (string) $dependency->dependent_mod_id,
                'constraint' => $dependency->constraint,
            ];
            $this->updateMatchingDependencyVersions($index);
        }
    }

    /**
     * Load existing pinning state from the database.
     */
    private function loadExistingPinning(): void
    {
        $this->pinToSptVersions = $this->modVersion->sptVersions()->wherePivot('pinned_to_spt_publish', true)->exists();
    }

    /**
     * Update the matching mod versions for a specific dependency.
     */
    private function updateMatchingDependencyVersions(int $index): void
    {
        if (! isset($this->dependencies[$index])) {
            return;
        }

        $dependency = $this->dependencies[$index];

        if (empty($dependency['modId']) || empty($dependency['constraint'])) {
            $this->matchingDependencyVersions[$index] = [];

            return;
        }

        try {
            $mod = Mod::query()->find($dependency['modId']);
            if (! $mod) {
                $this->matchingDependencyVersions[$index] = [];

                return;
            }

            $versions = $mod
                ->versions()
                ->withoutGlobalScope(PublishedScope::class)
                ->get()
                ->filter(fn (ModVersion $version): bool => VersionMatcher::satisfies($version->version, $dependency['constraint']))
                ->map(
                    fn (ModVersion $version): array => [
                        'id' => $version->id,
                        'mod_name' => $mod->name,
                        'version' => $version->version,
                    ],
                )
                ->values()
                ->all();

            $this->matchingDependencyVersions[$index] = $versions;
        } catch (Exception) {
            $this->matchingDependencyVersions[$index] = [];
        }
    }
};
