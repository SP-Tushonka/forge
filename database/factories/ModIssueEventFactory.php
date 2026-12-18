<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Enums\ModIssueEventType;
use App\Models\ModIssue;
use App\Models\ModIssueEvent;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ModIssueEvent>
 */
final class ModIssueEventFactory extends Factory
{
    public function definition(): array
    {
        return [
            'mod_issue_id' => ModIssue::factory(),
            'user_id' => User::factory(),
            'type' => ModIssueEventType::Locked,
            'from' => null,
            'to' => null,
        ];
    }
}
