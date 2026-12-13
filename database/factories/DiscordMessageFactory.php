<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\DiscordAuthor;
use App\Models\DiscordMessage;
use App\Models\DiscordThread;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<DiscordMessage>
 */
final class DiscordMessageFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $content = fake()->sentence();

        return [
            'id' => fake()->unique()->numberBetween(1_100_000_000_000_000_000, 1_400_000_000_000_000_000),
            'thread_id' => DiscordThread::factory(),
            'author_id' => DiscordAuthor::factory(),
            'type' => 0,
            'content' => $content,
            'mentions' => null,
            'attachments' => null,
            'embeds' => null,
            'reactions' => null,
            'reply_to_id' => null,
            'edited_at' => null,
            'created_at' => now(),
            'content_hash' => hash('sha256', $content),
            'version' => 1,
        ];
    }
}
