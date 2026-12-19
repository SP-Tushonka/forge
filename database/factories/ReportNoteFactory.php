<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Enums\ReportNoteKind;
use App\Models\Report;
use App\Models\ReportNote;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ReportNote>
 */
final class ReportNoteFactory extends Factory
{
    public function definition(): array
    {
        return [
            'report_id' => Report::factory(),
            'user_id' => User::factory(),
            'kind' => ReportNoteKind::UPDATE,
            'body' => fake()->sentence(),
        ];
    }
}
