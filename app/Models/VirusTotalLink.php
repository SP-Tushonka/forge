<?php

declare(strict_types=1);

namespace App\Models;

use Carbon\CarbonImmutable;
use Database\Factories\VirusTotalLinkFactory;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Override;

/**
 * @property int $id
 * @property string $linkable_type
 * @property int $linkable_id
 * @property string $url
 * @property string|null $label
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 * @property-read Model $linkable
 */
#[Table(name: 'virus_total_links')]
final class VirusTotalLink extends Model
{
    /** @use HasFactory<VirusTotalLinkFactory> */
    use HasFactory;

    /**
     * The SHA-256 hash of the file a link is the scan of, or null when the link doesn't name one.
     */
    public static function sha256FromUrl(string $url): ?string
    {
        return preg_match('~^https://www\.virustotal\.com/gui/file/([0-9a-f]{64})(?:[/?#]|$)~i', $url, $matches) === 1
            ? mb_strtolower($matches[1])
            : null;
    }

    /**
     * The hashes of the files these links are scans of. Sorted, so two lists can be compared.
     *
     * @param  array<string>  $urls
     * @return list<string>
     */
    public static function scansIn(array $urls): array
    {
        $scans = array_unique(array_filter(array_map(self::sha256FromUrl(...), $urls)));
        sort($scans);

        return $scans;
    }

    /**
     * The polymorphic relationship to the parent model (ModVersion or AddonVersion).
     *
     * @return MorphTo<Model, $this>
     */
    public function linkable(): MorphTo
    {
        return $this->morphTo();
    }

    /**
     * The attributes that should be cast to native types.
     *
     * @return array<string, string>
     */
    #[Override]
    protected function casts(): array
    {
        return [
            'linkable_id' => 'integer',
            'created_at' => 'datetime',
            'updated_at' => 'datetime',
        ];
    }
}
