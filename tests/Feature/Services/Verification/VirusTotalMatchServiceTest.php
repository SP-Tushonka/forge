<?php

declare(strict_types=1);

use App\Enums\VerificationCheckStatus;
use App\Exceptions\VerificationInterruptedException;
use App\Services\Verification\VirusTotalMatchService;
use App\Support\DataTransferObjects\VerificationCheck;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

/**
 * Compare the linked hashes with an archive whose own hash is 64 zeros.
 *
 * @param  list<string>  $linked
 * @param  array<string, string>  $files  the hash of each file that can run code, by path
 */
function matchScans(array $linked, array $files = [], int $size = 1000, bool $truncated = false, bool $othersPassed = true): VerificationCheck
{
    $reported = array_map(
        fn (string $path, string $sha256): array => ['path' => $path, 'sha256' => $sha256],
        array_keys($files),
        $files,
    );

    return resolve(VirusTotalMatchService::class)->check(
        $linked,
        str_repeat('0', 64),
        $size,
        ['runnable_files' => $reported, 'runnable_files_truncated' => $truncated],
        $othersPassed,
    );
}

it('passes when a link is the scan of the archive', function (): void {
    $check = resolve(VirusTotalMatchService::class)->check([str_repeat('0', 64)], str_repeat('0', 64), 1000, [], true);

    expect($check)
        ->name->toBe('virustotal_match')
        ->status->toBe(VerificationCheckStatus::Passed)
        ->reportOnly->toBeFalse();
});

it('passes when every file that can run code has a link', function (): void {
    $check = matchScans(
        [str_repeat('a', 64), str_repeat('b', 64), str_repeat('f', 64)],
        ['client/mod.dll' => str_repeat('a', 64), 'copy/mod.dll' => str_repeat('a', 64), 'server/tool.exe' => str_repeat('b', 64)],
    );

    expect($check->status)->toBe(VerificationCheckStatus::Passed);
});

it('names the files without a link', function (): void {
    $files = ['linked.dll' => str_repeat('a', 64)];

    foreach (range(1, 12) as $number) {
        $files[sprintf('mod%d.dll', $number)] = hash('sha256', (string) $number);
    }

    expect(matchScans([str_repeat('a', 64)], $files))
        ->status->toBe(VerificationCheckStatus::Failed)
        ->message->toBe('No matching link for: mod1.dll, mod2.dll, mod3.dll, mod4.dll, mod5.dll, mod6.dll, mod7.dll, mod8.dll, mod9.dll, mod10.dll and 2 more');
});

it('fails when no link matches', function (array $linked, array $files): void {
    expect(matchScans($linked, $files))
        ->status->toBe(VerificationCheckStatus::Failed)
        ->message->toBe('None of the links is a scan of this file. Scan the archive your download link serves, or link a scan of every DLL and EXE in it.');
})->with([
    'another file' => [[str_repeat('b', 64)], ['mod.dll' => str_repeat('a', 64)]],
    'no file scan linked' => [[], ['mod.dll' => str_repeat('a', 64)]],
    'nothing in the archive can run code' => [[str_repeat('b', 64)], []],
]);

it('counts a malformed entry as a file without a link', function (): void {
    $check = resolve(VirusTotalMatchService::class)->check([str_repeat('a', 64)], str_repeat('0', 64), 1000, ['runnable_files' => [
        ['path' => 'mod.dll', 'sha256' => str_repeat('a', 64)],
        ['path' => 'odd.dll', 'sha256' => null],
        'odd',
    ]], true);

    expect($check)
        ->status->toBe(VerificationCheckStatus::Failed)
        ->message->toBe('No matching link for: odd.dll, unknown file');
});

it('skips an archive over 650 MB only when nothing in it can run code', function (int $size, array $files, VerificationCheckStatus $status): void {
    expect(matchScans([str_repeat('b', 64)], $files, $size)->status)->toBe($status);
})->with([
    'over the limit' => [650 * 1024 * 1024 + 1, [], VerificationCheckStatus::Skipped],
    'at the limit' => [650 * 1024 * 1024, [], VerificationCheckStatus::Failed],
    'over the limit with a DLL' => [650 * 1024 * 1024 + 1, ['mod.dll' => str_repeat('a', 64)], VerificationCheckStatus::Failed],
]);

it('needs the archive scan when the file list was cut off', function (): void {
    expect(matchScans([str_repeat('a', 64)], ['mod.dll' => str_repeat('a', 64)], truncated: true))
        ->status->toBe(VerificationCheckStatus::Failed)
        ->message->toBe('The archive has too many files to check one by one. Link a scan of the archive itself.');
});

it('interrupts the check when the checker sent no file list', function (): void {
    expect(fn () => resolve(VirusTotalMatchService::class)->check([str_repeat('a', 64)], str_repeat('0', 64), 1000, ['file_tree' => []], true))
        ->toThrow(VerificationInterruptedException::class);
});

describe('with an API key', function (): void {
    beforeEach(function (): void {
        config()->set('services.virustotal.api_key', 'test-key');
    });

    it('asks once for the archive, or once per file', function (array $linked, array $files, array $asked): void {
        Http::fake(['*' => Http::response('', 200)]);

        expect(matchScans($linked, $files)->status)->toBe(VerificationCheckStatus::Passed)
            ->and(Http::recorded()->map(fn (array $exchange): string => basename($exchange[0]->url()))->all())->toBe($asked);
    })->with([
        'archive' => [[str_repeat('0', 64)], ['mod.dll' => str_repeat('a', 64)], [str_repeat('0', 64)]],
        'files' => [
            [str_repeat('a', 64), str_repeat('b', 64), str_repeat('f', 64)],
            ['mod.dll' => str_repeat('a', 64), 'copy.dll' => str_repeat('a', 64), 'tool.exe' => str_repeat('b', 64)],
            [str_repeat('a', 64), str_repeat('b', 64)],
        ],
    ]);

    it('fails when VirusTotal has no scan', function (array $linked, string $message): void {
        Http::fake(fn (Request $request) => Http::response('', str_ends_with($request->url(), str_repeat('a', 64)) ? 200 : 404));

        expect(matchScans($linked, ['scanned.dll' => str_repeat('a', 64), 'missing.dll' => str_repeat('b', 64)]))
            ->status->toBe(VerificationCheckStatus::Failed)
            ->message->toBe($message);
    })->with([
        'of the archive' => [[str_repeat('0', 64)], 'The link matches the archive, but VirusTotal has no scan of it. Scan it there, then resubmit the verification.'],
        'of a file' => [[str_repeat('a', 64), str_repeat('b', 64)], 'VirusTotal has no scan of: missing.dll. Scan the missing files there, then resubmit the verification.'],
    ]);

    it('accepts links to every file when VirusTotal has no scan of the linked archive', function (): void {
        Http::fake(fn (Request $request) => Http::response('', str_ends_with($request->url(), str_repeat('0', 64)) ? 404 : 200));

        expect(matchScans([str_repeat('0', 64), str_repeat('a', 64)], ['mod.dll' => str_repeat('a', 64)])->status)
            ->toBe(VerificationCheckStatus::Passed);
    });

    it('does not ask when another check failed', function (): void {
        Http::fake();

        expect(matchScans([str_repeat('0', 64)], othersPassed: false)->status)->toBe(VerificationCheckStatus::Passed);

        Http::assertNothingSent();
    });
});
