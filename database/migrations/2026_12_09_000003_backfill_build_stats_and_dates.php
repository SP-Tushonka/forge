<?php

declare(strict_types=1);

use Carbon\CarbonInterface;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Enumerable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\LazyCollection;

return new class extends Migration
{
    public function up(): void
    {
        DB::table('mod_versions')
            ->whereNull('latest_build_at')
            ->update(['latest_build_at' => DB::raw('created_at')]);

        $lines = $this->lineByVersion();
        $now = now();

        DB::table('mod_version_daily_downloads')
            ->select(['mod_id', 'mod_version_id', 'date', 'downloads'])
            ->orderBy('mod_id')
            ->cursor()
            ->chunkWhile(fn (stdClass $row, int $key, Enumerable $modRows): bool => $row->mod_id === $modRows->last()?->mod_id)
            ->flatMap(fn (LazyCollection $modRows): array => $this->sumByLine($modRows, $lines, $now))
            ->chunk(500)
            ->each(function (LazyCollection $rows): void {
                DB::table('mod_spt_line_daily_downloads')->insertOrIgnore($rows->values()->all());
            });
    }

    public function down(): void
    {
        // Deliberately empty: 000001's down() drops latest_build_at and the SPT line table.
    }

    /**
     * The major of the newest published SPT version each version's build covers, else of the newest covered one.
     * Versions missing from the map are legacy (line 0).
     *
     * @return array<int, int>
     */
    private function lineByVersion(): array
    {
        $covered = DB::table('mod_version_build_spt_version')
            ->join('mod_version_builds', 'mod_version_builds.id', '=', 'mod_version_build_spt_version.mod_version_build_id')
            ->join('spt_versions', 'spt_versions.id', '=', 'mod_version_build_spt_version.spt_version_id')
            ->select('mod_version_builds.mod_version_id')
            ->selectRaw('max(spt_versions.version_major) as line')
            ->groupBy('mod_version_builds.mod_version_id');

        $published = (clone $covered)->where('spt_versions.publish_date', '<=', now());

        $lines = [];

        foreach ([$published, $covered] as $query) {
            foreach ($query->get() as $row) {
                if (is_numeric($row->mod_version_id) && is_numeric($row->line)) {
                    $lines[(int) $row->mod_version_id] ??= (int) $row->line;
                }
            }
        }

        return $lines;
    }

    /**
     * Sums one mod's per-version daily rows into one row per (date, SPT line).
     *
     * @param  iterable<stdClass>  $rows
     * @param  array<int, int>  $lines
     * @return list<array<string, mixed>>
     */
    private function sumByLine(iterable $rows, array $lines, CarbonInterface $now): array
    {
        $sums = [];

        foreach ($rows as $row) {
            $line = is_numeric($row->mod_version_id) ? $lines[(int) $row->mod_version_id] ?? 0 : 0;
            $date = is_string($row->date) ? $row->date : '';
            $key = $date.'|'.$line;

            $sums[$key] ??= [
                'mod_id' => $row->mod_id,
                'date' => $row->date,
                'spt_line' => $line,
                'downloads' => 0,
                'created_at' => $now,
                'updated_at' => $now,
            ];
            $sums[$key]['downloads'] += is_numeric($row->downloads) ? (int) $row->downloads : 0;
        }

        return array_values($sums);
    }
};
