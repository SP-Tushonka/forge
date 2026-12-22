<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Enums\VerificationStatus;
use App\Enums\VerificationTrigger;
use App\Models\AddonVersion;
use App\Models\ModVersion;
use App\Models\ModVersionBuild;
use App\Models\VerificationResult;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<VerificationResult>
 */
final class VerificationResultFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'verifiable_type' => fake()->randomElement([ModVersion::class, AddonVersion::class]),
            'verifiable_id' => function (array $attributes) {
                /** @var class-string<ModVersion>|class-string<AddonVersion> $modelClass */
                $modelClass = $attributes['verifiable_type'];

                return $modelClass::factory();
            },
            'mod_version_build_id' => fn (array $attributes): ?int => $attributes['verifiable_type'] === ModVersion::class
                ? ModVersionBuild::query()
                    ->where('mod_version_id', $attributes['verifiable_id'])
                    ->where('disabled', false)
                    ->orderBy('id')
                    ->first()
                    ?->id
                : null,
            'status' => VerificationStatus::Pending,
            'trigger' => VerificationTrigger::Manual,
            'download_url' => fake()->url().'/'.fake()->slug().'.zip',
        ];
    }

    /**
     * Configure the factory for a specific build of a ModVersion.
     */
    public function forBuild(ModVersionBuild $build): static
    {
        return $this->state([
            'verifiable_type' => ModVersion::class,
            'verifiable_id' => $build->mod_version_id,
            'mod_version_build_id' => $build->id,
            'download_url' => $build->link,
        ]);
    }

    /**
     * Configure the factory for a ModVersion.
     */
    public function forModVersion(ModVersion $modVersion): static
    {
        return $this->state([
            'verifiable_type' => ModVersion::class,
            'verifiable_id' => $modVersion->id,
            'download_url' => $modVersion->link,
        ]);
    }

    /**
     * Configure the factory for an AddonVersion.
     */
    public function forAddonVersion(AddonVersion $addonVersion): static
    {
        return $this->state([
            'verifiable_type' => AddonVersion::class,
            'verifiable_id' => $addonVersion->id,
            'download_url' => $addonVersion->link,
        ]);
    }

    /**
     * Set the verification as passed.
     */
    public function passed(): static
    {
        return $this->state([
            'status' => VerificationStatus::Passed,
            'download_ok' => true,
            'downloaded_size' => fake()->numberBetween(1024, 50 * 1024 * 1024),
            'downloaded_sha256' => fake()->sha256(),
            'archive_ok' => true,
            'file_tree' => ['package.json', 'src/mod.ts', 'README.md'],
            'started_at' => now()->subMinutes(2),
            'completed_at' => now()->subMinute(),
        ]);
    }

    /**
     * Record a file tree larger than MySQL's default 256 KB sort buffer.
     */
    public function oversizedFileTree(): static
    {
        return $this->state([
            'file_tree' => array_map(
                fn (int $number): string => sprintf('user/mods/example/assets/textures/texture_%05d.png', $number),
                range(1, 6000),
            ),
        ]);
    }

    /**
     * Attach a set of checks and a check-suite version to the result.
     *
     * @param  list<array{name: string, status: string, report_only: bool, message: string|null, data: array<string, mixed>}>|null  $checks
     */
    public function withChecks(?array $checks = null, string $version = '1'): static
    {
        return $this->state([
            'checks' => $checks ?? [
                ['name' => 'archive_extraction', 'status' => 'passed', 'report_only' => false, 'message' => null, 'data' => []],
            ],
            'checks_version' => $version,
        ]);
    }

    /**
     * Set the verification as running.
     */
    public function running(): static
    {
        return $this->state([
            'status' => VerificationStatus::Running,
            'started_at' => now()->subMinute(),
        ]);
    }

    /**
     * Set the verification as failed.
     */
    public function failed(string $reason = 'Download returned HTTP 404'): static
    {
        return $this->state([
            'status' => VerificationStatus::Failed,
            'download_ok' => false,
            'failure_reason' => $reason,
            'started_at' => now()->subMinutes(2),
            'completed_at' => now()->subMinute(),
        ]);
    }

    /**
     * Set the verification as errored.
     */
    public function errored(string $reason = 'Unexpected error during verification'): static
    {
        return $this->state([
            'status' => VerificationStatus::Error,
            'failure_reason' => $reason,
            'started_at' => now()->subMinutes(2),
            'completed_at' => now()->subMinute(),
        ]);
    }
}
