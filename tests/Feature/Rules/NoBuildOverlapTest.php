<?php

declare(strict_types=1);

use App\Models\ModVersion;
use App\Models\ModVersionBuild;
use App\Models\SptVersion;
use App\Rules\NoBuildOverlap;
use Illuminate\Support\Facades\Queue;

beforeEach(function (): void {
    Queue::fake();

    $this->version = ModVersion::factory()->create(['spt_version_constraint' => '~4.1.0']);
    $this->existing = $this->version->builds()->firstOrFail();
    $this->existing->update(['spt_version_constraint' => '>=4.1.0 <=4.1.2']);

    foreach (['4.1.0', '4.1.1', '4.1.2'] as $number) {
        $this->existing->sptVersions()->attach(SptVersion::factory()->create(['version' => $number]));
    }
});

function overlapError(NoBuildOverlap $rule, string $value): ?string
{
    $error = null;
    $rule->validate('spt_version_constraint', $value, function (string $message) use (&$error): void {
        $error = $message;
    });

    return $error;
}

it('rejects ranges that share an existing SPT version', function (): void {
    expect(overlapError(new NoBuildOverlap($this->version), '~4.1.2'))
        ->toBe('Overlaps with the SPT 4.1.2 build (4.1.0 – 4.1.2).');
});

it('rejects ranges that only overlap on SPT versions that do not exist yet', function (): void {
    $other = ModVersion::factory()->create();
    $build = $other->builds()->firstOrFail();
    $build->update(['spt_version_constraint' => '~4.0.0']);
    $build->sptVersions()->attach(SptVersion::factory()->create(['version' => '4.0.1']));

    expect(overlapError(new NoBuildOverlap($other), '>=4.0.5'))
        ->toBe('Overlaps with the SPT 4.0.1 build (~4.0.0).');
});

it('accepts disjoint ranges', function (): void {
    expect(overlapError(new NoBuildOverlap($this->version), '~4.2.0'))->toBeNull();
});

it('ignores the build being edited', function (): void {
    expect(overlapError(new NoBuildOverlap($this->version, $this->existing->id), '~4.1.2'))->toBeNull();
});

it('counts disabled builds as taken', function (): void {
    $this->existing->update(['disabled' => true]);

    expect(overlapError(new NoBuildOverlap($this->version), '~4.1.2'))->toStartWith('Overlaps with the');
});

it('does not compare against builds of other versions', function (): void {
    ModVersionBuild::factory()->for(ModVersion::factory(), 'modVersion')->create(['spt_version_constraint' => '~4.2.0']);

    expect(overlapError(new NoBuildOverlap($this->version), '~4.2.0'))->toBeNull();
});
