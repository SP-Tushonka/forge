<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Models\Addon;
use App\Models\AddonVersion;
use App\Models\Mod;
use App\Models\ModVersion;
use App\Models\ModVersionBuild;
use App\Models\SptVersion;
use App\Policies\AddonPolicy;
use App\Policies\AddonVersionPolicy;
use App\Policies\ModPolicy;
use App\Policies\ModVersionPolicy;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Attributes\Backoff;
use Illuminate\Queue\Attributes\Timeout;
use Illuminate\Queue\Attributes\Tries;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Spatie\DiscordAlerts\Facades\DiscordAlert;
use Throwable;

#[Timeout(120)]
#[Backoff([1, 5, 10])]
#[Tries(3)]
final class SendDiscordNotifications implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    /**
     * Execute the job.
     */
    public function handle(
        ModPolicy $modPolicy,
        ModVersionPolicy $versionPolicy,
        AddonPolicy $addonPolicy,
        AddonVersionPolicy $addonVersionPolicy,
    ): void {
        $modsWebhookConfigured = ! empty(config('discord-alerts.webhook_urls.mods'));
        $addonsWebhookConfigured = ! empty(config('discord-alerts.webhook_urls.addons'));

        if (! $modsWebhookConfigured && ! $addonsWebhookConfigured) {
            return;
        }

        /** @var array<int> */
        $notifiedModIds = [];

        if ($modsWebhookConfigured) {
            // First, handle new mods that haven't sent notification yet
            $mods = Mod::query()
                ->where('discord_notification_sent', false)
                ->where('disabled', false)
                ->with(['owner', 'category', 'license', 'collaborators', 'versions.latestSptVersion'])
                ->get()
                ->filter(fn (Mod $mod): bool => $modPolicy->view(null, $mod));

            foreach ($mods as $mod) {
                try {
                    $this->sendModNotification($mod);

                    // Mark mod as sent
                    $mod->discord_notification_sent = true;
                    $mod->save();

                    // Mark all published versions of this mod, and the builds players can see, as sent to prevent
                    // duplicate version and late-build notifications. A hidden build is posted once it goes public.
                    $publishedVersions = ModVersion::query()
                        ->where('mod_id', $mod->id)
                        ->where('disabled', false)
                        ->whereNotNull('published_at')
                        ->where('published_at', '<=', now());

                    $this->markBuildsSent(ModVersionBuild::query()
                        ->visible()
                        ->whereIn('mod_version_id', $publishedVersions->clone()->select('mod_versions.id'))
                        ->get(['id'])
                        ->map(fn (ModVersionBuild $build): int => $build->id)
                        ->all());
                    $publishedVersions->update(['discord_notification_sent' => true]);

                    $notifiedModIds[] = $mod->id;

                    Log::info('Discord notification sent for mod', ['mod_id' => $mod->id, 'mod_name' => $mod->name]);
                } catch (Throwable $e) {
                    Log::error('Failed to send Discord notification for mod', [
                        'mod_id' => $mod->id,
                        'mod_name' => $mod->name,
                        'error' => $e->getMessage(),
                    ]);
                }
            }

            // Handle new versions for mods that have already sent their initial notification
            $modVersions = ModVersion::query()
                ->where('discord_notification_sent', false)
                ->where('disabled', false)
                ->whereNotIn('mod_id', $notifiedModIds) // Exclude mods just notified
                ->whereHas('mod', function (Builder $query): void {
                    $query->where('discord_notification_sent', true)
                        ->where('disabled', false);
                })
                ->with(['mod', 'sptVersions', 'visibleBuilds.latestSptVersion'])
                ->get()
                ->filter(fn (ModVersion $modVersion): bool => $modPolicy->view(null, $modVersion->mod) && $versionPolicy->view(null, $modVersion));

            // Send individual notifications for each new version
            foreach ($modVersions as $modVersion) {
                try {
                    $this->sendModVersionNotification($modVersion->mod, $modVersion);

                    // Mark this version and the builds its embed lists as sent; a hidden build is posted once it goes
                    // public
                    $modVersion->discord_notification_sent = true;
                    $modVersion->save();
                    $this->markBuildsSent($modVersion->visibleBuilds->modelKeys());

                    Log::info('Discord notification sent for mod version', [
                        'mod_id' => $modVersion->mod->id,
                        'mod_name' => $modVersion->mod->name,
                        'version' => $modVersion->version,
                    ]);
                } catch (Throwable $e) {
                    Log::error('Failed to send Discord notification for mod version', [
                        'mod_id' => $modVersion->mod->id,
                        'version' => $modVersion->version,
                        'error' => $e->getMessage(),
                    ]);
                }
            }

            // Post the builds a version's embed didn't name once players can see them: added later, or hidden then
            $builds = ModVersionBuild::query()
                ->where('discord_notification_sent', false)
                ->where('disabled', false)
                ->whereHas('latestSptVersion')
                ->whereHas('modVersion', fn (Builder $query): Builder => $query
                    ->where('discord_notification_sent', true)
                    ->whereNotNull('published_at')
                    ->where('published_at', '<=', now())
                    ->whereHas('mod', fn (Builder $modQuery): Builder => $modQuery
                        ->where('discord_notification_sent', true)
                        ->where('disabled', false)))
                ->with(['latestSptVersion', 'visibleSptVersions', 'modVersion.mod.owner'])
                ->get()
                ->filter(fn (ModVersionBuild $build): bool => $modPolicy->view(null, $build->modVersion->mod)
                    && $versionPolicy->view(null, $build->modVersion));

            foreach ($builds as $build) {
                try {
                    $this->sendModVersionBuildNotification($build->modVersion->mod, $build->modVersion, $build);

                    $build->discord_notification_sent = true;
                    $build->save(['touch' => false]);

                    Log::info('Discord notification sent for mod version build', [
                        'mod_id' => $build->modVersion->mod->id,
                        'version' => $build->modVersion->version,
                        'build_id' => $build->id,
                    ]);
                } catch (Throwable $e) {
                    Log::error('Failed to send Discord notification for mod version build', [
                        'mod_id' => $build->modVersion->mod->id,
                        'version' => $build->modVersion->version,
                        'build_id' => $build->id,
                        'error' => $e->getMessage(),
                    ]);
                }
            }
        }

        if (! $addonsWebhookConfigured) {
            return;
        }

        // Handle new addons that haven't sent notification yet
        $addons = Addon::query()
            ->where('discord_notification_sent', false)
            ->where('disabled', false)
            ->with(['owner', 'license', 'collaborators', 'versions', 'mod'])
            ->get()
            ->filter(fn (Addon $addon): bool => $addonPolicy->view(null, $addon));

        /** @var array<int> */
        $notifiedAddonIds = [];

        foreach ($addons as $addon) {
            try {
                $this->sendAddonNotification($addon);

                // Mark addon as sent
                $addon->discord_notification_sent = true;
                $addon->save();

                // Mark all published versions of this addon as sent to prevent duplicate version notifications
                AddonVersion::query()
                    ->where('addon_id', $addon->id)
                    ->where('disabled', false)
                    ->whereNotNull('published_at')
                    ->where('published_at', '<=', now())
                    ->update(['discord_notification_sent' => true]);

                $notifiedAddonIds[] = $addon->id;

                Log::info('Discord notification sent for addon', ['addon_id' => $addon->id, 'addon_name' => $addon->name]);
            } catch (Throwable $e) {
                Log::error('Failed to send Discord notification for addon', [
                    'addon_id' => $addon->id,
                    'addon_name' => $addon->name,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        // Handle new versions for addons that have already sent their initial notification
        $addonVersions = AddonVersion::query()
            ->where('discord_notification_sent', false)
            ->where('disabled', false)
            ->whereNotIn('addon_id', $notifiedAddonIds) // Exclude addons just notified
            ->whereHas('addon', function (Builder $query): void {
                $query->where('discord_notification_sent', true)
                    ->where('disabled', false);
            })
            ->with(['addon', 'compatibleModVersions'])
            ->get()
            ->filter(fn (AddonVersion $addonVersion): bool => $addonPolicy->view(null, $addonVersion->addon) && $addonVersionPolicy->view(null, $addonVersion));

        // Send individual notifications for each new addon version
        foreach ($addonVersions as $addonVersion) {
            try {
                $this->sendAddonVersionNotification($addonVersion->addon, $addonVersion);

                // Mark this version as sent
                $addonVersion->discord_notification_sent = true;
                $addonVersion->save();

                Log::info('Discord notification sent for addon version', [
                    'addon_id' => $addonVersion->addon->id,
                    'addon_name' => $addonVersion->addon->name,
                    'version' => $addonVersion->version,
                ]);
            } catch (Throwable $e) {
                Log::error('Failed to send Discord notification for addon version', [
                    'addon_id' => $addonVersion->addon->id,
                    'version' => $addonVersion->version,
                    'error' => $e->getMessage(),
                ]);
            }
        }
    }

    /**
     * Handle a job failure.
     */
    public function failed(?Throwable $exception): void
    {
        Log::error('SendDiscordNotifications job failed permanently', [
            'error' => $exception?->getMessage(),
        ]);
    }

    /**
     * Send Discord notification for a mod
     */
    private function sendModNotification(Mod $mod): void
    {
        $embed = [
            'title' => $mod->name,
            'url' => route('mod.show', ['modId' => $mod->id, 'slug' => $mod->slug]),
            'description' => Str::limit($mod->teaser ?? '', 250),
            'color' => '#00B9D1',
            'fields' => [],
        ];

        if (! empty($mod->owner)) {
            $embed['fields'][] = [
                'name' => 'Owner',
                'value' => $mod->owner->name,
                'inline' => true,
            ];
        }

        /** @var array<int, string> $authors */
        $authors = $mod->collaborators->pluck('name')->filter()->toArray();
        if (! empty($authors)) {
            $embed['fields'][] = [
                'name' => 'Collaborators',
                'value' => implode(', ', $authors),
                'inline' => true,
            ];
        }

        if ($mod->category) {
            $embed['fields'][] = [
                'name' => 'Category',
                'value' => $mod->category->title,
                'inline' => false,
            ];
        }

        $sptVersions = $mod->versions()
            ->whereDisabled(false)
            ->with('latestSptVersion')
            ->get()
            ->pluck('latestSptVersion.version')
            ->unique()
            ->filter()
            ->values();

        if ($sptVersions->isNotEmpty()) {
            $embed['fields'][] = [
                'name' => 'Supported SPT Versions',
                'value' => $sptVersions->implode(', '),
                'inline' => false,
            ];
        }

        $features = [];
        if ($mod->contains_ads) {
            $features[] = 'Contains Ads';
        }

        if ($features !== []) {
            $embed['fields'][] = [
                'name' => 'Tags',
                'value' => implode(', ', $features),
                'inline' => false,
            ];
        }

        if (! empty($mod->thumbnail_url)) {
            $embed['thumbnail'] = ['url' => $mod->thumbnail_url];
        }

        Log::info('Sending mod Discord embed', [
            'mod_id' => $mod->id,
            'embed' => $embed,
        ]);

        // Build message with optional role mention
        $message = 'A new mod has been posted to the Forge!';
        $roleId = config()->string('discord-alerts.mod_notifications_role_id', '');
        if ($roleId !== '') {
            $message .= sprintf(' <@&%s>', $roleId);
        }

        // Send the notification
        DiscordAlert::to('mods')
            ->withUsername('ForgeBot')
            ->message($message, [$embed]);
    }

    /**
     * Send Discord notification for mod version updates
     */
    private function sendModVersionNotification(Mod $mod, ModVersion $latestVersion): void
    {
        $embed = [
            'title' => sprintf('%s - Version %s', $mod->name, $latestVersion->version),
            'url' => route('mod.show', ['modId' => $mod->id, 'slug' => $mod->slug]),
            'description' => Str::limit($latestVersion->description ?? '', 250),
            'color' => '#0090A3',
            'fields' => [],
        ];

        // The pivot also links unreleased SPT versions, which a public post must not name
        $sptVersions = $latestVersion->sptVersions
            ->filter(fn (SptVersion $sptVersion): bool => $sptVersion->is_published)
            ->pluck('version')
            ->unique()
            ->filter()
            ->values();

        if ($sptVersions->isNotEmpty()) {
            $embed['fields'][] = [
                'name' => 'Supported SPT Versions',
                'value' => $sptVersions->implode(', '),
                'inline' => false,
            ];
        }

        $builds = ModVersionBuild::newestSptFirst($latestVersion->visibleBuilds);
        $downloadSize = $builds->first()->formatted_file_size ?? $latestVersion->formatted_file_size;

        if ($builds->count() > 1) {
            $embed['fields'][] = [
                'name' => 'Builds',
                'value' => $builds
                    ->map(fn (ModVersionBuild $build): string => $build->formatted_file_size ? $build->label().' ('.$build->formatted_file_size.')' : $build->label())
                    ->implode("\n"),
                'inline' => true,
            ];
        } elseif ($downloadSize !== null) {
            $embed['fields'][] = [
                'name' => 'Download Size',
                'value' => $downloadSize,
                'inline' => true,
            ];
        }

        // Add a thumbnail if available
        if (! empty($mod->thumbnail_url)) {
            $embed['thumbnail'] = ['url' => $mod->thumbnail_url];
        }

        Log::info('Sending mod version Discord embed', [
            'mod_id' => $mod->id,
            'version' => $latestVersion->version,
            'embed' => $embed,
        ]);

        // Build message
        $message = 'A mod has been updated on the Forge!';

        // Send the notification
        DiscordAlert::to('mods')
            ->withUsername('ForgeBot')
            ->message($message, [$embed]);
    }

    /**
     * Send Discord notification for a build added to an already posted version
     */
    private function sendModVersionBuildNotification(Mod $mod, ModVersion $version, ModVersionBuild $build): void
    {
        $embed = [
            'title' => sprintf('%s %s: now available for %s', $mod->name, $version->version, $build->label()),
            'url' => route('mod.show', ['modId' => $mod->id, 'slug' => $mod->slug]),
            'color' => '#0090A3',
            'fields' => [
                [
                    'name' => 'SPT Version',
                    'value' => $build->rangeLabel(),
                    'inline' => true,
                ],
            ],
        ];

        if ($build->formatted_file_size !== null) {
            $embed['fields'][] = [
                'name' => 'Download Size',
                'value' => $build->formatted_file_size,
                'inline' => true,
            ];
        }

        if ($mod->owner !== null) {
            $embed['fields'][] = [
                'name' => 'Author',
                'value' => $mod->owner->name,
                'inline' => true,
            ];
        }

        if (! empty($mod->thumbnail_url)) {
            $embed['thumbnail'] = ['url' => $mod->thumbnail_url];
        }

        Log::info('Sending mod version build Discord embed', [
            'mod_id' => $mod->id,
            'version' => $version->version,
            'build_id' => $build->id,
            'embed' => $embed,
        ]);

        DiscordAlert::to('mods')
            ->withUsername('ForgeBot')
            ->message('A mod has been updated on the Forge!', [$embed]);
    }

    /**
     * @param  array<int, int>  $buildIds
     */
    private function markBuildsSent(array $buildIds): void
    {
        ModVersionBuild::query()
            ->whereKey($buildIds)
            ->toBase()
            ->update(['discord_notification_sent' => true]);
    }

    /**
     * Send Discord notification for an addon
     */
    private function sendAddonNotification(Addon $addon): void
    {
        $embed = [
            'title' => $addon->name.' (Addon)',
            'url' => route('addon.show', ['addonId' => $addon->id, 'slug' => $addon->slug]),
            'description' => Str::limit($addon->teaser ?? '', 250),
            'color' => '#9333EA', // Purple color for addons
            'fields' => [],
        ];

        if (! empty($addon->owner)) {
            $embed['fields'][] = [
                'name' => 'Owner',
                'value' => $addon->owner->name,
                'inline' => true,
            ];
        }

        /** @var array<int, string> $authors */
        $authors = $addon->collaborators->pluck('name')->filter()->toArray();
        if (! empty($authors)) {
            $embed['fields'][] = [
                'name' => 'Collaborators',
                'value' => implode(', ', $authors),
                'inline' => true,
            ];
        }

        if ($addon->mod) {
            $embed['fields'][] = [
                'name' => 'Parent Mod',
                'value' => sprintf('[%s](%s)', $addon->mod->name, route('mod.show', ['modId' => $addon->mod->id, 'slug' => $addon->mod->slug])),
                'inline' => false,
            ];
        }

        $features = [];
        if ($addon->contains_ads) {
            $features[] = 'Contains Ads';
        }

        if ($addon->isDetached()) {
            $features[] = 'Detached';
        }

        if ($features !== []) {
            $embed['fields'][] = [
                'name' => 'Tags',
                'value' => implode(', ', $features),
                'inline' => false,
            ];
        }

        if (! empty($addon->thumbnail_url)) {
            $embed['thumbnail'] = ['url' => $addon->thumbnail_url];
        }

        Log::info('Sending addon Discord embed', [
            'addon_id' => $addon->id,
            'embed' => $embed,
        ]);

        // Build message with optional role mention
        $message = 'A new addon has been posted to the Forge!';
        $roleId = config()->string('discord-alerts.addon_notifications_role_id', '');
        if ($roleId !== '') {
            $message .= sprintf(' <@&%s>', $roleId);
        }

        // Send the notification
        DiscordAlert::to('addons')
            ->withUsername('ForgeBot')
            ->message($message, [$embed]);
    }

    /**
     * Send Discord notification for addon version updates
     */
    private function sendAddonVersionNotification(Addon $addon, AddonVersion $latestVersion): void
    {
        $embed = [
            'title' => sprintf('%s (Addon) - Version %s', $addon->name, $latestVersion->version),
            'url' => route('addon.show', ['addonId' => $addon->id, 'slug' => $addon->slug]),
            'description' => Str::limit($latestVersion->description ?? '', 250),
            'color' => '#7C3AED', // Darker purple for addon version updates
            'fields' => [],
        ];

        if ($addon->mod) {
            $embed['fields'][] = [
                'name' => 'Parent Mod',
                'value' => sprintf('[%s](%s)', $addon->mod->name, route('mod.show', ['modId' => $addon->mod->id, 'slug' => $addon->mod->slug])),
                'inline' => false,
            ];
        }

        // Add mod version constraint
        if (! empty($latestVersion->mod_version_constraint)) {
            $embed['fields'][] = [
                'name' => 'Compatible Mod Versions',
                'value' => $latestVersion->mod_version_constraint,
                'inline' => false,
            ];
        }

        // Add download size if available
        if ($latestVersion->formatted_file_size !== null) {
            $embed['fields'][] = [
                'name' => 'Download Size',
                'value' => $latestVersion->formatted_file_size,
                'inline' => true,
            ];
        }

        // Add a thumbnail if available
        if (! empty($addon->thumbnail_url)) {
            $embed['thumbnail'] = ['url' => $addon->thumbnail_url];
        }

        Log::info('Sending addon version Discord embed', [
            'addon_id' => $addon->id,
            'version' => $latestVersion->version,
            'embed' => $embed,
        ]);

        // Build message
        $message = 'An addon has been updated on the Forge!';

        // Send the notification
        DiscordAlert::to('addons')
            ->withUsername('ForgeBot')
            ->message($message, [$embed]);
    }
}
