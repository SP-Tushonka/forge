<?php

declare(strict_types=1);

namespace App\Models;

use App\Contracts\Trackable;
use App\Enums\VerificationStatus;
use App\Models\Scopes\PublishedScope;
use App\Models\Scopes\PublishedSptVersionScope;
use App\Observers\ModVersionBuildObserver;
use App\Support\Stats\SptLine;
use App\Support\VersionMatcher;
use App\Traits\HeldUntilChecked;
use Carbon\CarbonImmutable;
use Database\Factories\ModVersionBuildFactory;
use Illuminate\Database\Eloquent\Attributes\ObservedBy;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Attributes\Touches;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\HasOneThrough;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Support\Collection as BaseCollection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Number;
use Override;

/**
 * @property int $id
 * @property int $mod_version_id
 * @property string $link
 * @property int|null $content_length
 * @property string|null $etag
 * @property string|null $last_modified_header
 * @property string $spt_version_constraint
 * @property VerificationStatus|null $verification_status
 * @property CarbonImmutable|null $last_verified_at
 * @property int $downloads
 * @property bool $disabled
 * @property CarbonImmutable|null $held_at
 * @property CarbonImmutable|null $subscribers_notified_at
 * @property bool $discord_notification_sent
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property-read ModVersion $modVersion
 * @property-read SptVersion|null $latestSptVersion
 * @property-read Collection<int, SptVersion> $sptVersions
 * @property-read Collection<int, SptVersion> $visibleSptVersions
 * @property-read Collection<int, VirusTotalLink> $virusTotalLinks
 * @property-read Collection<int, VerificationResult> $verificationResults
 * @property-read VerificationResult|null $latestVerificationResult
 * @property-read VerificationResult|null $latestCompletedVerificationResult
 * @property-read string|null $formatted_file_size
 */
#[ObservedBy([ModVersionBuildObserver::class])]
#[Touches(['modVersion'])]
final class ModVersionBuild extends Model implements Trackable
{
    /** @use HasFactory<ModVersionBuildFactory> */
    use HasFactory;

    use HeldUntilChecked;

    /**
     * @var array<string, mixed>
     */
    protected $attributes = [
        'spt_version_constraint' => '',
    ];

    /**
     * Order builds newest SPT first, builds no player can see yet after the released ones, legacy last. Eager load
     * latestSptVersion.
     *
     * @param  BaseCollection<int, ModVersionBuild>  $builds
     * @return BaseCollection<int, ModVersionBuild>
     */
    public static function newestSptFirst(BaseCollection $builds): BaseCollection
    {
        return $builds
            ->sortBy(fn (self $build): array => [
                $build->isLegacy() ? 2 : ($build->latestSptVersion === null ? 1 : 0),
                -($build->latestSptVersion->version_major ?? 0),
                -($build->latestSptVersion->version_minor ?? 0),
                -($build->latestSptVersion->version_patch ?? 0),
                $build->id,
            ])
            ->values();
    }

    /**
     * Check if the file check covers any SPT version this range can match.
     */
    public static function canCheckRange(string $constraint): bool
    {
        return VersionMatcher::intersects($constraint, '>='.config()->string('verification.min_spt_version', '4.0.0'));
    }

    /**
     * The version this build belongs to, resolved whatever its publish state.
     *
     * @return BelongsTo<ModVersion, $this>
     */
    public function modVersion(): BelongsTo
    {
        return $this->belongsTo(ModVersion::class)->withoutGlobalScope(PublishedScope::class);
    }

    /**
     * The SPT versions this build covers, including unpublished ones.
     *
     * @return BelongsToMany<SptVersion, $this, ModVersionBuildSptVersion>
     */
    public function sptVersions(): BelongsToMany
    {
        return $this->orderedSptVersions()->withoutGlobalScope(PublishedSptVersionScope::class);
    }

    /**
     * The SPT versions this build covers that the current viewer may see.
     *
     * @return BelongsToMany<SptVersion, $this, ModVersionBuildSptVersion>
     */
    public function visibleSptVersions(): BelongsToMany
    {
        return $this->orderedSptVersions();
    }

    /**
     * The newest SPT version this build covers that the current viewer may see.
     *
     * @return HasOneThrough<SptVersion, ModVersionBuildSptVersion, $this>
     */
    public function latestSptVersion(): HasOneThrough
    {
        return $this->hasOneThrough(SptVersion::class, ModVersionBuildSptVersion::class, 'mod_version_build_id', 'id', 'id', 'spt_version_id')
            ->orderByDesc('spt_versions.version_major')
            ->orderByDesc('spt_versions.version_minor')
            ->orderByDesc('spt_versions.version_patch')
            ->orderByRaw('CASE WHEN spt_versions.version_labels = ? THEN 0 ELSE 1 END', [''])
            ->orderBy('spt_versions.version_labels')
            ->limit(1);
    }

    /**
     * @return MorphMany<VirusTotalLink, $this>
     */
    public function virusTotalLinks(): MorphMany
    {
        return $this->morphMany(VirusTotalLink::class, 'linkable')
            ->orderByRaw("COALESCE(NULLIF(label, ''), url)");
    }

    /**
     * Newest first by id, because sorting on created_at has no matching index and MySQL runs out of sort memory on rows
     * with a large file tree.
     *
     * @return HasMany<VerificationResult, $this>
     */
    public function verificationResults(): HasMany
    {
        return $this->hasMany(VerificationResult::class, 'mod_version_build_id')->latest('id');
    }

    /**
     * @return HasOne<VerificationResult, $this>
     */
    public function latestVerificationResult(): HasOne
    {
        return $this->hasOne(VerificationResult::class, 'mod_version_build_id')
            ->latestOfMany();
    }

    /**
     * @return HasOne<VerificationResult, $this>
     */
    public function latestCompletedVerificationResult(): HasOne
    {
        return $this->hasOne(VerificationResult::class, 'mod_version_build_id')
            ->ofMany(['id' => 'max'], function (Builder $query): void {
                $query->whereIn('status', [VerificationStatus::Passed, VerificationStatus::Failed, VerificationStatus::Error]);
            });
    }

    /**
     * Recompute the denormalized verification status from the latest completed verification result, clearing it when
     * no completed results remain.
     */
    public function refreshVerificationStatus(): void
    {
        $latest = $this->verificationResults()
            ->whereIn('status', [VerificationStatus::Passed, VerificationStatus::Failed, VerificationStatus::Error])
            ->latest('id')
            ->first();

        $this->updateQuietly([
            'verification_status' => $latest?->status,
            'last_verified_at' => $latest?->completed_at,
        ]);
    }

    /**
     * Build the download URL for this build.
     */
    public function downloadUrl(bool $absolute = false): string
    {
        return route('mod.version.build.download', [
            $this->modVersion->mod->id,
            $this->modVersion->mod->slug,
            $this->modVersion->version,
            $this->id,
        ], absolute: $absolute);
    }

    /**
     * Increment the download count of this build and its version together, then refresh the mod total.
     */
    public function incrementDownloads(): void
    {
        DB::transaction(function (): void {
            DB::table('mod_version_builds')->where('id', $this->id)->increment('downloads');
            DB::table('mod_versions')->where('id', $this->mod_version_id)->increment('downloads');
        });

        $this->refresh();

        $this->modVersion->mod->calculateDownloads();
    }

    public function isLegacy(): bool
    {
        return $this->spt_version_constraint === '';
    }

    /**
     * Check if this build can be verified. The mod must have a registered GUID and the SPT range must be able to match
     * the minimum SPT version required for file verification.
     */
    public function isEligibleForVerification(): bool
    {
        return $this->modVersion->modGuid() !== '' && self::canCheckRange($this->spt_version_constraint);
    }

    /**
     * Which SPT folder rules the file is checked against: SPT 4.1 moved the server mod folder.
     */
    public function sptGeneration(): string
    {
        $targets40 = VersionMatcher::intersects($this->spt_version_constraint, '>=4.0.0 <4.1.0');
        $targets41 = VersionMatcher::intersects($this->spt_version_constraint, '>=4.1.0');

        return match (true) {
            $targets40 && $targets41 => 'mixed',
            $targets40 => '4.0',
            $targets41 => '4.1',
            default => 'unknown',
        };
    }

    /**
     * The major version of the newest published SPT version this build covers, falling back to the newest covered
     * version when none is published yet. 0 means a legacy build with no SPT versions.
     */
    public function sptLine(): int
    {
        $version = $this->countedSptVersion();

        return $version instanceof SptVersion ? $version->version_major : 0;
    }

    /**
     * The major and minor of the same SPT version, encoded as in SptLine.
     */
    public function sptMinorLine(): int
    {
        $version = $this->countedSptVersion();

        return $version instanceof SptVersion ? SptLine::encode($version->version_major, $version->version_minor) : SptLine::LEGACY;
    }

    /**
     * Short name for the build, led by the newest SPT version the viewer can see it covering. Eager load
     * latestSptVersion when labelling collections.
     */
    public function label(): string
    {
        if ($this->isLegacy()) {
            return 'Legacy';
        }

        return $this->latestSptVersion->version_formatted ?? 'SPT '.$this->spt_version_constraint;
    }

    /**
     * The lowest and highest SPT versions the viewer can see this build covering, or '' when there are none. Eager load
     * visibleSptVersions when labelling collections.
     */
    public function rangeLabel(): string
    {
        $versions = $this->visibleSptVersions;

        if ($versions->isEmpty()) {
            return '';
        }

        $highest = $versions->first();
        $lowest = $versions->last();

        return $highest->version === $lowest->version
            ? $highest->version
            : $lowest->version.' – '.$highest->version;
    }

    /**
     * PHP-side counterpart of the visible() scope, for loaded models. Eager load latestSptVersion when checking
     * collections.
     */
    public function isVisible(): bool
    {
        return ! $this->disabled && ! $this->isHeld() && ($this->isLegacy() || $this->latestSptVersion !== null);
    }

    public function getTrackingUrl(): string
    {
        return route('mod.show', [$this->modVersion->mod->id, $this->modVersion->mod->slug]);
    }

    public function getTrackingTitle(): string
    {
        return sprintf('%s v%s (%s)', $this->modVersion->mod->name, $this->modVersion->version, $this->label());
    }

    /**
     * @return array<string, mixed>
     */
    public function getTrackingSnapshot(): array
    {
        return [
            'version_name' => sprintf('%s (%s)', $this->modVersion->version, $this->label()),
            'mod_name' => $this->modVersion->mod->name,
            'version_changelog' => $this->modVersion->description,
        ];
    }

    public function getTrackingContext(): string
    {
        return sprintf('Build %s of version %s of %s', $this->label(), $this->modVersion->version, $this->modVersion->mod->name);
    }

    /**
     * The attributes that should be cast to native types.
     *
     * @return array<string, string>
     */
    #[Override]
    protected function casts(): array
    {
        return [
            'content_length' => 'integer',
            'downloads' => 'integer',
            'disabled' => 'boolean',
            'held_at' => 'datetime',
            'discord_notification_sent' => 'boolean',
            'verification_status' => VerificationStatus::class,
            'last_verified_at' => 'datetime',
            'subscribers_notified_at' => 'datetime',
        ];
    }

    /**
     * Get the formatted file size with dynamic units (B, KB, MB, GB, TB).
     *
     * @return Attribute<string|null, never>
     */
    protected function formattedFileSize(): Attribute
    {
        return Attribute::make(
            get: fn (): ?string => $this->content_length !== null
                ? Number::fileSize($this->content_length, precision: 2)
                : null
        );
    }

    /**
     * Query scope for builds a player can see: available, and either legacy or covering a visible SPT version.
     *
     * @param  Builder<ModVersionBuild>  $query
     * @return Builder<ModVersionBuild>
     */
    #[Scope]
    protected function visible(Builder $query): Builder
    {
        return $query->available()
            ->where(function (Builder $query): void {
                $query->where('spt_version_constraint', '')
                    ->orWhereHas('latestSptVersion');
            });
    }

    private function countedSptVersion(): ?SptVersion
    {
        $versions = $this->relationLoaded('sptVersions') ? $this->sptVersions : $this->sptVersions()->get();

        return $versions->first(fn (SptVersion $version): bool => $version->publish_date !== null && $version->publish_date->lte(now()))
            ?? $versions->first();
    }

    /**
     * @return BelongsToMany<SptVersion, $this, ModVersionBuildSptVersion>
     */
    private function orderedSptVersions(): BelongsToMany
    {
        return $this->belongsToMany(SptVersion::class, ModVersionBuildSptVersion::class)
            ->using(ModVersionBuildSptVersion::class)
            ->withTimestamps()
            ->orderByDesc('version_major')
            ->orderByDesc('version_minor')
            ->orderByDesc('version_patch')
            ->orderByRaw('CASE WHEN version_labels = ? THEN 0 ELSE 1 END', [''])
            ->orderBy('version_labels');
    }
}
