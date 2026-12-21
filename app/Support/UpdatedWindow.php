<?php

declare(strict_types=1);

namespace App\Support;

use Carbon\CarbonImmutable;

/**
 * The time window a mod's latest update must fall in on the mod listing: a preset counting back from now, or whole
 * days (From and To) in the viewer's timezone.
 */
final readonly class UpdatedWindow
{
    private function __construct(
        public ?string $preset,
        public ?CarbonImmutable $from,
        public ?CarbonImmutable $to,
    ) {}

    /**
     * Read the window from raw request input. Null means All time.
     */
    public static function resolve(mixed $preset, mixed $from, mixed $to, string $timezone): ?self
    {
        if (is_string($preset) && array_key_exists($preset, self::presetLabels())) {
            return new self($preset, null, null);
        }

        $fromDay = self::parseDay($from, $timezone);
        $toDay = self::parseDay($to, $timezone);

        if (! $fromDay instanceof CarbonImmutable && ! $toDay instanceof CarbonImmutable) {
            return null;
        }

        if ($fromDay instanceof CarbonImmutable && $toDay instanceof CarbonImmutable && $fromDay->greaterThan($toDay)) {
            [$fromDay, $toDay] = [$toDay, $fromDay];
        }

        return new self(null, $fromDay, $toDay);
    }

    /**
     * Menu labels for the preset keys, in menu order.
     *
     * @return array<string, string>
     */
    public static function presetLabels(): array
    {
        return [
            '24h' => __('24 hours'),
            '7d' => __('7 days'),
            '14d' => __('14 days'),
            '30d' => __('30 days'),
            '1y' => __('1 year'),
        ];
    }

    /**
     * Inclusive lower bound in UTC.
     */
    public function start(): ?CarbonImmutable
    {
        if ($this->preset === null) {
            return $this->from?->utc();
        }

        $now = now()->toImmutable()->utc();

        return match ($this->preset) {
            '24h' => $now->subHours(24),
            '7d' => $now->subDays(7),
            '14d' => $now->subDays(14),
            '30d' => $now->subDays(30),
            default => $now->subYear(),
        };
    }

    /**
     * Exclusive upper bound in UTC: the local midnight after the To day, which is not always 24 hours later.
     */
    public function end(): ?CarbonImmutable
    {
        return $this->to?->addDay()->utc();
    }

    public function label(): string
    {
        if ($this->preset !== null) {
            return match ($this->preset) {
                '24h' => __('Updated: last 24 hours'),
                '7d' => __('Updated: last 7 days'),
                '14d' => __('Updated: last 14 days'),
                '30d' => __('Updated: last 30 days'),
                default => __('Updated: last year'),
            };
        }

        $from = $this->from?->format('j M Y');
        $to = $this->to?->format('j M Y');

        return match (true) {
            $to === null => __('Updated: since :date', ['date' => $from]),
            $from === null => __('Updated: until :date', ['date' => $to]),
            $from === $to => __('Updated: :date', ['date' => $from]),
            default => __('Updated: :from to :to', ['from' => $from, 'to' => $to]),
        };
    }

    /**
     * The window as the dropdown trigger names it.
     */
    public function shortLabel(): string
    {
        return $this->preset === null ? __('Custom range') : self::presetLabels()[$this->preset];
    }

    private static function parseDay(mixed $value, string $timezone): ?CarbonImmutable
    {
        if (! is_string($value) || preg_match('/^\d{4}-\d{2}-\d{2}\z/', $value) !== 1) {
            return null;
        }

        $day = CarbonImmutable::createFromFormat('!Y-m-d', $value, $timezone);

        // The day after a To date in year 9999 falls in year 10000, which MySQL cannot compare against.
        return $day?->format('Y-m-d') === $value && $day->year < 9999 ? $day : null;
    }
}
