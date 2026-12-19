<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\ModVersion;
use App\Models\ModVersionBuild;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Gives every mod version without a build its first build, copied from the version's own columns, SPT pivot rows,
 * VirusTotal links and verification results. Migration 2026_12_09_000002 runs this class, so its behaviour must not
 * change.
 */
final class ModVersionBuildBackfill
{
    private const string MOD_VERSION = ModVersion::class;

    private const string MOD_VERSION_BUILD = ModVersionBuild::class;

    /**
     * Returns the number of builds created. Every step is guarded, so a re-run only fills what is missing.
     */
    public static function run(): int
    {
        $now = now();

        // A build's created_at is its version's, so the "updated" date and release markers don't treat every
        // pre-existing build as one added on deploy day.
        $created = DB::table('mod_version_builds')->insertUsing(
            [
                'mod_version_id', 'link', 'content_length', 'etag', 'last_modified_header', 'spt_version_constraint',
                'verification_status', 'last_verified_at', 'downloads', 'created_at', 'updated_at',
                'subscribers_notified_at', 'discord_notification_sent',
            ],
            DB::table('mod_versions')
                ->select([
                    'id', 'link', 'content_length', 'etag', 'last_modified_header', 'spt_version_constraint',
                    'verification_status', 'last_verified_at', 'downloads', 'created_at', 'updated_at',
                ])
                ->selectRaw('?, ?', [$now, true])
                ->whereNotExists(fn (Builder $query): Builder => $query->select(DB::raw(1))
                    ->from('mod_version_builds')
                    ->whereColumn('mod_version_builds.mod_version_id', 'mod_versions.id'))
                ->orderBy('id'),
        );

        DB::table('mod_version_build_spt_version')->insertUsing(
            ['mod_version_build_id', 'spt_version_id', 'created_at', 'updated_at'],
            DB::table('mod_version_spt_version')
                ->join('mod_version_builds', 'mod_version_builds.mod_version_id', '=', 'mod_version_spt_version.mod_version_id')
                ->select(['mod_version_builds.id', 'mod_version_spt_version.spt_version_id'])
                ->selectRaw('?, ?', [$now, $now])
                ->whereNotExists(self::siblingBuild(...))
                ->whereNotExists(fn (Builder $query): Builder => $query->select(DB::raw(1))
                    ->from('mod_version_build_spt_version')
                    ->whereColumn('mod_version_build_spt_version.mod_version_build_id', 'mod_version_builds.id')
                    ->whereColumn('mod_version_build_spt_version.spt_version_id', 'mod_version_spt_version.spt_version_id')),
        );

        DB::table('virus_total_links')->insertUsing(
            ['linkable_id', 'url', 'label', 'linkable_type', 'created_at', 'updated_at'],
            DB::table('virus_total_links as version_links')
                ->join('mod_version_builds', 'mod_version_builds.mod_version_id', '=', 'version_links.linkable_id')
                ->select(['mod_version_builds.id', 'version_links.url', 'version_links.label'])
                ->selectRaw('?, ?, ?', [self::MOD_VERSION_BUILD, $now, $now])
                ->where('version_links.linkable_type', self::MOD_VERSION)
                ->whereNotExists(self::siblingBuild(...))
                ->whereNotExists(fn (Builder $query): Builder => $query->select(DB::raw(1))
                    ->from('virus_total_links as build_links')
                    ->where('build_links.linkable_type', self::MOD_VERSION_BUILD)
                    ->whereColumn('build_links.linkable_id', 'mod_version_builds.id')
                    ->whereColumn('build_links.url', 'version_links.url')),
        );

        DB::table('verification_results')
            ->whereNull('mod_version_build_id')
            ->where('verifiable_type', self::MOD_VERSION)
            ->update([
                'mod_version_build_id' => DB::table('mod_version_builds')
                    ->selectRaw('min(mod_version_builds.id)')
                    ->whereColumn('mod_version_builds.mod_version_id', 'verification_results.verifiable_id')
                    ->where('mod_version_builds.disabled', false),
            ]);

        return $created;
    }

    /**
     * The version-level SPT rows and VirusTotal links describe a build only while it is the version's sole build, so
     * versions that already have several builds are left alone.
     */
    private static function siblingBuild(Builder $query): void
    {
        $query->select(DB::raw(1))
            ->from('mod_version_builds as sibling_builds')
            ->whereColumn('sibling_builds.mod_version_id', 'mod_version_builds.mod_version_id')
            ->whereColumn('sibling_builds.id', '!=', 'mod_version_builds.id');
    }
}
