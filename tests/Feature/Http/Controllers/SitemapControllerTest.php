<?php

declare(strict_types=1);

use App\Models\Addon;
use App\Models\AddonVersion;
use App\Models\Mod;
use App\Models\ModList;
use App\Models\ModVersion;
use App\Models\SptVersion;
use App\Models\User;

beforeEach(function (): void {
    SptVersion::factory()->create(['version' => '3.11.4']);
});

/**
 * Create a publicly visible mod: enabled, published, with a published version compatible with the seeded SPT version.
 *
 * @param  array<string, mixed>  $attributes
 */
function publiclyVisibleMod(array $attributes = []): Mod
{
    $mod = Mod::factory()->create($attributes);
    ModVersion::factory()->recycle($mod)->create(['spt_version_constraint' => '3.11.4']);

    return $mod->refresh();
}

it('returns the sitemap index referencing every child sitemap', function (): void {
    $response = $this->get(route('sitemap.index'));

    $response->assertOk()->assertHeader('Content-Type', 'application/xml; charset=UTF-8')->assertSeeHtml('/sitemap-pages.xml')->assertSeeHtml('/sitemap-mods.xml')->assertSeeHtml('/sitemap-addons.xml')->assertSeeHtml('/sitemap-authors.xml')->assertSeeHtml('/sitemap-lists.xml');

    $xml = simplexml_load_string((string) $response->getContent());

    expect($xml)->toBeInstanceOf(SimpleXMLElement::class)
        ->and($xml->getName())->toBe('sitemapindex')
        ->and($xml->sitemap)->toHaveCount(5);
});

it('lists the static and landing pages', function (): void {
    $response = $this->get(route('sitemap.pages'));

    $response->assertOk()->assertSeeHtml(route('home'))->assertSeeHtml(route('mods'))->assertSeeHtml(route('static.contact'))->assertSeeHtml(route('static.terms'));

    $xml = simplexml_load_string((string) $response->getContent());

    expect($xml)->toBeInstanceOf(SimpleXMLElement::class)
        ->and($xml->getName())->toBe('urlset');
});

it('includes publicly visible mods and excludes hidden ones', function (): void {
    $visible = publiclyVisibleMod();
    $disabled = publiclyVisibleMod(['disabled' => true]);

    $unpublished = Mod::factory()->unpublished()->create();
    ModVersion::factory()->recycle($unpublished)->create(['spt_version_constraint' => '3.11.4']);

    $response = $this->get(route('sitemap.mods'));

    $response->assertOk()->assertSeeHtml('/mod/'.$visible->id.'/'.$visible->slug)->assertDontSeeHtml('/mod/'.$disabled->id.'/'.$disabled->slug)->assertDontSeeHtml('/mod/'.$unpublished->id.'/'.$unpublished->slug);
});

it('includes attached published addons and excludes detached or disabled ones', function (): void {
    $visible = Addon::factory()->withVersions()->create();
    $detached = Addon::factory()->withVersions()->create(['detached_at' => now()]);
    $disabled = Addon::factory()->disabled()->withVersions()->create();

    $response = $this->get(route('sitemap.addons'));

    $response->assertOk()->assertSeeHtml('/addon/'.$visible->id.'/'.$visible->slug)->assertDontSeeHtml('/addon/'.$detached->id.'/'.$detached->slug)->assertDontSeeHtml('/addon/'.$disabled->id.'/'.$disabled->slug);
});

it('excludes addons without a published, available version', function (): void {
    $empty = Addon::factory()->create();
    $held = Addon::factory()->create();
    AddonVersion::factory()->recycle($held)->held()->create();
    $scheduled = Addon::factory()->create();
    AddonVersion::factory()->recycle($scheduled)->create(['published_at' => now()->addWeek()]);

    $response = $this->get(route('sitemap.addons'))->assertOk();

    foreach ([$empty, $held, $scheduled] as $addon) {
        $response->assertDontSeeHtml('/addon/'.$addon->id.'/'.$addon->slug);
    }
});

it('includes owners and additional authors of public content but excludes empty and banned profiles', function (): void {
    $owner = User::factory()->create();
    $mod = publiclyVisibleMod(['owner_id' => $owner->id]);

    $coAuthor = User::factory()->create();
    $mod->addCollaborator($coAuthor);

    $withoutContent = User::factory()->create();

    $bannedOwner = User::factory()->create();
    publiclyVisibleMod(['owner_id' => $bannedOwner->id]);
    $bannedOwner->ban();

    $response = $this->get(route('sitemap.authors'));

    $response->assertOk()->assertSeeHtml('/user/'.$owner->id.'/')->assertSeeHtml('/user/'.$coAuthor->id.'/')->assertDontSeeHtml('/user/'.$withoutContent->id.'/')->assertDontSeeHtml('/user/'.$bannedOwner->id.'/');
});

it('includes discoverable public lists and excludes private, hidden, disabled, and default lists', function (): void {
    $public = ModList::factory()->create();
    $private = ModList::factory()->private()->create();
    $hidden = ModList::factory()->hidden()->create();
    $disabled = ModList::factory()->disabled()->create();
    $favourites = ModList::factory()->create(['is_default' => true]);

    $response = $this->get(route('sitemap.lists'));

    $response->assertOk()->assertSeeHtml('/list/'.$public->id.'/'.$public->slug)->assertDontSeeHtml('/list/'.$private->id.'/'.$private->slug)->assertDontSeeHtml('/list/'.$hidden->id.'/'.$hidden->slug)->assertDontSeeHtml('/list/'.$disabled->id.'/'.$disabled->slug)->assertDontSeeHtml('/list/'.$favourites->id.'/'.$favourites->slug);
});

it('forces the public viewpoint so an admin never leaks unpublished mods', function (): void {
    $admin = User::factory()->admin()->create();

    $unpublished = Mod::factory()->unpublished()->create();
    ModVersion::factory()->recycle($unpublished)->create(['spt_version_constraint' => '3.11.4']);

    $this->actingAs($admin)
        ->get(route('sitemap.mods'))->assertOk()->assertDontSeeHtml('/mod/'.$unpublished->id.'/'.$unpublished->slug);
});

it('serves robots.txt with the disallow rule and sitemap directive', function (): void {
    $response = $this->get(route('robots'));

    $response->assertOk()
        ->assertHeader('Content-Type', 'text/plain; charset=UTF-8')
        ->assertSee('Disallow: /mod/download/')
        ->assertSee('Sitemap: '.route('sitemap.index'));
});

it('serves stateless, publicly cacheable responses on every crawler endpoint', function (string $routeName): void {
    config()->set('services.cloudflare.files_pass_secret', 'mysecrettoken');

    $response = $this->get(route($routeName));

    $response->assertOk()
        ->assertHeader('Cache-Control', 'max-age=3600, public, s-maxage=21600')
        ->assertHeader('ETag');

    expect($response->baseResponse->headers->getCookies())->toBeEmpty();
})->with([
    'sitemap.index',
    'sitemap.pages',
    'sitemap.mods',
    'sitemap.addons',
    'sitemap.authors',
    'sitemap.lists',
    'robots',
]);
