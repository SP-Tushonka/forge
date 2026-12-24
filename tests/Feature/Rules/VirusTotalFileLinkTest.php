<?php

declare(strict_types=1);

use App\Models\VirusTotalLink;
use App\Rules\VirusTotalFileLink;
use Illuminate\Support\Facades\Validator;

/**
 * @param  list<string>  $savedUrls
 */
function virusTotalLinkError(string $url, array $savedUrls = []): string
{
    return Validator::make(['url' => $url], ['url' => [new VirusTotalFileLink($savedUrls)]])->errors()->first('url');
}

it('reads the hash of a file scan', function (string $path): void {
    $url = 'https://www.virustotal.com/gui/file/'.$path;

    expect(VirusTotalLink::sha256FromUrl($url))->toBe(str_repeat('ab', 32))
        ->and(virusTotalLinkError($url))->toBeEmpty();
})->with([
    'plain' => [str_repeat('ab', 32)],
    'capitals' => [str_repeat('AB', 32)],
    'closing slash' => [str_repeat('ab', 32).'/'],
    'tab' => [str_repeat('ab', 32).'/detection'],
    'query' => [str_repeat('ab', 32).'?nocache=1'],
    'fragment' => [str_repeat('ab', 32).'#details'],
]);

it('refuses links that are not a finished file scan', function (string $url): void {
    expect(VirusTotalLink::sha256FromUrl($url))->toBeNull()
        ->and(virusTotalLinkError($url))
        ->toBe('Link to the finished scan of your file. The address looks like https://www.virustotal.com/gui/file/ followed by 64 characters.');
})->with([
    'running scan' => ['https://www.virustotal.com/gui/file-analysis/'.str_repeat('a', 64)],
    'web address scan' => ['https://www.virustotal.com/gui/url/'.str_repeat('a', 64)],
    '63 characters' => ['https://www.virustotal.com/gui/file/'.str_repeat('a', 63)],
    '65 characters' => ['https://www.virustotal.com/gui/file/'.str_repeat('a', 65)],
    'not a hash' => ['https://www.virustotal.com/gui/file/'.str_repeat('z', 64)],
    'no TLS' => ['http://www.virustotal.com/gui/file/'.str_repeat('a', 64)],
    'other host' => ['https://example.com/?https://www.virustotal.com/gui/file/'.str_repeat('a', 64)],
    'no address' => ['test'],
]);

it('accepts a link that is already saved', function (): void {
    $url = 'https://www.virustotal.com/gui/file-analysis/abc123';

    expect(virusTotalLinkError($url, [$url]))->toBeEmpty()
        ->and(virusTotalLinkError($url.'4', [$url]))->not->toBeEmpty();
});
