<?php

declare(strict_types=1);

use App\Contracts\DnsResolver;
use App\Enums\VerificationStatus;
use App\Enums\VerificationTrigger;
use App\Exceptions\DownloadSizeExceededException;
use App\Exceptions\VerificationInterruptedException;
use App\Jobs\RunVerificationJob;
use App\Models\AddonVersion;
use App\Models\Mod;
use App\Models\ModVersion;
use App\Models\ModVersionBuild;
use App\Models\User;
use App\Models\VerificationResult;
use App\Services\Verification\BuildHoldService;
use App\Services\Verification\DownloadSafetyService;
use Carbon\CarbonInterface;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\Psr7\Request;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;

/**
 * Build a v2 container output carrying a single passing archive_extraction check.
 *
 * @param  list<array{path: string, sha256: string}>  $runnableFiles
 */
function passingContainerOutput(mixed $fileTree = [], bool $fileTreeTruncated = false, string $sha256 = 'abc', string $checksVersion = '1', array $runnableFiles = []): string
{
    return (string) json_encode([
        'schema_version' => 2,
        'checks_version' => $checksVersion,
        'sha256' => $sha256,
        'archive' => [
            'file_tree' => $fileTree,
            'file_tree_truncated' => $fileTreeTruncated,
            'runnable_files' => $runnableFiles,
            'runnable_files_truncated' => false,
            'symlinks_removed' => 0,
        ],
        'checks' => [
            ['name' => 'archive_extraction', 'status' => 'passed', 'report_only' => false, 'message' => null, 'data' => []],
        ],
        'error' => null,
    ]);
}

/**
 * Build a v2 container output whose enforcing archive_extraction check failed.
 */
function failingContainerOutput(string $message = 'Failed to extract ZIP archive', string $sha256 = 'abc'): string
{
    return (string) json_encode([
        'schema_version' => 2,
        'checks_version' => '1',
        'sha256' => $sha256,
        'archive' => null,
        'checks' => [
            ['name' => 'archive_extraction', 'status' => 'failed', 'report_only' => false, 'message' => $message, 'data' => []],
        ],
        'error' => null,
    ]);
}

/**
 * Serve a 24-byte archive for every link, and let the container answer with this output or closure.
 *
 * @param  array<string, string>  $downloadHeaders
 */
function fakeArchiveCheck(string|Closure $container, array $downloadHeaders = []): void
{
    Http::fake(fn ($request) => $request->method() === 'HEAD'
        ? Http::response('', 200, ['Content-Type' => 'application/octet-stream', 'Content-Length' => '1000'])
        : Http::response("PK\x03\x04fake-archive-content", 200, $downloadHeaders)
    );

    Process::fake([
        'docker run *' => $container instanceof Closure ? $container : Process::result(output: $container),
        'docker rm *' => Process::result(output: ''),
    ]);
}

/**
 * The only build of a new version. It is held when automatic checks are on. Its VirusTotal link is the scan of the
 * archive that fakeArchiveCheck() serves, unless another hash is given.
 *
 * @param  array<string, mixed>  $attributes
 */
function onlyBuild(array $attributes = [], ?string $linkedScan = null): ModVersionBuild
{
    $build = ModVersion::factory()
        ->create(['link' => 'https://example.com/mod.zip', 'version' => '1.0.0', 'spt_version_constraint' => '~4.0.0', ...$attributes])
        ->builds()
        ->sole();

    $build->virusTotalLinks()->update([
        'url' => 'https://www.virustotal.com/gui/file/'.($linkedScan ?? hash('sha256', "PK\x03\x04fake-archive-content")),
    ]);

    return $build;
}

it('marks result as failed when safety check rejects the url', function (): void {
    Http::fake([
        '*' => Http::response('', 200, [
            'Content-Type' => 'text/html',
        ]),
    ]);

    $mod = Mod::factory()->for(User::factory(), 'owner')->create();
    $modVersion = ModVersion::factory()->for($mod)->create([
        'link' => 'https://example.com/mod.zip',
    ]);

    $result = VerificationResult::factory()->forBuild($modVersion->builds()->first())->create([
        'status' => VerificationStatus::Pending,
        'trigger' => VerificationTrigger::Manual,
    ]);

    new RunVerificationJob($result)->handle(resolve(DownloadSafetyService::class));

    $result->refresh();

    expect($result->status)->toBe(VerificationStatus::Failed)
        ->and($result->download_ok)->toBeFalse()
        ->and($result->failure_reason)->toContain('downloadable file');
});

it('marks result as failed when download returns non-200', function (): void {
    Http::fake(fn ($request) => $request->method() === 'HEAD'
        ? Http::response('', 200, ['Content-Type' => 'application/octet-stream', 'Content-Length' => '1000'])
        : Http::response('Not Found', 404)
    );

    $mod = Mod::factory()->for(User::factory(), 'owner')->create();
    $modVersion = ModVersion::factory()->for($mod)->create([
        'link' => 'https://example.com/mod.zip',
    ]);

    $result = VerificationResult::factory()->forBuild($modVersion->builds()->first())->create([
        'status' => VerificationStatus::Pending,
        'trigger' => VerificationTrigger::Manual,
    ]);

    new RunVerificationJob($result)->handle(resolve(DownloadSafetyService::class));

    $result->refresh();

    expect($result->status)->toBe(VerificationStatus::Failed)
        ->and($result->download_ok)->toBeFalse()
        ->and($result->failure_reason)->toContain('HTTP 404');
});

it('marks result as errored when docker container fails', function (): void {
    Http::fake(fn ($request) => $request->method() === 'HEAD'
        ? Http::response('', 200, ['Content-Type' => 'application/octet-stream', 'Content-Length' => '1000'])
        : Http::response("PK\x03\x04fake-archive-content", 200)
    );

    Process::fake([
        'docker run *' => Process::result(
            output: '',
            errorOutput: 'docker: Error response from daemon: image not found',
            exitCode: 125,
        ),
        'docker rm *' => Process::result(output: ''),
    ]);

    $mod = Mod::factory()->for(User::factory(), 'owner')->create();
    $modVersion = ModVersion::factory()->for($mod)->create([
        'link' => 'https://example.com/mod.zip',
    ]);

    $result = VerificationResult::factory()->forBuild($modVersion->builds()->first())->create([
        'status' => VerificationStatus::Pending,
    ]);

    expect(fn () => new RunVerificationJob($result)->handle(resolve(DownloadSafetyService::class)))
        ->toThrow(VerificationInterruptedException::class);

    $result->refresh();

    expect($result->status)->toBe(VerificationStatus::Error)
        ->and($result->download_ok)->toBeTrue()
        ->and($result->archive_ok)->toBeNull()
        ->and($result->failure_reason)->toContain('Docker container failed')
        ->and($result->build->verification_status)->toBe(VerificationStatus::Error);
});

it('marks result as errored when the host cannot be reached for now', function (Closure $head, Closure $download): void {
    Http::fake(fn ($request) => $request->method() === 'HEAD' ? $head() : $download());

    $mod = Mod::factory()->for(User::factory(), 'owner')->create();
    $modVersion = ModVersion::factory()->for($mod)->create(['link' => 'https://example.com/mod.zip']);

    $result = VerificationResult::factory()->forBuild($modVersion->builds()->first())->create([
        'status' => VerificationStatus::Pending,
    ]);

    expect(fn () => new RunVerificationJob($result)->handle(resolve(DownloadSafetyService::class)))
        ->toThrow(VerificationInterruptedException::class);

    $result->refresh();

    expect($result->status)->toBe(VerificationStatus::Error)
        ->and($result->download_ok)->toBeFalse()
        ->and($result->failure_reason)->not->toBeEmpty()
        ->and($result->build->verification_status)->toBe(VerificationStatus::Error);
})->with(function (): array {
    $ok = fn () => Http::response('', 200, ['Content-Type' => 'application/octet-stream', 'Content-Length' => '1000']);
    $unused = fn () => Http::response('', 200);
    $request = new Request('GET', 'https://example.com/mod.zip');

    return [
        'timeout on the safety check' => [fn (): never => throw new ConnectException('cURL error 28: Resolving timed out', $request, null, ['errno' => 28]), $unused],
        'server error on the safety check' => [fn () => Http::response('', 503), $unused],
        'rate limited on the safety check' => [fn () => Http::response('', 429), $unused],
        'empty reply on the download' => [$ok, fn (): never => throw new ConnectException('cURL error 52: Empty reply from server', $request, null, ['errno' => 52])],
        'transfer cut short on the download' => [$ok, fn (): never => throw new RequestException('cURL error 18: transfer closed', $request, null, null, ['errno' => 18])],
        'server error on the download' => [$ok, fn () => Http::response('', 502)],
    ];
});

it('marks result as errored when the hostname does not resolve', function (): void {
    resolve(DnsResolver::class)->set('example.com', []);

    $mod = Mod::factory()->for(User::factory(), 'owner')->create();
    $modVersion = ModVersion::factory()->for($mod)->create(['link' => 'https://example.com/mod.zip']);

    $result = VerificationResult::factory()->forBuild($modVersion->builds()->first())->create([
        'status' => VerificationStatus::Pending,
    ]);

    expect(fn () => new RunVerificationJob($result)->handle(resolve(DownloadSafetyService::class)))
        ->toThrow(VerificationInterruptedException::class, 'Could not resolve hostname')
        ->and($result->refresh()->status)->toBe(VerificationStatus::Error);
});

it('clears the interruption when the next attempt passes', function (): void {
    $headRequests = 0;

    Http::fake(function ($request) use (&$headRequests) {
        if ($request->method() === 'GET') {
            return Http::response("PK\x03\x04fake-archive-content", 200);
        }

        return ++$headRequests === 1
            ? Http::response('', 503)
            : Http::response('', 200, ['Content-Type' => 'application/octet-stream', 'Content-Length' => '1000']);
    });

    Process::fake([
        'docker run *' => Process::result(output: passingContainerOutput()),
        'docker rm *' => Process::result(output: ''),
    ]);

    $mod = Mod::factory()->for(User::factory(), 'owner')->create();
    $modVersion = ModVersion::factory()->for($mod)->create(['link' => 'https://example.com/mod.zip']);

    $result = VerificationResult::factory()->forBuild($modVersion->builds()->first())->create([
        'status' => VerificationStatus::Pending,
    ]);

    expect(fn () => new RunVerificationJob($result)->handle(resolve(DownloadSafetyService::class)))
        ->toThrow(VerificationInterruptedException::class);

    new RunVerificationJob($result)->handle(resolve(DownloadSafetyService::class));

    $result->refresh();

    expect($result->status)->toBe(VerificationStatus::Passed)
        ->and($result->download_ok)->toBeTrue()
        ->and($result->failure_reason)->toBeNull();
});

it('marks result as passed when container reports success', function (): void {
    Http::fake(fn ($request) => $request->method() === 'HEAD'
        ? Http::response('', 200, ['Content-Type' => 'application/octet-stream', 'Content-Length' => '1000'])
        : Http::response("PK\x03\x04fake-archive-content", 200)
    );

    Process::fake([
        'docker run *' => Process::result(output: passingContainerOutput(['package.json', 'src/mod.ts', 'README.md'])),
        'docker rm *' => Process::result(output: ''),
    ]);

    $mod = Mod::factory()->for(User::factory(), 'owner')->create();
    $modVersion = ModVersion::factory()->for($mod)->create([
        'link' => 'https://example.com/mod.zip',
    ]);

    $result = VerificationResult::factory()->forBuild($modVersion->builds()->first())->create([
        'status' => VerificationStatus::Pending,
    ]);

    new RunVerificationJob($result)->handle(resolve(DownloadSafetyService::class));

    $result->refresh();

    expect($result->status)->toBe(VerificationStatus::Passed)
        ->and($result->download_ok)->toBeTrue()
        ->and($result->archive_ok)->toBeTrue()
        ->and($result->file_tree)->toBe(['package.json', 'src/mod.ts', 'README.md'])
        ->and($result->checks)->toHaveCount(2)
        ->and($result->checks[0])->toMatchArray(['name' => 'archive_extraction', 'status' => 'passed'])
        ->and($result->checks_version)->toBe('1')
        ->and($result->failure_reason)->toBeNull();

    $modVersion->refresh();
    expect($modVersion->verification_status)->toBe(VerificationStatus::Passed)
        ->and($modVersion->last_verified_at)->not->toBeNull();
});

it('logs a warning when the container reports a checks version behind the host constant', function (): void {
    Log::spy();

    Http::fake(fn ($request) => $request->method() === 'HEAD'
        ? Http::response('', 200, ['Content-Type' => 'application/octet-stream', 'Content-Length' => '1000'])
        : Http::response("PK\x03\x04fake-archive-content", 200)
    );

    Process::fake([
        'docker run *' => Process::result(output: passingContainerOutput(checksVersion: '1')),
        'docker rm *' => Process::result(output: ''),
    ]);

    $mod = Mod::factory()->for(User::factory(), 'owner')->create();
    $modVersion = ModVersion::factory()->for($mod)->create([
        'link' => 'https://example.com/mod.zip',
    ]);

    $result = VerificationResult::factory()->forBuild($modVersion->builds()->first())->create([
        'status' => VerificationStatus::Pending,
    ]);

    new RunVerificationJob($result)->handle(resolve(DownloadSafetyService::class));

    expect($result->refresh()->checks_version)->toBe('1');

    Log::shouldHaveReceived('warning')
        ->once()
        ->withArgs(fn (string $message): bool => $message === 'Verification container reported a checks version that differs from the host constant');
});

it('does not log a checks version warning when the container reports the latest checks version', function (): void {
    Log::spy();

    Http::fake(fn ($request) => $request->method() === 'HEAD'
        ? Http::response('', 200, ['Content-Type' => 'application/octet-stream', 'Content-Length' => '1000'])
        : Http::response("PK\x03\x04fake-archive-content", 200)
    );

    Process::fake([
        'docker run *' => Process::result(output: passingContainerOutput(checksVersion: RunVerificationJob::LATEST_CHECKS_VERSION)),
        'docker rm *' => Process::result(output: ''),
    ]);

    $mod = Mod::factory()->for(User::factory(), 'owner')->create();
    $modVersion = ModVersion::factory()->for($mod)->create([
        'link' => 'https://example.com/mod.zip',
    ]);

    $result = VerificationResult::factory()->forBuild($modVersion->builds()->first())->create([
        'status' => VerificationStatus::Pending,
    ]);

    new RunVerificationJob($result)->handle(resolve(DownloadSafetyService::class));

    expect($result->refresh()->checks_version)->toBe(RunVerificationJob::LATEST_CHECKS_VERSION);

    Log::shouldNotHaveReceived('warning');
});

it('caps and sanitizes the container-reported file tree', function (): void {
    config()->set('verification.max_file_tree_entries', 5);

    Http::fake(fn ($request) => $request->method() === 'HEAD'
        ? Http::response('', 200, ['Content-Type' => 'application/octet-stream', 'Content-Length' => '1000'])
        : Http::response("PK\x03\x04fake-archive-content", 200)
    );

    // The container is untrusted: it reports 8 entries, two of which are non-strings, past a host cap of 5.
    $reported = ['a.txt', 'b.txt', 42, 'c.txt', ['nested'], 'd.txt', 'e.txt', 'f.txt'];

    Process::fake([
        'docker run *' => Process::result(output: passingContainerOutput($reported)),
        'docker rm *' => Process::result(output: ''),
    ]);

    $mod = Mod::factory()->for(User::factory(), 'owner')->create();
    $modVersion = ModVersion::factory()->for($mod)->create(['link' => 'https://example.com/mod.zip']);

    $result = VerificationResult::factory()->forBuild($modVersion->builds()->first())->create([
        'status' => VerificationStatus::Pending,
    ]);

    new RunVerificationJob($result)->handle(resolve(DownloadSafetyService::class));

    $result->refresh();

    expect($result->file_tree)->toBe(['a.txt', 'b.txt', 'c.txt', 'd.txt', 'e.txt'])
        ->and($result->details['file_tree_truncated'])->toBeTrue();
});

it('honours the container truncation flag even when under the host cap', function (): void {
    Http::fake(fn ($request) => $request->method() === 'HEAD'
        ? Http::response('', 200, ['Content-Type' => 'application/octet-stream', 'Content-Length' => '1000'])
        : Http::response("PK\x03\x04fake-archive-content", 200)
    );

    Process::fake([
        'docker run *' => Process::result(output: passingContainerOutput(['a.txt', 'b.txt'], fileTreeTruncated: true)),
        'docker rm *' => Process::result(output: ''),
    ]);

    $mod = Mod::factory()->for(User::factory(), 'owner')->create();
    $modVersion = ModVersion::factory()->for($mod)->create(['link' => 'https://example.com/mod.zip']);

    $result = VerificationResult::factory()->forBuild($modVersion->builds()->first())->create([
        'status' => VerificationStatus::Pending,
    ]);

    new RunVerificationJob($result)->handle(resolve(DownloadSafetyService::class));

    $result->refresh();

    expect($result->file_tree)->toBe(['a.txt', 'b.txt'])
        ->and($result->details['file_tree_truncated'])->toBeTrue();
});

it('tolerates a non-array file tree from the container', function (): void {
    Http::fake(fn ($request) => $request->method() === 'HEAD'
        ? Http::response('', 200, ['Content-Type' => 'application/octet-stream', 'Content-Length' => '1000'])
        : Http::response("PK\x03\x04fake-archive-content", 200)
    );

    Process::fake([
        'docker run *' => Process::result(output: passingContainerOutput('not-an-array')),
        'docker rm *' => Process::result(output: ''),
    ]);

    $mod = Mod::factory()->for(User::factory(), 'owner')->create();
    $modVersion = ModVersion::factory()->for($mod)->create(['link' => 'https://example.com/mod.zip']);

    $result = VerificationResult::factory()->forBuild($modVersion->builds()->first())->create([
        'status' => VerificationStatus::Pending,
    ]);

    new RunVerificationJob($result)->handle(resolve(DownloadSafetyService::class));

    $result->refresh();

    expect($result->status)->toBe(VerificationStatus::Passed)
        ->and($result->file_tree)->toBe([]);
});

it('passes the file tree entry cap to the container', function (): void {
    config()->set('verification.max_file_tree_entries', 7500);

    Http::fake(fn ($request) => $request->method() === 'HEAD'
        ? Http::response('', 200, ['Content-Type' => 'application/octet-stream', 'Content-Length' => '1000'])
        : Http::response("PK\x03\x04fake-archive-content", 200)
    );

    Process::fake([
        'docker run *' => Process::result(output: passingContainerOutput()),
        'docker rm *' => Process::result(output: ''),
    ]);

    $mod = Mod::factory()->for(User::factory(), 'owner')->create();
    $modVersion = ModVersion::factory()->for($mod)->create(['link' => 'https://example.com/mod.zip']);

    $result = VerificationResult::factory()->forBuild($modVersion->builds()->first())->create([
        'status' => VerificationStatus::Pending,
    ]);

    new RunVerificationJob($result)->handle(resolve(DownloadSafetyService::class));

    Process::assertRan(fn ($process): bool => is_string($process->command)
        && str_contains($process->command, "-e MAX_FILE_TREE_ENTRIES='7500'"));
});

it('marks result as failed when container reports extraction failure', function (): void {
    Http::fake(fn ($request) => $request->method() === 'HEAD'
        ? Http::response('', 200, ['Content-Type' => 'application/octet-stream', 'Content-Length' => '1000'])
        : Http::response("PK\x03\x04fake-archive-content", 200)
    );

    $containerOutput = failingContainerOutput('Failed to extract ZIP archive', 'abc123');

    Process::fake([
        'docker run *' => Process::result(output: $containerOutput),
        'docker rm *' => Process::result(output: ''),
    ]);

    $mod = Mod::factory()->for(User::factory(), 'owner')->create();
    $modVersion = ModVersion::factory()->for($mod)->create([
        'link' => 'https://example.com/mod.zip',
    ]);

    $result = VerificationResult::factory()->forBuild($modVersion->builds()->first())->create([
        'status' => VerificationStatus::Pending,
    ]);

    new RunVerificationJob($result)->handle(resolve(DownloadSafetyService::class));

    $result->refresh();

    expect($result->status)->toBe(VerificationStatus::Failed)
        ->and($result->archive_ok)->toBeFalse()
        ->and($result->failure_reason)->toContain('archive_extraction')
        ->toContain('Failed to extract ZIP archive')
        ->and($result->checks)->toHaveCount(1)
        ->and($result->checks[0]['status'])->toBe('failed');
});

it('detects 7z format from the downloaded file magic bytes', function (): void {
    Http::fake(fn ($request) => $request->method() === 'HEAD'
        ? Http::response('', 200, ['Content-Type' => 'application/octet-stream', 'Content-Length' => '1000'])
        : Http::response("7z\xBC\xAF\x27\x1Cfake-archive-content", 200)
    );

    $containerOutput = passingContainerOutput(['file.txt']);

    Process::fake([
        'docker run *' => Process::result(output: $containerOutput),
        'docker rm *' => Process::result(output: ''),
    ]);

    $mod = Mod::factory()->for(User::factory(), 'owner')->create();
    $modVersion = ModVersion::factory()->for($mod)->create([
        'link' => 'https://example.com/mod.7z',
    ]);

    $result = VerificationResult::factory()->forBuild($modVersion->builds()->first())->create([
        'status' => VerificationStatus::Pending,
    ]);

    new RunVerificationJob($result)->handle(resolve(DownloadSafetyService::class));

    Process::assertRan(fn ($process): bool => is_string($process->command) && str_contains($process->command, "ARCHIVE_EXTENSION='7z'"));
});

it('verifies urls without an archive extension via content-disposition and magic bytes', function (): void {
    Http::fake(fn ($request) => $request->method() === 'HEAD'
        ? Http::response('', 200, [
            'Content-Type' => 'application/octet-stream',
            'Content-Length' => '1000',
            'Content-Disposition' => 'attachment; filename="mod.zip"',
        ])
        : Http::response("PK\x03\x04fake-archive-content", 200)
    );

    $containerOutput = passingContainerOutput(['file.txt']);

    Process::fake([
        'docker run *' => Process::result(output: $containerOutput),
        'docker rm *' => Process::result(output: ''),
    ]);

    $mod = Mod::factory()->for(User::factory(), 'owner')->create();
    $modVersion = ModVersion::factory()->for($mod)->create([
        'link' => 'https://example.com/download/12345',
    ]);

    $result = VerificationResult::factory()->forBuild($modVersion->builds()->first())->create([
        'status' => VerificationStatus::Pending,
    ]);

    new RunVerificationJob($result)->handle(resolve(DownloadSafetyService::class));

    $result->refresh();

    expect($result->status)->toBe(VerificationStatus::Passed);
    Process::assertRan(fn ($process): bool => is_string($process->command) && str_contains($process->command, "ARCHIVE_EXTENSION='zip'"));
});

it('marks result as failed when the downloaded file is not a recognized archive', function (): void {
    Http::fake(fn ($request) => $request->method() === 'HEAD'
        ? Http::response('', 200, ['Content-Type' => 'application/octet-stream', 'Content-Length' => '1000'])
        : Http::response('this-is-not-an-archive', 200)
    );

    Process::fake();

    $mod = Mod::factory()->for(User::factory(), 'owner')->create();
    $modVersion = ModVersion::factory()->for($mod)->create([
        'link' => 'https://example.com/mod.zip',
    ]);

    $result = VerificationResult::factory()->forBuild($modVersion->builds()->first())->create([
        'status' => VerificationStatus::Pending,
    ]);

    new RunVerificationJob($result)->handle(resolve(DownloadSafetyService::class));

    $result->refresh();

    expect($result->status)->toBe(VerificationStatus::Failed)
        ->and($result->download_ok)->toBeTrue()
        ->and($result->archive_ok)->toBeFalse()
        ->and($result->failure_reason)->toContain('not a ZIP or 7z archive');
    Process::assertNothingRan();
});

it('uses docker run with network none flag', function (): void {
    Http::fake(fn ($request) => $request->method() === 'HEAD'
        ? Http::response('', 200, ['Content-Type' => 'application/octet-stream', 'Content-Length' => '1000'])
        : Http::response("PK\x03\x04fake-archive-content", 200)
    );

    $containerOutput = passingContainerOutput();

    Process::fake([
        'docker run *' => Process::result(output: $containerOutput),
        'docker rm *' => Process::result(output: ''),
    ]);

    $mod = Mod::factory()->for(User::factory(), 'owner')->create();
    $modVersion = ModVersion::factory()->for($mod)->create([
        'link' => 'https://example.com/mod.zip',
    ]);

    $result = VerificationResult::factory()->forBuild($modVersion->builds()->first())->create([
        'status' => VerificationStatus::Pending,
    ]);

    new RunVerificationJob($result)->handle(resolve(DownloadSafetyService::class));

    Process::assertRan(fn ($process): bool => is_string($process->command)
        && str_contains($process->command, '--network=none')
        && str_contains($process->command, '--rm')
        && str_contains($process->command, "--memory='3g'")
        && str_contains($process->command, sprintf("--name='forge-verify-%d'", $result->id))
        && str_contains($process->command, "--label='forge-verification'"));
});

it('runs the container with the security hardening flags', function (): void {
    Http::fake(fn ($request) => $request->method() === 'HEAD'
        ? Http::response('', 200, ['Content-Type' => 'application/octet-stream', 'Content-Length' => '1000'])
        : Http::response("PK\x03\x04fake-archive-content", 200)
    );

    Process::fake([
        'docker run *' => Process::result(output: passingContainerOutput()),
        'docker rm *' => Process::result(output: ''),
    ]);

    $mod = Mod::factory()->for(User::factory(), 'owner')->create();
    $modVersion = ModVersion::factory()->for($mod)->create(['link' => 'https://example.com/mod.zip']);

    $result = VerificationResult::factory()->forBuild($modVersion->builds()->first())->create([
        'status' => VerificationStatus::Pending,
    ]);

    new RunVerificationJob($result)->handle(resolve(DownloadSafetyService::class));

    Process::assertRan(fn ($process): bool => is_string($process->command)
        && str_contains($process->command, "--pull='always'")
        && str_contains($process->command, '--init')
        && str_contains($process->command, '--cap-drop=ALL')
        && str_contains($process->command, '--security-opt=no-new-privileges')
        && str_contains($process->command, "--pids-limit='256'"));
});

it('uses the configured container pull policy', function (): void {
    config()->set('verification.container.pull_policy', 'missing');

    Http::fake(fn ($request) => $request->method() === 'HEAD'
        ? Http::response('', 200, ['Content-Type' => 'application/octet-stream', 'Content-Length' => '1000'])
        : Http::response("PK\x03\x04fake-archive-content", 200)
    );

    Process::fake([
        'docker run *' => Process::result(output: passingContainerOutput()),
        'docker rm *' => Process::result(output: ''),
    ]);

    $mod = Mod::factory()->for(User::factory(), 'owner')->create();
    $modVersion = ModVersion::factory()->for($mod)->create(['link' => 'https://example.com/mod.zip']);

    $result = VerificationResult::factory()->forBuild($modVersion->builds()->first())->create([
        'status' => VerificationStatus::Pending,
    ]);

    new RunVerificationJob($result)->handle(resolve(DownloadSafetyService::class));

    Process::assertRan(fn ($process): bool => is_string($process->command)
        && str_contains($process->command, "--pull='missing'"));
});

it('falls back to the always pull policy for an unrecognized value', function (): void {
    config()->set('verification.container.pull_policy', 'bogus');

    Http::fake(fn ($request) => $request->method() === 'HEAD'
        ? Http::response('', 200, ['Content-Type' => 'application/octet-stream', 'Content-Length' => '1000'])
        : Http::response("PK\x03\x04fake-archive-content", 200)
    );

    Process::fake([
        'docker run *' => Process::result(output: passingContainerOutput()),
        'docker rm *' => Process::result(output: ''),
    ]);

    $mod = Mod::factory()->for(User::factory(), 'owner')->create();
    $modVersion = ModVersion::factory()->for($mod)->create(['link' => 'https://example.com/mod.zip']);

    $result = VerificationResult::factory()->forBuild($modVersion->builds()->first())->create([
        'status' => VerificationStatus::Pending,
    ]);

    new RunVerificationJob($result)->handle(resolve(DownloadSafetyService::class));

    Process::assertRan(fn ($process): bool => is_string($process->command)
        && str_contains($process->command, "--pull='always'"));
});

it('builds the local image and runs it with pull never when local builds are enabled', function (): void {
    config()->set('verification.build_local_image', true);

    Http::fake(fn ($request) => $request->method() === 'HEAD'
        ? Http::response('', 200, ['Content-Type' => 'application/octet-stream', 'Content-Length' => '1000'])
        : Http::response("PK\x03\x04fake-archive-content", 200)
    );

    Process::fake([
        'docker build *' => Process::result(output: ''),
        'docker run *' => Process::result(output: passingContainerOutput()),
        'docker rm *' => Process::result(output: ''),
    ]);

    $mod = Mod::factory()->for(User::factory(), 'owner')->create();
    $modVersion = ModVersion::factory()->for($mod)->create(['link' => 'https://example.com/mod.zip']);

    $result = VerificationResult::factory()->forBuild($modVersion->builds()->first())->create([
        'status' => VerificationStatus::Pending,
    ]);

    new RunVerificationJob($result)->handle(resolve(DownloadSafetyService::class));

    Process::assertRan(fn ($process): bool => is_string($process->command)
        && str_starts_with($process->command, 'docker build')
        && str_contains($process->command, sprintf("--tag='%s'", RunVerificationJob::LOCAL_IMAGE_TAG))
        && str_contains($process->command, base_path('docker/verification')));

    Process::assertRan(fn ($process): bool => is_string($process->command)
        && str_starts_with($process->command, 'docker run')
        && str_contains($process->command, "--pull='never'")
        && str_contains($process->command, RunVerificationJob::LOCAL_IMAGE_TAG));

    expect($result->refresh()->status)->toBe(VerificationStatus::Passed);
});

it('marks result as errored when the local image build fails', function (): void {
    config()->set('verification.build_local_image', true);

    Http::fake(fn ($request) => $request->method() === 'HEAD'
        ? Http::response('', 200, ['Content-Type' => 'application/octet-stream', 'Content-Length' => '1000'])
        : Http::response("PK\x03\x04fake-archive-content", 200)
    );

    Process::fake([
        'docker build *' => Process::result(output: '', errorOutput: 'failed to solve: dockerfile parse error', exitCode: 1),
        'docker rm *' => Process::result(output: ''),
    ]);

    $mod = Mod::factory()->for(User::factory(), 'owner')->create();
    $modVersion = ModVersion::factory()->for($mod)->create(['link' => 'https://example.com/mod.zip']);

    $result = VerificationResult::factory()->forBuild($modVersion->builds()->first())->create([
        'status' => VerificationStatus::Pending,
    ]);

    expect(fn () => new RunVerificationJob($result)->handle(resolve(DownloadSafetyService::class)))
        ->toThrow(VerificationInterruptedException::class);

    $result->refresh();

    expect($result->status)->toBe(VerificationStatus::Error)
        ->and($result->archive_ok)->toBeNull()
        ->and($result->failure_reason)->toContain('Docker image build failed')
        ->toContain('dockerfile parse error');

    Process::assertDidntRun(fn ($process): bool => is_string($process->command)
        && str_starts_with($process->command, 'docker run'));
});

it('does not build the image when local builds are disabled', function (): void {
    Http::fake(fn ($request) => $request->method() === 'HEAD'
        ? Http::response('', 200, ['Content-Type' => 'application/octet-stream', 'Content-Length' => '1000'])
        : Http::response("PK\x03\x04fake-archive-content", 200)
    );

    Process::fake([
        'docker run *' => Process::result(output: passingContainerOutput()),
        'docker rm *' => Process::result(output: ''),
    ]);

    $mod = Mod::factory()->for(User::factory(), 'owner')->create();
    $modVersion = ModVersion::factory()->for($mod)->create(['link' => 'https://example.com/mod.zip']);

    $result = VerificationResult::factory()->forBuild($modVersion->builds()->first())->create([
        'status' => VerificationStatus::Pending,
    ]);

    new RunVerificationJob($result)->handle(resolve(DownloadSafetyService::class));

    Process::assertDidntRun(fn ($process): bool => is_string($process->command)
        && str_starts_with($process->command, 'docker build'));
});

it('uses the configured pids limit for the container', function (): void {
    config()->set('verification.container.pids_limit', 512);

    Http::fake(fn ($request) => $request->method() === 'HEAD'
        ? Http::response('', 200, ['Content-Type' => 'application/octet-stream', 'Content-Length' => '1000'])
        : Http::response("PK\x03\x04fake-archive-content", 200)
    );

    Process::fake([
        'docker run *' => Process::result(output: passingContainerOutput()),
        'docker rm *' => Process::result(output: ''),
    ]);

    $mod = Mod::factory()->for(User::factory(), 'owner')->create();
    $modVersion = ModVersion::factory()->for($mod)->create(['link' => 'https://example.com/mod.zip']);

    $result = VerificationResult::factory()->forBuild($modVersion->builds()->first())->create([
        'status' => VerificationStatus::Pending,
    ]);

    new RunVerificationJob($result)->handle(resolve(DownloadSafetyService::class));

    Process::assertRan(fn ($process): bool => is_string($process->command)
        && str_contains($process->command, "--pids-limit='512'"));
});

it('uses the configured memory limit for the container', function (): void {
    config()->set('verification.container.memory', '1g');

    Http::fake(fn ($request) => $request->method() === 'HEAD'
        ? Http::response('', 200, ['Content-Type' => 'application/octet-stream', 'Content-Length' => '1000'])
        : Http::response("PK\x03\x04fake-archive-content", 200)
    );

    Process::fake([
        'docker run *' => Process::result(output: passingContainerOutput()),
        'docker rm *' => Process::result(output: ''),
    ]);

    $mod = Mod::factory()->for(User::factory(), 'owner')->create();
    $modVersion = ModVersion::factory()->for($mod)->create(['link' => 'https://example.com/mod.zip']);

    $result = VerificationResult::factory()->forBuild($modVersion->builds()->first())->create([
        'status' => VerificationStatus::Pending,
    ]);

    new RunVerificationJob($result)->handle(resolve(DownloadSafetyService::class));

    Process::assertRan(fn ($process): bool => is_string($process->command)
        && str_contains($process->command, "--memory='1g'"));
});

it('falls back to the default memory limit for an invalid value', function (): void {
    config()->set('verification.container.memory', '512m; rm -rf /');

    Http::fake(fn ($request) => $request->method() === 'HEAD'
        ? Http::response('', 200, ['Content-Type' => 'application/octet-stream', 'Content-Length' => '1000'])
        : Http::response("PK\x03\x04fake-archive-content", 200)
    );

    Process::fake([
        'docker run *' => Process::result(output: passingContainerOutput()),
        'docker rm *' => Process::result(output: ''),
    ]);

    $mod = Mod::factory()->for(User::factory(), 'owner')->create();
    $modVersion = ModVersion::factory()->for($mod)->create(['link' => 'https://example.com/mod.zip']);

    $result = VerificationResult::factory()->forBuild($modVersion->builds()->first())->create([
        'status' => VerificationStatus::Pending,
    ]);

    new RunVerificationJob($result)->handle(resolve(DownloadSafetyService::class));

    Process::assertRan(fn ($process): bool => is_string($process->command)
        && str_contains($process->command, "--memory='3g'"));
});

it('removes the named container during cleanup', function (): void {
    Http::fake(fn ($request) => $request->method() === 'HEAD'
        ? Http::response('', 200, ['Content-Type' => 'application/octet-stream', 'Content-Length' => '1000'])
        : Http::response("PK\x03\x04fake-archive-content", 200)
    );

    $containerOutput = passingContainerOutput();

    Process::fake([
        'docker run *' => Process::result(output: $containerOutput),
        'docker rm *' => Process::result(output: ''),
    ]);

    $mod = Mod::factory()->for(User::factory(), 'owner')->create();
    $modVersion = ModVersion::factory()->for($mod)->create([
        'link' => 'https://example.com/mod.zip',
    ]);

    $result = VerificationResult::factory()->forBuild($modVersion->builds()->first())->create([
        'status' => VerificationStatus::Pending,
    ]);

    new RunVerificationJob($result)->handle(resolve(DownloadSafetyService::class));

    Process::assertRan(fn ($process): bool => is_string($process->command)
        && str_contains($process->command, 'docker rm --force')
        && str_contains($process->command, sprintf("'forge-verify-%d'", $result->id)));
});

it('pins the download connection to the validated ip and guards redirects', function (): void {
    Http::fake(fn ($request) => $request->method() === 'HEAD'
        ? Http::response('', 200, ['Content-Type' => 'application/octet-stream', 'Content-Length' => '1000'])
        : Http::response("PK\x03\x04fake-archive-content", 200)
    );

    Process::fake([
        'docker run *' => Process::result(output: passingContainerOutput()),
        'docker rm *' => Process::result(output: ''),
    ]);

    $mod = Mod::factory()->for(User::factory(), 'owner')->create();
    $modVersion = ModVersion::factory()->for($mod)->create([
        'link' => 'https://93.184.215.14/mod.zip',
    ]);

    $result = VerificationResult::factory()->forBuild($modVersion->builds()->first())->create([
        'status' => VerificationStatus::Pending,
    ]);

    new RunVerificationJob($result)->handle(resolve(DownloadSafetyService::class));

    $result->refresh();

    expect($result->status)->toBe(VerificationStatus::Passed)
        ->and($result->details['safety_check']['resolved_ip'])->toBe('93.184.215.14');
});

it('fails verification when the download certificate cannot be verified', function (): void {
    Http::fake(fn ($request) => $request->method() === 'HEAD'
        ? Http::response('', 200, ['Content-Type' => 'application/octet-stream', 'Content-Length' => '1000'])
        : throw new ConnectionException('cURL error 60: SSL certificate problem: self-signed certificate')
    );

    Process::fake();

    $mod = Mod::factory()->for(User::factory(), 'owner')->create();
    $modVersion = ModVersion::factory()->for($mod)->create([
        'link' => 'https://example.com/mod.zip',
    ]);

    $result = VerificationResult::factory()->forBuild($modVersion->builds()->first())->create([
        'status' => VerificationStatus::Pending,
    ]);

    new RunVerificationJob($result)->handle(resolve(DownloadSafetyService::class));

    $result->refresh();

    expect($result->status)->toBe(VerificationStatus::Failed)
        ->and($result->download_ok)->toBeFalse()
        ->and($result->failure_reason)->toContain('SSL certificate problem');
    Process::assertNothingRan();
});

it('rejects an oversized download that understated its length to the head request', function (): void {
    config()->set('verification.max_file_size', 1024);

    // The server passes the HEAD size check by claiming a small body, then serves far more than it declared. The
    // in-flight guards abort this mid-transfer in production; the fake cannot stream, so this covers the backstop.
    Http::fake(fn ($request) => $request->method() === 'HEAD'
        ? Http::response('', 200, ['Content-Type' => 'application/octet-stream', 'Content-Length' => '100'])
        : Http::response("PK\x03\x04".str_repeat('A', 8192), 200, ['Content-Length' => '100'])
    );

    Process::fake();

    $mod = Mod::factory()->for(User::factory(), 'owner')->create();
    $modVersion = ModVersion::factory()->for($mod)->create(['link' => 'https://example.com/mod.zip']);

    $result = VerificationResult::factory()->forBuild($modVersion->builds()->first())->create([
        'status' => VerificationStatus::Pending,
    ]);

    new RunVerificationJob($result)->handle(resolve(DownloadSafetyService::class));

    $result->refresh();

    expect($result->status)->toBe(VerificationStatus::Failed)
        ->and($result->download_ok)->toBeFalse()
        ->and($result->failure_reason)->toContain('exceeds maximum');
    Process::assertNothingRan();
});

it('guards the download against oversized responses in flight', function (): void {
    $downloadOptions = [];

    Http::fake(function ($request, $options) use (&$downloadOptions) {
        if ($request->method() === 'GET') {
            $downloadOptions = $options;

            return Http::response("PK\x03\x04fake-archive-content", 200);
        }

        return Http::response('', 200, ['Content-Type' => 'application/octet-stream', 'Content-Length' => '1000']);
    });

    Process::fake([
        'docker run *' => Process::result(output: passingContainerOutput()),
        'docker rm *' => Process::result(output: ''),
    ]);

    $mod = Mod::factory()->for(User::factory(), 'owner')->create();
    $modVersion = ModVersion::factory()->for($mod)->create(['link' => 'https://example.com/mod.zip']);

    $result = VerificationResult::factory()->forBuild($modVersion->builds()->first())->create([
        'status' => VerificationStatus::Pending,
    ]);

    new RunVerificationJob($result)->handle(resolve(DownloadSafetyService::class));

    // The fake cannot stream, so assert the in-flight guards are actually attached to the download request.
    expect($downloadOptions)->toHaveKeys(['on_headers', 'progress']);

    $maxFileSize = config()->integer('verification.max_file_size');
    expect(fn () => $downloadOptions['progress'](0, $maxFileSize + 1))
        ->toThrow(DownloadSizeExceededException::class);
});

it('sends the verifier user agent on the download request', function (): void {
    config()->set('verification.user_agent', 'ForgeVerifier/9.9 (+https://example.test)');

    Http::fake(fn ($request) => $request->method() === 'HEAD'
        ? Http::response('', 200, ['Content-Type' => 'application/octet-stream', 'Content-Length' => '1000'])
        : Http::response("PK\x03\x04fake-archive-content", 200)
    );

    Process::fake([
        'docker run *' => Process::result(output: passingContainerOutput()),
        'docker rm *' => Process::result(output: ''),
    ]);

    $mod = Mod::factory()->for(User::factory(), 'owner')->create();
    $modVersion = ModVersion::factory()->for($mod)->create(['link' => 'https://example.com/mod.zip']);

    $result = VerificationResult::factory()->forBuild($modVersion->builds()->first())->create([
        'status' => VerificationStatus::Pending,
    ]);

    new RunVerificationJob($result)->handle(resolve(DownloadSafetyService::class));

    Http::assertSent(fn ($request): bool => $request->method() !== 'GET'
        || $request->hasHeader('User-Agent', 'ForgeVerifier/9.9 (+https://example.test)'));
});

it('computes its timeout from the stage timeouts plus slack', function (): void {
    config()->set('verification.timeouts.download', 900);
    config()->set('verification.timeouts.container', 600);

    $result = VerificationResult::factory()->create();

    expect(new RunVerificationJob($result)->timeout)->toBe(1980);
});

it('rejects file exceeding content-length before downloading', function (): void {
    Http::fake([
        '*' => Http::response('', 200, [
            'Content-Type' => 'application/octet-stream',
            'Content-Length' => '999999999999',
        ]),
    ]);

    $mod = Mod::factory()->for(User::factory(), 'owner')->create();
    $modVersion = ModVersion::factory()->for($mod)->create([
        'link' => 'https://example.com/mod.zip',
    ]);

    $result = VerificationResult::factory()->forBuild($modVersion->builds()->first())->create([
        'status' => VerificationStatus::Pending,
    ]);

    new RunVerificationJob($result)->handle(resolve(DownloadSafetyService::class));

    $result->refresh();

    expect($result->status)->toBe(VerificationStatus::Failed)
        ->and($result->download_ok)->toBeFalse()
        ->and($result->failure_reason)->toContain('exceeds maximum');
});

it('does not fail the verification for a failing report-only check', function (): void {
    Http::fake(fn ($request) => $request->method() === 'HEAD'
        ? Http::response('', 200, ['Content-Type' => 'application/octet-stream', 'Content-Length' => '1000'])
        : Http::response("PK\x03\x04fake-archive-content", 200)
    );

    $output = json_encode([
        'schema_version' => 2,
        'checks_version' => '2',
        'sha256' => 'abc',
        'archive' => ['file_tree' => ['mod.dll'], 'file_tree_truncated' => false, 'symlinks_removed' => 0],
        'checks' => [
            ['name' => 'archive_extraction', 'status' => 'passed', 'report_only' => false, 'message' => null, 'data' => []],
            ['name' => 'manifest_present', 'status' => 'failed', 'report_only' => true, 'message' => 'No manifest found', 'data' => []],
        ],
        'error' => null,
    ]);

    Process::fake([
        'docker run *' => Process::result(output: $output),
        'docker rm *' => Process::result(output: ''),
    ]);

    $mod = Mod::factory()->for(User::factory(), 'owner')->create();
    $modVersion = ModVersion::factory()->for($mod)->create(['link' => 'https://example.com/mod.zip']);

    $result = VerificationResult::factory()->forBuild($modVersion->builds()->first())->create([
        'status' => VerificationStatus::Pending,
    ]);

    new RunVerificationJob($result)->handle(resolve(DownloadSafetyService::class));

    $result->refresh();

    expect($result->status)->toBe(VerificationStatus::Passed)
        ->and($result->archive_ok)->toBeTrue()
        ->and($result->checks)->toHaveCount(3)
        ->and($result->checks[1])->toMatchArray(['name' => 'manifest_present', 'status' => 'failed'])
        ->and($result->checks[1]['report_only'])->toBeTrue()
        ->and($result->checks_version)->toBe('2');
});

it('does not fail the verification for a skipped enforcing check', function (): void {
    Http::fake(fn ($request) => $request->method() === 'HEAD'
        ? Http::response('', 200, ['Content-Type' => 'application/octet-stream', 'Content-Length' => '1000'])
        : Http::response("PK\x03\x04fake-archive-content", 200)
    );

    $output = json_encode([
        'schema_version' => 2,
        'checks_version' => '1',
        'sha256' => 'abc',
        'archive' => ['file_tree' => [], 'file_tree_truncated' => false, 'symlinks_removed' => 0],
        'checks' => [
            ['name' => 'archive_extraction', 'status' => 'passed', 'report_only' => false, 'message' => null, 'data' => []],
            ['name' => 'signature_check', 'status' => 'skipped', 'report_only' => false, 'message' => 'Not applicable', 'data' => []],
        ],
        'error' => null,
    ]);

    Process::fake([
        'docker run *' => Process::result(output: $output),
        'docker rm *' => Process::result(output: ''),
    ]);

    $mod = Mod::factory()->for(User::factory(), 'owner')->create();
    $modVersion = ModVersion::factory()->for($mod)->create(['link' => 'https://example.com/mod.zip']);

    $result = VerificationResult::factory()->forBuild($modVersion->builds()->first())->create([
        'status' => VerificationStatus::Pending,
    ]);

    new RunVerificationJob($result)->handle(resolve(DownloadSafetyService::class));

    $result->refresh();

    expect($result->status)->toBe(VerificationStatus::Passed)
        ->and($result->archive_ok)->toBeTrue();
});

it('fails the verification for a failing enforcing check alongside a passing one', function (): void {
    Http::fake(fn ($request) => $request->method() === 'HEAD'
        ? Http::response('', 200, ['Content-Type' => 'application/octet-stream', 'Content-Length' => '1000'])
        : Http::response("PK\x03\x04fake-archive-content", 200)
    );

    $output = json_encode([
        'schema_version' => 2,
        'checks_version' => '1',
        'sha256' => 'abc',
        'archive' => ['file_tree' => [], 'file_tree_truncated' => false, 'symlinks_removed' => 0],
        'checks' => [
            ['name' => 'archive_extraction', 'status' => 'passed', 'report_only' => false, 'message' => null, 'data' => []],
            ['name' => 'forbidden_files', 'status' => 'failed', 'report_only' => false, 'message' => 'Contains an executable', 'data' => []],
        ],
        'error' => null,
    ]);

    Process::fake([
        'docker run *' => Process::result(output: $output),
        'docker rm *' => Process::result(output: ''),
    ]);

    $mod = Mod::factory()->for(User::factory(), 'owner')->create();
    $modVersion = ModVersion::factory()->for($mod)->create(['link' => 'https://example.com/mod.zip']);

    $result = VerificationResult::factory()->forBuild($modVersion->builds()->first())->create([
        'status' => VerificationStatus::Pending,
    ]);

    new RunVerificationJob($result)->handle(resolve(DownloadSafetyService::class));

    $result->refresh();

    expect($result->status)->toBe(VerificationStatus::Failed)
        ->and($result->archive_ok)->toBeFalse()
        ->and($result->failure_reason)->toContain('forbidden_files: Contains an executable');
});

it('marks result as errored for an unsupported container schema version', function (): void {
    Http::fake(fn ($request) => $request->method() === 'HEAD'
        ? Http::response('', 200, ['Content-Type' => 'application/octet-stream', 'Content-Length' => '1000'])
        : Http::response("PK\x03\x04fake-archive-content", 200)
    );

    Process::fake([
        'docker run *' => Process::result(output: (string) json_encode([
            'schema_version' => 99,
            'checks' => [],
        ])),
        'docker rm *' => Process::result(output: ''),
    ]);

    $mod = Mod::factory()->for(User::factory(), 'owner')->create();
    $modVersion = ModVersion::factory()->for($mod)->create(['link' => 'https://example.com/mod.zip']);

    $result = VerificationResult::factory()->forBuild($modVersion->builds()->first())->create([
        'status' => VerificationStatus::Pending,
    ]);

    expect(fn () => new RunVerificationJob($result)->handle(resolve(DownloadSafetyService::class)))
        ->toThrow(VerificationInterruptedException::class);

    $result->refresh();

    expect($result->status)->toBe(VerificationStatus::Error)
        ->and($result->archive_ok)->toBeNull()
        ->and($result->failure_reason)->toContain('schema version');
});

it('sanitizes malformed and unknown-status checks from the container', function (): void {
    Http::fake(fn ($request) => $request->method() === 'HEAD'
        ? Http::response('', 200, ['Content-Type' => 'application/octet-stream', 'Content-Length' => '1000'])
        : Http::response("PK\x03\x04fake-archive-content", 200)
    );

    $output = json_encode([
        'schema_version' => 2,
        'checks_version' => '1',
        'sha256' => 'abc',
        'archive' => ['file_tree' => [], 'file_tree_truncated' => false, 'symlinks_removed' => 0],
        'checks' => [
            ['name' => 'archive_extraction', 'status' => 'passed', 'report_only' => false, 'message' => null, 'data' => []],
            'not-an-array',
            ['name' => 'mystery', 'status' => 'weird', 'report_only' => true, 'message' => null, 'data' => []],
        ],
        'error' => null,
    ]);

    Process::fake([
        'docker run *' => Process::result(output: $output),
        'docker rm *' => Process::result(output: ''),
    ]);

    $mod = Mod::factory()->for(User::factory(), 'owner')->create();
    $modVersion = ModVersion::factory()->for($mod)->create(['link' => 'https://example.com/mod.zip']);

    $result = VerificationResult::factory()->forBuild($modVersion->builds()->first())->create([
        'status' => VerificationStatus::Pending,
    ]);

    new RunVerificationJob($result)->handle(resolve(DownloadSafetyService::class));

    $result->refresh();

    // The string entry is dropped; the unknown status resolves to a failure, but it is report-only so the run passes.
    expect($result->checks)->toHaveCount(3);
    expect($result->checks[1])->toMatchArray(['name' => 'mystery', 'status' => 'failed'])
        ->and($result->status)->toBe(VerificationStatus::Passed);
});

it('passes the mod version and guid to the container', function (): void {
    Http::fake(fn ($request) => $request->method() === 'HEAD'
        ? Http::response('', 200, ['Content-Type' => 'application/octet-stream', 'Content-Length' => '1000'])
        : Http::response("PK\x03\x04fake-archive-content", 200)
    );

    Process::fake([
        'docker run *' => Process::result(output: passingContainerOutput()),
        'docker rm *' => Process::result(output: ''),
    ]);

    $mod = Mod::factory()->for(User::factory(), 'owner')->create(['guid' => 'com.example.testmod']);
    $modVersion = ModVersion::factory()->for($mod)->create([
        'link' => 'https://example.com/mod.zip',
        'version' => '2.4.6',
    ]);

    $result = VerificationResult::factory()->forBuild($modVersion->builds()->first())->create([
        'status' => VerificationStatus::Pending,
    ]);

    new RunVerificationJob($result)->handle(resolve(DownloadSafetyService::class));

    Process::assertRan(fn ($process): bool => is_string($process->command)
        && str_contains($process->command, "-e MOD_VERSION='2.4.6'")
        && str_contains($process->command, "-e MOD_GUID='com.example.testmod'"));
});

it('passes an empty guid to the container for addon versions', function (): void {
    Http::fake(fn ($request) => $request->method() === 'HEAD'
        ? Http::response('', 200, ['Content-Type' => 'application/octet-stream', 'Content-Length' => '1000'])
        : Http::response("PK\x03\x04fake-archive-content", 200)
    );

    Process::fake([
        'docker run *' => Process::result(output: passingContainerOutput()),
        'docker rm *' => Process::result(output: ''),
    ]);

    $addonVersion = AddonVersion::factory()->create(['link' => 'https://example.com/addon.zip']);

    $result = VerificationResult::factory()->forAddonVersion($addonVersion)->create([
        'status' => VerificationStatus::Pending,
    ]);

    new RunVerificationJob($result)->handle(resolve(DownloadSafetyService::class));

    Process::assertRan(fn ($process): bool => is_string($process->command)
        && str_contains($process->command, "-e MOD_GUID=''"));
});

it('stores the dll guid and version check results and fails the run', function (): void {
    Http::fake(fn ($request) => $request->method() === 'HEAD'
        ? Http::response('', 200, ['Content-Type' => 'application/octet-stream', 'Content-Length' => '1000'])
        : Http::response("PK\x03\x04fake-archive-content", 200)
    );

    $finding = [
        'path' => 'BepInEx/plugins/TestMod/TestMod.dll',
        'kind' => 'client',
        'guid' => 'com.other.mod',
        'name' => 'Test Mod',
        'version' => '1.0.0',
        'guid_matched' => false,
    ];

    $output = json_encode([
        'schema_version' => 2,
        'checks_version' => '2',
        'sha256' => 'abc',
        'archive' => ['file_tree' => ['BepInEx/plugins/TestMod/TestMod.dll'], 'file_tree_truncated' => false, 'symlinks_removed' => 0],
        'checks' => [
            ['name' => 'archive_extraction', 'status' => 'passed', 'report_only' => false, 'message' => null, 'data' => []],
            ['name' => 'dll_guid_match', 'status' => 'failed', 'report_only' => false, 'message' => "No client mod declares the mod's GUID (com.example.testmod); found: com.other.mod.", 'data' => ['expected_guid' => 'com.example.testmod', 'findings' => [$finding]]],
            ['name' => 'dll_version_match', 'status' => 'failed', 'report_only' => false, 'message' => "No DLL in the archive declares the mod's GUID (com.example.testmod), so the published version (2.4.6) could not be verified.", 'data' => ['expected_version' => '2.4.6', 'mod_guid' => 'com.example.testmod', 'findings' => [$finding]]],
        ],
        'error' => null,
    ]);

    Process::fake([
        'docker run *' => Process::result(output: $output),
        'docker rm *' => Process::result(output: ''),
    ]);

    $mod = Mod::factory()->for(User::factory(), 'owner')->create(['guid' => 'com.example.testmod']);
    $modVersion = ModVersion::factory()->for($mod)->create([
        'link' => 'https://example.com/mod.zip',
        'version' => '2.4.6',
    ]);

    $result = VerificationResult::factory()->forBuild($modVersion->builds()->first())->create([
        'status' => VerificationStatus::Pending,
    ]);

    new RunVerificationJob($result)->handle(resolve(DownloadSafetyService::class));

    $result->refresh();

    expect($result->status)->toBe(VerificationStatus::Failed)
        ->and($result->archive_ok)->toBeFalse()
        ->and($result->checks)->toHaveCount(4)
        ->and($result->checks[1])->toMatchArray(['name' => 'dll_guid_match', 'status' => 'failed'])
        ->and($result->checks[1]['report_only'])->toBeFalse()
        ->and($result->checks[1]['data']['expected_guid'])->toBe('com.example.testmod')
        ->and($result->checks[1]['data']['findings'][0]['guid'])->toBe('com.other.mod')
        ->and($result->checks[2]['name'])->toBe('dll_version_match')
        ->and($result->checks[2]['report_only'])->toBeFalse()
        ->and($result->checks[2]['data']['expected_version'])->toBe('2.4.6')
        ->and($result->checks_version)->toBe('2');
});

it('passes the spt generation to the container', function (string $constraint, string $generation): void {
    Http::fake(fn ($request) => $request->method() === 'HEAD'
        ? Http::response('', 200, ['Content-Type' => 'application/octet-stream', 'Content-Length' => '1000'])
        : Http::response("PK\x03\x04fake-archive-content", 200)
    );

    Process::fake([
        'docker run *' => Process::result(output: passingContainerOutput()),
        'docker rm *' => Process::result(output: ''),
    ]);

    $mod = Mod::factory()->for(User::factory(), 'owner')->create();
    $modVersion = ModVersion::factory()->for($mod)->create([
        'link' => 'https://example.com/mod.zip',
        'spt_version_constraint' => $constraint,
    ]);

    $result = VerificationResult::factory()->forBuild($modVersion->builds()->first())->create([
        'status' => VerificationStatus::Pending,
    ]);

    new RunVerificationJob($result)->handle(resolve(DownloadSafetyService::class));

    Process::assertRan(fn ($process): bool => is_string($process->command)
        && str_contains($process->command, sprintf("-e SPT_GENERATION='%s'", $generation)));
})->with([
    '4.0.x constraint' => ['~4.0.0', '4.0'],
    '4.1 and newer constraint' => ['>=4.1.0', '4.1'],
    'constraint spanning both generations' => ['>=4.0.0', 'mixed'],
    'legacy constraint' => ['<4.0.0', 'unknown'],
]);

it('verifies a version hidden by the published scope with its real inputs', function (?CarbonInterface $publishedAt): void {
    Http::fake(fn ($request) => $request->method() === 'HEAD'
        ? Http::response('', 200, ['Content-Type' => 'application/octet-stream', 'Content-Length' => '1000'])
        : Http::response("PK\x03\x04fake-archive-content", 200)
    );

    Process::fake([
        'docker run *' => Process::result(output: passingContainerOutput()),
        'docker rm *' => Process::result(output: ''),
    ]);

    $mod = Mod::factory()->for(User::factory(), 'owner')->create(['guid' => 'com.example.draftmod']);
    $modVersion = ModVersion::factory()->for($mod)->create([
        'link' => 'https://example.com/mod.zip',
        'version' => '1.2.3',
        'spt_version_constraint' => '~4.1.0',
        'published_at' => $publishedAt,
    ]);

    $result = VerificationResult::factory()->forBuild($modVersion->builds()->first())->create([
        'status' => VerificationStatus::Pending,
    ]);

    new RunVerificationJob($result)->handle(resolve(DownloadSafetyService::class));

    Process::assertRan(fn ($process): bool => is_string($process->command)
        && str_contains($process->command, "-e MOD_VERSION='1.2.3'")
        && str_contains($process->command, "-e MOD_GUID='com.example.draftmod'")
        && str_contains($process->command, "-e SPT_GENERATION='4.1'"));

    $stored = ModVersion::query()->withoutGlobalScopes()->findOrFail($modVersion->id);
    expect($stored->verification_status)->toBe(VerificationStatus::Passed)
        ->and($stored->last_verified_at)->not->toBeNull();
})->with([
    'draft' => [null],
    'future-dated' => [fn () => now()->addWeek()],
]);

it('stores the status on a draft addon version', function (): void {
    Http::fake(fn ($request) => $request->method() === 'HEAD'
        ? Http::response('', 200, ['Content-Type' => 'application/octet-stream', 'Content-Length' => '1000'])
        : Http::response("PK\x03\x04fake-archive-content", 200)
    );

    Process::fake([
        'docker run *' => Process::result(output: passingContainerOutput()),
        'docker rm *' => Process::result(output: ''),
    ]);

    $addonVersion = AddonVersion::factory()->create(['link' => 'https://example.com/addon.zip', 'published_at' => null]);

    $result = VerificationResult::factory()->forAddonVersion($addonVersion)->create([
        'status' => VerificationStatus::Pending,
    ]);

    new RunVerificationJob($result)->handle(resolve(DownloadSafetyService::class));

    $stored = AddonVersion::query()->withoutGlobalScopes()->findOrFail($addonVersion->id);
    expect($stored->verification_status)->toBe(VerificationStatus::Passed);
});

it('passes an unknown spt generation to the container for addon versions', function (): void {
    Http::fake(fn ($request) => $request->method() === 'HEAD'
        ? Http::response('', 200, ['Content-Type' => 'application/octet-stream', 'Content-Length' => '1000'])
        : Http::response("PK\x03\x04fake-archive-content", 200)
    );

    Process::fake([
        'docker run *' => Process::result(output: passingContainerOutput()),
        'docker rm *' => Process::result(output: ''),
    ]);

    $addonVersion = AddonVersion::factory()->create(['link' => 'https://example.com/addon.zip']);

    $result = VerificationResult::factory()->forAddonVersion($addonVersion)->create([
        'status' => VerificationStatus::Pending,
    ]);

    new RunVerificationJob($result)->handle(resolve(DownloadSafetyService::class));

    Process::assertRan(fn ($process): bool => is_string($process->command)
        && str_contains($process->command, "-e SPT_GENERATION='unknown'"));
});

it('verifies two builds of one version independently', function (): void {
    Queue::fake();

    $mod = Mod::factory()->for(User::factory(), 'owner')->create();
    $version = ModVersion::factory()->for($mod)->create(['spt_version_constraint' => '~4.0.0']);
    $first = $version->builds()->first();
    $second = ModVersionBuild::factory()->for($version, 'modVersion')->create(['spt_version_constraint' => '~4.1.0']);

    $firstResult = VerificationResult::dispatchFor($first, VerificationTrigger::Manual);
    $secondResult = VerificationResult::dispatchFor($second, VerificationTrigger::Manual);

    expect($firstResult->download_url)->toBe($first->link)
        ->and($secondResult->download_url)->toBe($second->link)
        ->and(new RunVerificationJob($firstResult)->uniqueId())->toBe('result:'.$firstResult->id)
        ->and(new RunVerificationJob($secondResult)->uniqueId())->toBe('result:'.$secondResult->id);

    Queue::assertPushed(RunVerificationJob::class, 2);
});

it('derives SPT_GENERATION from the build range', function (): void {
    Http::fake(fn ($request) => $request->method() === 'HEAD'
        ? Http::response('', 200, ['Content-Type' => 'application/octet-stream', 'Content-Length' => '1000'])
        : Http::response("PK\x03\x04fake-archive-content", 200)
    );

    Process::fake([
        'docker run *' => Process::result(output: passingContainerOutput()),
        'docker rm *' => Process::result(output: ''),
    ]);

    $mod = Mod::factory()->for(User::factory(), 'owner')->create();
    $version = ModVersion::factory()->for($mod)->create(['link' => 'https://example.com/spt40.zip', 'spt_version_constraint' => '~4.0.0']);
    $second = ModVersionBuild::factory()->for($version, 'modVersion')->create(['link' => 'https://example.com/spt41.zip', 'spt_version_constraint' => '~4.1.0']);

    foreach ([$version->builds()->first(), $second] as $build) {
        new RunVerificationJob(VerificationResult::factory()->forBuild($build)->create())->handle(resolve(DownloadSafetyService::class));
    }

    Process::assertRan(fn ($process): bool => is_string($process->command)
        && str_contains($process->command, "-e SPT_GENERATION='4.0'"));
    Process::assertRan(fn ($process): bool => is_string($process->command)
        && str_contains($process->command, "-e SPT_GENERATION='4.1'"));
});

it('writes the result status to the build and mirrors the default build onto the version', function (): void {
    Http::fake(fn ($request) => $request->method() === 'HEAD'
        ? Http::response('', 200, ['Content-Type' => 'application/octet-stream', 'Content-Length' => '1000'])
        : Http::response("PK\x03\x04fake-archive-content", 200)
    );

    Process::fake([
        'docker run *' => Process::result(output: passingContainerOutput()),
        'docker rm *' => Process::result(output: ''),
    ]);

    $mod = Mod::factory()->for(User::factory(), 'owner')->create();
    $version = ModVersion::factory()->for($mod)->create(['link' => 'https://example.com/spt40.zip', 'spt_version_constraint' => '~4.0.0']);
    $default = $version->builds()->first();
    $second = ModVersionBuild::factory()->for($version, 'modVersion')->create(['link' => 'https://example.com/spt41.zip', 'spt_version_constraint' => '~4.1.0']);

    new RunVerificationJob(VerificationResult::factory()->forBuild($second)->create())->handle(resolve(DownloadSafetyService::class));

    expect($second->refresh()->verification_status)->toBe(VerificationStatus::Passed)
        ->and($default->refresh()->verification_status)->toBeNull()
        ->and($version->refresh()->verification_status)->toBeNull();

    new RunVerificationJob(VerificationResult::factory()->forBuild($default)->create())->handle(resolve(DownloadSafetyService::class));

    expect($default->refresh()->verification_status)->toBe(VerificationStatus::Passed)
        ->and($version->refresh())
        ->verification_status->toBe(VerificationStatus::Passed)
        ->last_verified_at->not->toBeNull();
});

it('still completes a result created without a build', function (): void {
    Http::fake(fn ($request) => $request->method() === 'HEAD'
        ? Http::response('', 200, ['Content-Type' => 'application/octet-stream', 'Content-Length' => '1000'])
        : Http::response("PK\x03\x04fake-archive-content", 200)
    );

    Process::fake([
        'docker run *' => Process::result(output: passingContainerOutput()),
        'docker rm *' => Process::result(output: ''),
    ]);

    $mod = Mod::factory()->for(User::factory(), 'owner')->create();
    $version = ModVersion::factory()->for($mod)->create(['link' => 'https://example.com/mod.zip', 'spt_version_constraint' => '~4.1.0']);
    $result = VerificationResult::factory()->forModVersion($version)->create(['mod_version_build_id' => null]);

    new RunVerificationJob($result)->handle(resolve(DownloadSafetyService::class));

    expect($result->refresh()->status)->toBe(VerificationStatus::Passed)
        ->and($version->refresh()->verification_status)->toBe(VerificationStatus::Passed)
        ->and($version->builds()->first()->verification_status)->toBeNull();

    Process::assertRan(fn ($process): bool => is_string($process->command)
        && str_contains($process->command, "-e SPT_GENERATION='4.1'"));
});

it('releases a held build when it passes', function (): void {
    config()->set('verification.auto_enabled', true);
    Queue::fake([RunVerificationJob::class]);
    fakeArchiveCheck(passingContainerOutput());

    $build = onlyBuild();
    $result = VerificationResult::query()->sole();

    expect($build->isHeld())->toBeTrue();

    new RunVerificationJob($result)->handle(resolve(DownloadSafetyService::class));

    expect($build->fresh())
        ->held_at->toBeNull()
        ->verification_status->toBe(VerificationStatus::Passed)
        ->and(ModVersion::query()->whereKey($build->mod_version_id)->exists())->toBeTrue()
        ->and(array_column($result->fresh()->checks, 'status', 'name'))->toHaveKey('virustotal_match', 'passed')
        ->and($result->fresh()->details['checked'])->toEqual([
            'link' => 'https://example.com/mod.zip',
            'virus_total' => hash('sha256', "PK\x03\x04fake-archive-content"),
            'version' => '1.0.0',
            'guid' => $build->modVersion->mod->guid,
            'spt_generation' => '4.0',
        ]);
});

it('records what it compares the file with before every download', function (): void {
    config()->set('verification.auto_enabled', true);
    Queue::fake([RunVerificationJob::class]);
    Process::fake([
        'docker run *' => Process::result(output: passingContainerOutput()),
        'docker rm *' => Process::result(output: ''),
    ]);

    $build = onlyBuild();
    $oldGuid = $build->modVersion->mod->guid;
    $result = VerificationResult::query()->sole();

    /** @var list<VerificationResult> $atRequest */
    $atRequest = [];

    Http::fake(function ($request) use ($result, &$atRequest) {
        if ($request->method() === 'GET') {
            return Http::response("PK\x03\x04fake-archive-content", 200);
        }

        $atRequest[] = $result->fresh();

        return count($atRequest) === 1
            ? Http::response('', 503)
            : Http::response('', 200, ['Content-Type' => 'application/octet-stream', 'Content-Length' => '1000']);
    });

    expect(fn () => new RunVerificationJob($result)->withFakeQueueInteractions()->handle(resolve(DownloadSafetyService::class)))
        ->toThrow(VerificationInterruptedException::class);

    $build->modVersion->mod->update(['guid' => 'com.example.renamed']);

    new RunVerificationJob($result->fresh())->handle(resolve(DownloadSafetyService::class));

    expect($atRequest)->toHaveCount(2)
        ->and($atRequest[0]->status)->toBe(VerificationStatus::Running)
        ->and($atRequest[0]->details['checked']['guid'])->toBe($oldGuid)
        ->and($atRequest[1]->details['checked']['guid'])->toBe('com.example.renamed')
        ->and($build->fresh()->isHeld())->toBeFalse()
        ->and(VerificationResult::query()->count())->toBe(1);
});

it('does not publish a new link when the old file passes', function (): void {
    config()->set('verification.auto_enabled', true);
    Queue::fake([RunVerificationJob::class]);

    $build = onlyBuild();
    $oldResult = VerificationResult::query()->sole();

    fakeArchiveCheck(function () use ($build) {
        $build->fresh()->update(['link' => 'https://example.com/v2.zip']);

        return Process::result(output: passingContainerOutput());
    });

    new RunVerificationJob($oldResult)->handle(resolve(DownloadSafetyService::class));

    $newResult = VerificationResult::query()->whereKeyNot($oldResult->id)->sole();

    expect($oldResult->fresh()->status)->toBe(VerificationStatus::Passed)
        ->and($build->fresh())
        ->held_at->not->toBeNull()
        ->verification_status->toBeNull()
        ->and($newResult)
        ->status->toBe(VerificationStatus::Pending)
        ->download_url->toBe('https://example.com/v2.zip');

    Queue::assertPushed(RunVerificationJob::class, fn (RunVerificationJob $job): bool => $job->verificationResult->is($newResult));
});

it('hides a live build when its file was replaced by one that fails', function (): void {
    $build = onlyBuild();
    VerificationResult::factory()->forBuild($build)->passed()->create(['downloaded_sha256' => str_repeat('a', 64)]);
    $result = VerificationResult::factory()->forBuild($build)->create();

    config()->set('verification.auto_enabled', true);
    fakeArchiveCheck(failingContainerOutput());

    new RunVerificationJob($result)->handle(resolve(DownloadSafetyService::class));

    expect($build->fresh())
        ->held_at->not->toBeNull()
        ->verification_status->toBe(VerificationStatus::Failed)
        ->and(ModVersion::query()->whereKey($build->mod_version_id)->exists())->toBeFalse();
});

it('hides a live addon version when its file was replaced by one that fails', function (): void {
    $addonVersion = AddonVersion::factory()->create(['link' => 'https://example.com/addon.zip']);
    VerificationResult::factory()->forAddonVersion($addonVersion)->passed()->create(['downloaded_sha256' => str_repeat('a', 64)]);
    $result = VerificationResult::factory()->forAddonVersion($addonVersion)->create();

    config()->set('verification.auto_enabled', true);
    fakeArchiveCheck(failingContainerOutput(), ['ETag' => '"get"']);

    new RunVerificationJob($result)->handle(resolve(DownloadSafetyService::class));

    expect($addonVersion->fresh())
        ->held_at->not->toBeNull()
        ->verification_status->toBe(VerificationStatus::Failed)
        ->etag->toBe('"get"')
        ->and(AddonVersion::query()->whereKey($addonVersion->id)->exists())->toBeFalse();
});

it('publishes a build again when its replaced file passes', function (): void {
    $build = onlyBuild();
    VerificationResult::factory()->forBuild($build)->failed()->create(['downloaded_sha256' => str_repeat('a', 64)]);
    $result = VerificationResult::factory()->forBuild($build)->create();
    $heldDuringCheck = null;

    config()->set('verification.auto_enabled', true);
    fakeArchiveCheck(function () use ($build, &$heldDuringCheck) {
        $heldDuringCheck = $build->fresh()->isHeld();

        return Process::result(output: passingContainerOutput());
    });

    new RunVerificationJob($result)->handle(resolve(DownloadSafetyService::class));

    expect($heldDuringCheck)->toBeTrue()
        ->and($build->fresh())
        ->held_at->toBeNull()
        ->verification_status->toBe(VerificationStatus::Passed)
        ->and(ModVersion::query()->whereKey($build->mod_version_id)->exists())->toBeTrue();
});

it('keeps a live build public when the file is the same', function (): void {
    $build = onlyBuild(['etag' => '"old"']);
    VerificationResult::factory()->forBuild($build)->passed()->create([
        'downloaded_sha256' => hash('sha256', "PK\x03\x04fake-archive-content"),
    ]);
    $result = VerificationResult::factory()->forBuild($build)->create();
    $heldDuringCheck = null;

    config()->set('verification.auto_enabled', true);
    fakeArchiveCheck(function () use ($build, &$heldDuringCheck) {
        $heldDuringCheck = $build->fresh()->isHeld();

        return Process::result(output: failingContainerOutput());
    }, ['ETag' => '"new"']);

    new RunVerificationJob($result)->handle(resolve(DownloadSafetyService::class));

    expect($heldDuringCheck)->toBeFalse()
        ->and($build->fresh())
        ->held_at->toBeNull()
        ->verification_status->toBe(VerificationStatus::Failed)
        ->and(ModVersion::query()->whereKey($build->mod_version_id)->exists())->toBeTrue();
});

it('does not mistake the file of an older link for a replaced one', function (): void {
    $build = onlyBuild();
    VerificationResult::factory()->forBuild($build)->passed()->create([
        'download_url' => 'https://example.com/old.zip',
        'downloaded_sha256' => str_repeat('a', 64),
    ]);
    $result = VerificationResult::factory()->forBuild($build)->create();

    config()->set('verification.auto_enabled', true);
    fakeArchiveCheck(failingContainerOutput());

    new RunVerificationJob($result)->handle(resolve(DownloadSafetyService::class));

    expect($build->fresh()->isHeld())->toBeFalse();
});

it('does not hold a live build with no earlier file to compare', function (): void {
    $build = onlyBuild();
    VerificationResult::factory()->forBuild($build)->errored()->create();
    $result = VerificationResult::factory()->forBuild($build)->create();

    config()->set('verification.auto_enabled', true);
    fakeArchiveCheck(failingContainerOutput());

    new RunVerificationJob($result)->handle(resolve(DownloadSafetyService::class));

    expect($build->fresh())
        ->held_at->toBeNull()
        ->verification_status->toBe(VerificationStatus::Failed);
});

it('does not hold a replaced file while automatic checks are off', function (): void {
    $build = onlyBuild();
    VerificationResult::factory()->forBuild($build)->passed()->create(['downloaded_sha256' => str_repeat('a', 64)]);
    $result = VerificationResult::factory()->forBuild($build)->create();

    fakeArchiveCheck(failingContainerOutput());

    new RunVerificationJob($result)->handle(resolve(DownloadSafetyService::class));

    expect($build->fresh())
        ->held_at->toBeNull()
        ->verification_status->toBe(VerificationStatus::Failed);
});

it('remembers the size, ETag and date of the first file it downloads', function (array $known, array $headers, array $stored): void {
    $build = onlyBuild($known);
    $result = VerificationResult::factory()->forBuild($build)->create();
    fakeArchiveCheck(passingContainerOutput(), $headers);

    new RunVerificationJob($result)->handle(resolve(DownloadSafetyService::class));

    expect($build->fresh()->only(['content_length', 'etag', 'last_modified_header']))->toBe($stored)
        ->and($build->modVersion->fresh()->only(['content_length', 'etag', 'last_modified_header']))->toBe($stored);
})->with([
    'nothing known yet' => [
        ['content_length' => 1000],
        ['ETag' => '"get"', 'Last-Modified' => 'Tue, 01 Dec 2026 10:00:00 GMT'],
        ['content_length' => 24, 'etag' => '"get"', 'last_modified_header' => 'Tue, 01 Dec 2026 10:00:00 GMT'],
    ],
    'already known' => [
        ['content_length' => 1000, 'etag' => '"head"'],
        ['ETag' => '"get"', 'Last-Modified' => 'Tue, 01 Dec 2026 10:00:00 GMT'],
        ['content_length' => 1000, 'etag' => '"head"', 'last_modified_header' => null],
    ],
    'host sends neither header, size unknown' => [
        [],
        [],
        ['content_length' => 24, 'etag' => null, 'last_modified_header' => null],
    ],
    'host sends neither header, size known' => [
        ['content_length' => 1000],
        [],
        ['content_length' => 1000, 'etag' => null, 'last_modified_header' => null],
    ],
    'header too long to store' => [
        [],
        ['ETag' => '"'.str_repeat('x', 300).'"'],
        ['content_length' => 24, 'etag' => null, 'last_modified_header' => null],
    ],
]);

it('stays running until the last attempt fails', function (): void {
    Http::fake(['*' => Http::response('', 503)]);

    $build = onlyBuild();
    $result = VerificationResult::factory()->forBuild($build)->create();

    $attempt = function (int $number) use ($result): void {
        $job = new RunVerificationJob($result->fresh())->withFakeQueueInteractions();
        $job->job->attempts = $number;
        $job->handle(resolve(DownloadSafetyService::class));
    };

    expect(fn () => $attempt(1))->toThrow(VerificationInterruptedException::class)
        ->and($result->fresh())
        ->status->toBe(VerificationStatus::Running)
        ->completed_at->toBeNull()
        ->and($build->fresh()->verification_status)->toBeNull()
        ->and(fn () => $attempt(2))->toThrow(VerificationInterruptedException::class)
        ->and($result->fresh())->status->toBe(VerificationStatus::Error)->failure_reason->toContain('HTTP 503')
        ->and($build->fresh()->verification_status)->toBe(VerificationStatus::Error);
});

it('records the error on the build when the job fails in another process', function (): void {
    $build = onlyBuild();
    $checked = resolve(BuildHoldService::class)->fingerprint($build);
    $result = VerificationResult::factory()->forBuild($build)->running()->create(['details' => ['checked' => $checked]]);

    new RunVerificationJob($result->fresh())->failed(new RuntimeException('Worker killed'));

    expect($result->fresh())
        ->status->toBe(VerificationStatus::Error)
        ->failure_reason->toBe('Worker killed')
        ->details->toEqual(['checked' => $checked])
        ->and($build->fresh()->verification_status)->toBe(VerificationStatus::Error);
});

it('can queue a new check while an earlier job waits for its retry', function (): void {
    Queue::fake([RunVerificationJob::class]);
    $build = onlyBuild();

    VerificationResult::dispatchFor($build, VerificationTrigger::Manual)
        ->update(['status' => VerificationStatus::Error]);

    expect(VerificationResult::dispatchFor($build, VerificationTrigger::Manual))->toBeInstanceOf(VerificationResult::class);

    Queue::assertPushed(RunVerificationJob::class, 2);
});

describe('VirusTotal links', function (): void {
    beforeEach(function (): void {
        Queue::fake([RunVerificationJob::class]);
    });

    it('keeps a build held when its links do not match', function (): void {
        config()->set('verification.auto_enabled', true);
        fakeArchiveCheck(passingContainerOutput(runnableFiles: [['path' => 'mod.dll', 'sha256' => str_repeat('a', 64)]]));

        $build = onlyBuild(linkedScan: str_repeat('b', 64));
        $result = VerificationResult::query()->sole();

        new RunVerificationJob($result)->handle(resolve(DownloadSafetyService::class));

        expect($build->fresh())
            ->held_at->not->toBeNull()
            ->verification_status->toBe(VerificationStatus::Failed)
            ->and($result->fresh())
            ->status->toBe(VerificationStatus::Failed)
            ->failure_reason->toBe('virustotal_match: None of the links is a scan of this file. Scan the archive your download link serves, or link a scan of every DLL and EXE in it.')
            ->and(array_column($result->fresh()->checks, 'status', 'name'))->toBe(['archive_extraction' => 'passed', 'virustotal_match' => 'failed']);
    });

    it('keeps an addon version held when its links do not match', function (): void {
        config()->set('verification.auto_enabled', true);
        fakeArchiveCheck(passingContainerOutput());

        $addonVersion = AddonVersion::factory()->create(['link' => 'https://example.com/addon.zip']);
        $result = VerificationResult::query()->where('verifiable_type', AddonVersion::class)->sole();

        new RunVerificationJob($result)->handle(resolve(DownloadSafetyService::class));

        expect($addonVersion->fresh())
            ->held_at->not->toBeNull()
            ->verification_status->toBe(VerificationStatus::Failed)
            ->and($result->fresh()->failure_reason)->toContain('None of the links is a scan of this file.');
    });

    it('skips the comparison for a live build and says why', function (): void {
        $build = onlyBuild(linkedScan: str_repeat('b', 64));
        $result = VerificationResult::factory()->forBuild($build)->create();

        config()->set('verification.auto_enabled', true);
        fakeArchiveCheck(passingContainerOutput());

        new RunVerificationJob($result)->handle(resolve(DownloadSafetyService::class));

        expect($build->fresh())
            ->held_at->toBeNull()
            ->verification_status->toBe(VerificationStatus::Passed)
            ->and(array_column($result->fresh()->checks, 'message', 'name'))->toBe([
                'archive_extraction' => null,
                'virustotal_match' => 'Only new or changed uploads are compared with their VirusTotal links, before they go public.',
            ])
            ->and(array_column($result->fresh()->checks, 'status', 'name'))->toHaveKey('virustotal_match', 'skipped');
    });

    it('hides a live build whose replaced file no longer matches its links', function (): void {
        $build = onlyBuild(linkedScan: str_repeat('a', 64));
        VerificationResult::factory()->forBuild($build)->passed()->create(['downloaded_sha256' => str_repeat('a', 64)]);
        $result = VerificationResult::factory()->forBuild($build)->create();

        config()->set('verification.auto_enabled', true);
        fakeArchiveCheck(passingContainerOutput());

        new RunVerificationJob($result)->handle(resolve(DownloadSafetyService::class));

        expect($build->fresh())
            ->held_at->not->toBeNull()
            ->verification_status->toBe(VerificationStatus::Failed)
            ->and($result->fresh()->failure_reason)->toContain('None of the links is a scan of this file.');
    });

    it('retries when VirusTotal is down', function (): void {
        config()->set('verification.auto_enabled', true);
        config()->set('services.virustotal.api_key', 'test-key');
        Http::fake(['www.virustotal.com/*' => Http::response('', 503)]);
        fakeArchiveCheck(passingContainerOutput());

        $build = onlyBuild();
        $result = VerificationResult::query()->sole();

        expect(fn () => new RunVerificationJob($result)->handle(resolve(DownloadSafetyService::class)))
            ->toThrow(VerificationInterruptedException::class, 'VirusTotal answered HTTP 503')
            ->and($build->fresh())
            ->held_at->not->toBeNull()
            ->verification_status->toBe(VerificationStatus::Error)
            ->and($result->fresh()->status)->toBe(VerificationStatus::Error);
    });

    it('keeps a build held when the container passes it without reporting its archive', function (): void {
        config()->set('verification.auto_enabled', true);
        fakeArchiveCheck((string) json_encode([...json_decode(passingContainerOutput(), true), 'archive' => null]));

        $build = onlyBuild(linkedScan: str_repeat('b', 64));
        $result = VerificationResult::query()->sole();

        expect(fn () => new RunVerificationJob($result)->handle(resolve(DownloadSafetyService::class)))
            ->toThrow(VerificationInterruptedException::class)
            ->and($build->fresh()->isHeld())->toBeTrue();
    });
});
