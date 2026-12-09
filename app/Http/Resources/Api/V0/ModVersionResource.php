<?php

declare(strict_types=1);

namespace App\Http\Resources\Api\V0;

use App\Http\Resources\Api\V0\Collections\ModDependencyResolvedCollection;
use App\Models\ModVersion;
use App\Models\ModVersionBuild;
use App\Models\SptVersion;
use App\Support\Api\V0\QueryBuilder\AbstractQueryBuilder;
use App\Support\Api\V0\QueryBuilder\ModVersionQueryBuilder;
use App\Support\VersionMatcher;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Override;

/**
 * @mixin ModVersion
 *
 * @property ModVersion $resource
 */
final class ModVersionResource extends JsonResource
{
    /**
     * The fields requested in the request.
     *
     * @var array<int, string>
     */
    private array $requestedFields = [];

    /**
     * Whether to show all fields.
     */
    private bool $showAllFields = true;

    /**
     * The query builder that hydrated the version, whose field contract bounds this response.
     *
     * @var class-string<AbstractQueryBuilder<ModVersion>>
     */
    private string $queryBuilder = ModVersionQueryBuilder::class;

    /**
     * Set the query builder that hydrated the version. Fields outside that builder's contract are omitted from the
     * response.
     *
     * @param  class-string<AbstractQueryBuilder<ModVersion>>  $queryBuilder
     */
    public function hydratedBy(string $queryBuilder): self
    {
        $this->queryBuilder = $queryBuilder;

        return $this;
    }

    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    #[Override]
    public function toArray(Request $request): array
    {
        // Use field filtering
        $this->requestedFields = $request->string('fields', '')
            ->explode(',')
            ->map(fn (string $field): string => mb_trim($field))
            ->filter()
            ->all();

        $this->showAllFields = $this->requestedFields === [];

        $data = [];

        if ($this->shouldInclude('id')) {
            $data['id'] = $this->resource->id;
        }

        if ($this->shouldInclude('hub_id')) {
            $data['hub_id'] = $this->resource->hub_id;
        }

        if ($this->shouldInclude('version')) {
            $data['version'] = $this->resource->version;
        }

        if ($this->shouldInclude('description')) {
            $data['description'] = $request->routeIs('api.v0.mod.versions')
                ? $this->resource->description_html
                : $this->resource->description;
        }

        $matchingBuild = $this->matchingBuild($request);
        $standInBuild = $this->standInBuild();
        $sizedBuild = $matchingBuild ?? $standInBuild;

        if ($this->shouldInclude('link')) {
            $data['link'] = $matchingBuild instanceof ModVersionBuild
                ? $matchingBuild->downloadUrl(absolute: true)
                : $this->resource->downloadUrl(absolute: true);
        }

        if ($this->shouldInclude('content_length')) {
            $data['content_length'] = $sizedBuild instanceof ModVersionBuild
                ? $sizedBuild->content_length
                : $this->resource->content_length;
        }

        if ($this->shouldInclude('spt_version_constraint')) {
            $data['spt_version_constraint'] = $this->resource->spt_version_constraint;
        }

        if ($this->shouldInclude('downloads')) {
            $data['downloads'] = $this->resource->downloads;
        }

        if ($this->shouldInclude('fika_compatibility')) {
            $data['fika_compatibility'] = $this->resource->fika_compatibility->value;
        }

        if ($this->shouldInclude('published_at')) {
            $data['published_at'] = $this->resource->published_at?->toISOString();
        }

        if ($this->shouldInclude('created_at')) {
            $data['created_at'] = $this->resource->created_at?->toISOString();
        }

        if ($this->shouldInclude('updated_at')) {
            $data['updated_at'] = $this->resource->updated_at?->toISOString();
        }

        $data['dependencies'] = new ModDependencyResolvedCollection(
            $this->whenLoaded('dependenciesResolved')
        );

        $data['builds'] = $this->whenLoaded('visibleBuilds', fn (): array => $this->resource->visibleBuilds
            ->map(fn (ModVersionBuild $build): array => [
                'id' => $build->id,
                'link' => $this->withParent($build)->downloadUrl(absolute: true),
                'content_length' => $build->content_length,
                'spt_version_constraint' => $build->spt_version_constraint,
                'verification_status' => $build->verification_status?->value,
            ])
            ->values()
            ->all());

        $data['virus_total_links'] = VirusTotalLinkResource::collection(
            $this->whenLoaded('virusTotalLinks', fn (Collection $links): Collection => $standInBuild instanceof ModVersionBuild && $standInBuild->relationLoaded('virusTotalLinks')
                ? $standInBuild->virusTotalLinks
                : $links)
        );

        return $data;
    }

    /**
     * The viewer's first visible build when the default build is hidden from them (e.g. it covers only unreleased SPT
     * versions), as the three-segment URL serves. Null otherwise, leaving the version's mirror of the default build.
     */
    private function standInBuild(): ?ModVersionBuild
    {
        if (! $this->resource->relationLoaded('visibleBuilds') || ! $this->resource->relationLoaded('defaultBuild')) {
            return null;
        }

        $first = $this->resource->visibleBuilds->first();

        return $first !== null && $first->id !== $this->resource->defaultBuild?->id ? $first : null;
    }

    /**
     * The build covering the newest SPT version that satisfies the spt_version filter, if any.
     */
    private function matchingBuild(Request $request): ?ModVersionBuild
    {
        $filter = $request->input('filter.spt_version');

        if (! is_string($filter) || $filter === '' || ! $this->resource->relationLoaded('visibleBuilds')) {
            return null;
        }

        $attribute = 'matching_spt_versions:'.$filter;

        if (! $request->attributes->has($attribute)) {
            $request->attributes->set($attribute, VersionMatcher::satisfiedBy(SptVersion::allValidVersions(), $filter));
        }

        /** @var array<int, string> $matching */
        $matching = $request->attributes->get($attribute);

        $build = $this->resource->buildForSptVersions($matching);

        return $build instanceof ModVersionBuild ? $this->withParent($build) : null;
    }

    /**
     * Hand the build its already-loaded parent so building the download URL does not lazy load it.
     */
    private function withParent(ModVersionBuild $build): ModVersionBuild
    {
        $build->setRelation('modVersion', $this->resource);

        return $build;
    }

    /**
     * Check if a field should be included in the response. Required fields are always included; every other field must
     * be exposed by the hydrating query builder and either requested or covered by an unfiltered request.
     *
     * @param  string  $field  The field name to check
     * @return bool Whether the field should be included
     */
    private function shouldInclude(string $field): bool
    {
        $queryBuilder = $this->queryBuilder;

        if (in_array($field, $queryBuilder::getRequiredFields(), true)) {
            return true;
        }

        if (! in_array($field, $queryBuilder::getAllAllowedFields(), true)) {
            return false;
        }

        return $this->showAllFields || in_array($field, $this->requestedFields, true);
    }
}
