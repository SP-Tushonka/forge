<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\ReportNoteKind;
use Carbon\CarbonImmutable;
use Database\Factories\ReportNoteFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Override;

/**
 * A staff-only entry on a report's timeline: an update, a close or a reopen.
 *
 * @property int $id
 * @property int $report_id
 * @property int|null $user_id
 * @property ReportNoteKind $kind
 * @property string|null $body
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property Report $report
 * @property User|null $user
 */
final class ReportNote extends Model
{
    /** @use HasFactory<ReportNoteFactory> */
    use HasFactory;

    /**
     * Get the report this entry belongs to.
     *
     * @return BelongsTo<Report, $this>
     */
    public function report(): BelongsTo
    {
        return $this->belongsTo(Report::class);
    }

    /**
     * Get the staff member who wrote this entry.
     *
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * @return array<string, string>
     */
    #[Override]
    protected function casts(): array
    {
        return [
            'kind' => ReportNoteKind::class,
        ];
    }
}
