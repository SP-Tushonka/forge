<?php

declare(strict_types=1);

namespace App\Services\Verification;

use App\Enums\VerificationCheckStatus;
use App\Enums\VerificationCheckType;
use App\Exceptions\VerificationInterruptedException;
use App\Services\VirusTotalService;
use App\Support\DataTransferObjects\VerificationCheck;

/**
 * Compares a file with the VirusTotal scans its author linked. The links have to cover the archive itself, or every file
 * in it that can run code.
 */
final readonly class VirusTotalMatchService
{
    /**
     * The largest file VirusTotal scans.
     */
    private const int MAX_SCANNABLE_SIZE = 650 * 1024 * 1024;

    private const int MAX_NAMED_FILES = 10;

    private const string NO_MATCH = 'None of the links is a scan of this file. Scan the archive your download link serves, or link a scan of every DLL and EXE in it.';

    public function __construct(private VirusTotalService $virusTotalService) {}

    /**
     * @param  list<string>  $linkedScans
     * @param  array<string, mixed>  $archive  what the container reported about the archive, which is untrusted
     * @param  bool  $othersPassed  VirusTotal is only asked about a file that passes everything else
     */
    public function check(array $linkedScans, string $archiveSha256, int $archiveSize, array $archive, bool $othersPassed): VerificationCheck
    {
        $asksVirusTotal = $othersPassed && $this->virusTotalService->isConfigured();

        if (! in_array($archiveSha256, $linkedScans, true)) {
            return $this->checkFiles($linkedScans, $archiveSize, $archive, $asksVirusTotal);
        }

        if (! $asksVirusTotal || $this->virusTotalService->hasScan($archiveSha256)) {
            return $this->outcome(VerificationCheckStatus::Passed);
        }

        // VirusTotal can't scan every archive, so links to the files in it still count.
        $files = $this->checkFiles($linkedScans, $archiveSize, $archive, $asksVirusTotal);

        return $files->failed()
            ? $this->outcome(VerificationCheckStatus::Failed, 'The link matches the archive, but VirusTotal has no scan of it. Scan it there, then resubmit the verification.')
            : $files;
    }

    /**
     * The outcome for a file that isn't waiting to go public.
     */
    public function skipped(): VerificationCheck
    {
        return $this->outcome(VerificationCheckStatus::Skipped, 'Only new or changed uploads are compared with their VirusTotal links, before they go public.');
    }

    /**
     * @param  list<string>  $linkedScans
     * @param  array<string, mixed>  $archive
     */
    private function checkFiles(array $linkedScans, int $archiveSize, array $archive, bool $asksVirusTotal): VerificationCheck
    {
        $reported = $archive['runnable_files'] ?? null;

        throw_unless(is_array($reported), VerificationInterruptedException::class, 'The verification image is too old to compare VirusTotal links');

        if (($archive['runnable_files_truncated'] ?? false) !== false) {
            return $this->outcome(VerificationCheckStatus::Failed, 'The archive has too many files to check one by one. Link a scan of the archive itself.');
        }

        if ($reported === [] && $archiveSize > self::MAX_SCANNABLE_SIZE) {
            return $this->outcome(VerificationCheckStatus::Skipped, "VirusTotal can't scan files over 650 MB, and nothing in this archive can run code.");
        }

        $files = $this->pathsByHash($reported);
        $unlinked = array_diff_key($files, array_flip($linkedScans));

        if (count($unlinked) === count($files)) {
            return $this->outcome(VerificationCheckStatus::Failed, self::NO_MATCH);
        }

        if ($unlinked !== []) {
            return $this->outcome(VerificationCheckStatus::Failed, 'No matching link for: '.$this->names($unlinked));
        }

        $unscanned = $asksVirusTotal
            ? array_filter($files, fn (string $sha256): bool => ! $this->virusTotalService->hasScan($sha256), ARRAY_FILTER_USE_KEY)
            : [];

        return $unscanned === []
            ? $this->outcome(VerificationCheckStatus::Passed)
            : $this->outcome(VerificationCheckStatus::Failed, 'VirusTotal has no scan of: '.$this->names($unscanned).'. Scan the missing files there, then resubmit the verification.');
    }

    /**
     * Keyed by hash, so a file that is in the archive twice needs one link. A malformed entry keeps a key that no link
     * can match.
     *
     * @param  array<mixed>  $reported
     * @return array<string, string>
     */
    private function pathsByHash(array $reported): array
    {
        $paths = [];

        foreach ($reported as $index => $file) {
            $sha256 = is_array($file) ? ($file['sha256'] ?? null) : null;
            $path = is_array($file) ? ($file['path'] ?? null) : null;

            $key = is_string($sha256) && preg_match('/^[0-9a-f]{64}$/D', $sha256) === 1 ? $sha256 : 'malformed-'.$index;
            $paths[$key] = is_string($path) ? $path : 'unknown file';
        }

        return $paths;
    }

    /**
     * @param  array<string, string>  $paths
     */
    private function names(array $paths): string
    {
        $named = implode(', ', array_slice($paths, 0, self::MAX_NAMED_FILES));
        $more = count($paths) - self::MAX_NAMED_FILES;

        return $more > 0 ? $named.' and '.$more.' more' : $named;
    }

    private function outcome(VerificationCheckStatus $status, ?string $message = null): VerificationCheck
    {
        return new VerificationCheck(
            name: VerificationCheckType::VirusTotalMatch->value,
            status: $status,
            reportOnly: false,
            message: $message,
        );
    }
}
