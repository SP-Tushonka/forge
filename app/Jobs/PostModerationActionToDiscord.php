<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Contracts\Trackable;
use App\Enums\ReportNoteKind;
use App\Enums\TrackingEventType;
use App\Models\AddonVersion;
use App\Models\ModList;
use App\Models\Report;
use App\Models\ReportNote;
use App\Models\TrackingEvent;
use App\Models\User;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Attributes\Backoff;
use Illuminate\Queue\Attributes\Tries;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Announces a moderation action in the private staff Discord channel. Spatie's DiscordAlert is not used because it
 * ignores Discord's response, so rate-limited or failed messages would be lost silently.
 */
#[Tries(5)]
#[Backoff([5, 30, 60, 120])]
final class PostModerationActionToDiscord implements ShouldQueue
{
    use Queueable;

    /**
     * @param  array<string, mixed>  $payload
     */
    public function __construct(public array $payload) {}

    /**
     * Build the message while the request still holds the target: deleted content is gone by the time a worker runs.
     * Email and IP addresses are never copied in, because Discord is a third party.
     */
    public static function forEvent(TrackingEvent $event, ?Model $trackable): self
    {
        $type = TrackingEventType::from((string) $event->event_name);

        $fields = array_values(array_filter([
            self::field('Target', self::target($trackable, linked: ! str_ends_with($type->value, '_delete'))),
            self::field('User', self::affectedUser($event)),
            self::field('Moderator', self::escape($event->user->name ?? 'System')),
            self::field('Reason', $event->reason),
        ]));

        return new self([
            'username' => 'ForgeBot',
            'allowed_mentions' => ['parse' => []],
            'embeds' => [[
                'title' => $type->getName(),
                'description' => sprintf('[Moderation log](%s)', route('moderation-actions')),
                'color' => match ($type->getColor()) {
                    'red' => 0xE74C3C,
                    'green' => 0x2ECC71,
                    'blue' => 0x3498DB,
                    'yellow', 'amber' => 0xF1C40F,
                    default => 0x95A5A6,
                },
                'fields' => $fields,
                'timestamp' => ($event->created_at ?? now())->toIso8601String(),
            ]],
        ]);
    }

    /**
     * Announce a resolved or dismissed report. Built in the request for the same reason as forEvent: the resolving
     * action may have deleted the reported content.
     */
    public static function forReportClosure(Report $report, ReportNote $note): self
    {
        /** @var Model|null $reportable */
        $reportable = $report->reportable;

        $fields = array_values(array_filter([
            self::field('Target', self::target($reportable, linked: true)),
            self::field('Report reason', $report->reason->label()),
            self::field('Moderator', self::escape($note->user->name ?? 'System')),
            self::field('Note', $note->body),
        ]));

        return new self([
            'username' => 'ForgeBot',
            'allowed_mentions' => ['parse' => []],
            'embeds' => [[
                'title' => sprintf('Report #%d %s', $report->id, $note->kind->value),
                'description' => sprintf('[Report Centre](%s)', route('report-centre')),
                'color' => $note->kind === ReportNoteKind::RESOLVED ? 0x2ECC71 : 0x95A5A6,
                'fields' => $fields,
                'timestamp' => ($note->created_at ?? now())->toIso8601String(),
            ]],
        ]);
    }

    public function handle(): void
    {
        $webhook = config('discord-alerts.webhook_urls.moderation');

        if (! is_string($webhook) || $webhook === '') {
            return;
        }

        $response = Http::post($webhook, $this->payload);

        if ($response->status() === 429) {
            $retryAfter = $response->json('retry_after');

            $this->release((int) ceil(is_numeric($retryAfter) ? (float) $retryAfter : 1.0));

            return;
        }

        $response->throw();
    }

    public function failed(?Throwable $exception): void
    {
        Log::error('Failed to post moderation action to Discord', [
            'title' => data_get($this->payload, 'embeds.0.title'),
            'error' => $exception?->getMessage(),
        ]);
    }

    /**
     * @return array{name: string, value: string, inline: false}|null
     */
    private static function field(string $name, ?string $value): ?array
    {
        // Discord rejects the whole message when a field value is blank.
        $value = mb_trim($value ?? '');

        return $value === '' ? null : ['name' => $name, 'value' => $value, 'inline' => false];
    }

    /**
     * Member-chosen names must show as plain text, never as a masked link into the staff channel.
     */
    private static function escape(string $text): string
    {
        return addcslashes($text, '\\[]()*_~`|>');
    }

    private static function target(?Model $trackable, bool $linked): ?string
    {
        [$title, $url] = match (true) {
            $trackable instanceof Trackable => [$trackable->getTrackingTitle(), $trackable->getTrackingUrl()],
            $trackable instanceof AddonVersion => [
                sprintf('%s v%s', $trackable->addon->name, $trackable->version),
                $trackable->addon->getTrackingUrl(),
            ],
            $trackable instanceof ModList => [$trackable->title, null],
            default => [null, null],
        };

        if ($title === null) {
            return null;
        }

        if ($url === null || ! $linked) {
            return self::escape($title);
        }

        return sprintf('[%s](%s)', self::escape($title), $url);
    }

    /**
     * The member an issue ban or IP ban is about; neither has them as the tracked model.
     */
    private static function affectedUser(TrackingEvent $event): ?string
    {
        $userId = $event->event_data['banned_user_id'] ?? $event->event_data['user_id'] ?? null;
        $user = is_numeric($userId) ? User::query()->find((int) $userId) : null;

        return $user === null ? null : sprintf('[%s](%s)', self::escape($user->name), $user->profile_url);
    }
}
