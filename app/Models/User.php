<?php

declare(strict_types=1);

namespace App\Models;

use App\Contracts\Commentable;
use App\Contracts\Reportable;
use App\Contracts\Trackable;
use App\Enums\IssueNotificationLevel;
use App\Enums\PublishingBlockKind;
use App\Models\Scopes\ExcludeSystemUsersScope;
use App\Notifications\ResetPassword;
use App\Notifications\VerifyEmail;
use App\Observers\UserObserver;
use App\Support\IgnoredContent;
use App\Support\UndeliverableAddress;
use App\Traits\HasComments;
use App\Traits\HasCoverPhoto;
use App\Traits\HasProfilePhoto;
use App\Traits\HasReports;
use Carbon\CarbonImmutable;
use Closure;
use Database\Factories\UserFactory;
use GrahamCampbell\Markdown\Facades\Markdown;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Attributes\Appends;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Attributes\ObservedBy;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Attributes\ScopedBy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Eloquent\Relations\MorphToMany;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Collection as SupportCollection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Laravel\Fortify\TwoFactorAuthenticatable;
use Laravel\Scout\Searchable;
use Mchev\Banhammer\Traits\Bannable;
use Override;
use RuntimeException;
use SensitiveParameter;
use Shetabit\Visitor\Traits\Visitor;
use Stevebauman\Purify\Facades\Purify;

/**
 * @property int $id
 * @property string|null $system_key
 * @property int|null $hub_id
 * @property int|null $discord_id
 * @property string $name
 * @property string $email
 * @property string|null $email_tombstone
 * @property CarbonImmutable|null $email_verified_at
 * @property string|null $password
 * @property string $about
 * @property int|null $user_role_id
 * @property string|null $profile_photo_path
 * @property array<int|string, string>|null $profile_photo_variants
 * @property string|null $cover_photo_path
 * @property array<int|string, string>|null $cover_photo_variants
 * @property string|null $remember_token
 * @property CarbonImmutable|null $last_seen_at
 * @property CarbonImmutable|null $mods_updated_viewed_at
 * @property CarbonImmutable|null $mods_created_viewed_at
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 * @property string|null $two_factor_secret
 * @property string|null $two_factor_recovery_codes
 * @property CarbonImmutable|null $two_factor_confirmed_at
 * @property string|null $timezone
 * @property bool $email_comment_notifications_enabled
 * @property bool $email_reply_notifications_enabled
 * @property bool $email_announcement_notifications_enabled
 * @property bool $email_chat_notifications_enabled
 * @property bool $email_moderation_notifications_enabled
 * @property bool $email_alt_alert_notifications_enabled
 * @property bool $email_mod_update_notifications_enabled
 * @property IssueNotificationLevel|null $issue_notifications
 * @property-read string|null $cover_photo_url attribute
 * @property-read string $cover_photo_gradient attribute
 * @property-read string $cover_photo_srcset attribute
 * @property-read string $profile_photo_url attribute
 * @property-read string $profile_photo_srcset attribute
 * @property-read string $profile_url attribute
 * @property-read string $slug attribute
 * @property-read UserRole|null $role
 * @property-read Collection<int, Mod> $ownedMods
 * @property-read Collection<int, Mod> $authoredMods
 * @property-read Collection<int, User> $followers
 * @property-read Collection<int, User> $following
 * @property-read Collection<int, ModList> $modLists
 * @property-read Collection<int, ModUserDownload> $modDownloads
 * @property-read Collection<int, ModSubscription> $modSubscriptions
 * @property-read Collection<int, IgnoredMod> $ignoredMods
 * @property-read Collection<int, IgnoredUser> $ignoredUsers
 * @property-read Collection<int, OAuthConnection> $oAuthConnections
 * @property-read Collection<int, UserDevice> $devices
 * @property-read Collection<int, PublishingBlock> $publishingBlocks
 *
 * @implements Commentable<self>
 */
#[ObservedBy([UserObserver::class])]
#[ScopedBy([ExcludeSystemUsersScope::class])]
#[Appends([
    'profile_photo_url',
    'cover_photo_url',
])]
#[Hidden([
    'email_tombstone',
    'password',
    'remember_token',
    'two_factor_recovery_codes',
    'two_factor_secret',
])]
final class User extends Authenticatable implements Commentable, MustVerifyEmail, Reportable, Trackable
{
    use Bannable;

    /** @use HasComments<self> */
    use HasComments;

    use HasCoverPhoto;

    /** @use HasFactory<UserFactory> */
    use HasFactory;

    use HasProfilePhoto {
        defaultProfilePhotoUrl as private initialsProfilePhotoUrl;
    }

    /** @use HasReports<User> */
    use HasReports;

    use Notifiable;
    use Searchable;
    use TwoFactorAuthenticatable;
    use Visitor;

    /**
     * The bcrypt work factor applied to email tombstones.
     */
    private const string EMAIL_TOMBSTONE_COST = '12';

    /**
     * The domain-separation string mixed into the derived email tombstone salt.
     */
    private const string EMAIL_TOMBSTONE_SALT_CONTEXT = 'forge-email-tombstone-v1';

    private const string MODERATOR_KEY = 'moderator';

    /**
     * Get the storage path for profile photos.
     */
    public static function profilePhotoStoragePath(): string
    {
        return 'profile-photos';
    }

    /**
     * Build the cache key holding the user's ban state.
     */
    public static function banStateCacheKey(int $userId): string
    {
        return sprintf('user:%d:ban-state', $userId);
    }

    /**
     * Build the deterministic tombstone hash for an email address.
     *
     * Normalizes the address, peppers it with the retired Forge's application key, then bcrypt-hashes it under a
     * key-derived salt. The same address always produces the same 60-character digest.
     */
    public static function emailTombstoneFor(#[SensitiveParameter] string $email): string
    {
        $key = self::tombstonePepper();

        $peppered = hash_hmac('sha256', mb_strtolower(mb_trim($email)), $key);
        $salt = mb_substr(strtr(base64_encode(hash_hmac('sha256', self::EMAIL_TOMBSTONE_SALT_CONTEXT, $key, true)), '+', '.'), 0, 22);

        $tombstone = crypt($peppered, '$2y$'.self::EMAIL_TOMBSTONE_COST.'$'.$salt);

        throw_if(mb_strlen($tombstone) !== 60, RuntimeException::class, 'Email tombstone hashing failed.');

        return $tombstone;
    }

    /**
     * The hidden placeholder account that stands in for the moderators as the anonymous chat participant, created on
     * first use. It is excluded from every user query by {@see ExcludeSystemUsersScope}.
     */
    public static function moderatorAccount(): self
    {
        return self::query()
            ->withoutGlobalScope(ExcludeSystemUsersScope::class)
            ->firstOrCreate(['system_key' => self::MODERATOR_KEY], [
                'name' => 'Moderator',
                'email' => 'moderator@system.invalid',
                'password' => null,
            ]);
    }

    /**
     * The Moderator account's id, or null while none exists. Unlike moderatorAccount() it never creates the account.
     */
    public static function moderatorAccountId(): ?int
    {
        $id = self::query()
            ->withoutGlobalScope(ExcludeSystemUsersScope::class)
            ->where('system_key', self::MODERATOR_KEY)
            ->value('id');

        return is_numeric($id) ? (int) $id : null;
    }

    /**
     * Whether a display name is the one reserved for the moderator account.
     */
    public static function isReservedName(string $name): bool
    {
        return mb_strtolower(mb_trim($name)) === self::MODERATOR_KEY;
    }

    /**
     * Users loaded with a column list (comment authors, mod owners) lack system_key, and strict mode throws on reading
     * it; `??` reads it as null, and the moderator account is never loaded that way.
     */
    public function isModeratorAccount(): bool
    {
        return ($this->system_key ?? null) === self::MODERATOR_KEY;
    }

    /**
     * Check if the user's email is from a disposable email provider
     */
    public function hasDisposableEmail(): bool
    {
        $parts = explode('@', $this->email);

        if (count($parts) !== 2) {
            return false;
        }

        $domain = mb_strtolower($parts[1]);

        return DisposableEmailBlocklist::isDisposable($domain);
    }

    /**
     * The relationship between a user and the mods they own.
     *
     * @return HasMany<Mod, $this>
     */
    public function mods(): HasMany
    {
        return $this->hasMany(Mod::class, 'owner_id');
    }

    /**
     * The ownership claims this user has made against mods
     *
     * @return HasMany<ModClaim, $this>
     */
    public function modClaims(): HasMany
    {
        return $this->hasMany(ModClaim::class);
    }

    /**
     * Get all addons owned by the user.
     *
     * @return HasMany<Addon, $this>
     */
    public function addons(): HasMany
    {
        return $this->hasMany(Addon::class, 'owner_id');
    }

    /**
     * The relationship between a user and their curated mod lists.
     *
     * @return HasMany<ModList, $this>
     */
    public function modLists(): HasMany
    {
        return $this->hasMany(ModList::class, 'owner_id');
    }

    /**
     * The latest version of each mod this user has downloaded.
     *
     * @return HasMany<ModUserDownload, $this>
     */
    public function modDownloads(): HasMany
    {
        return $this->hasMany(ModUserDownload::class);
    }

    /**
     * The mods this user asked to be told about when a new version is released.
     *
     * @return HasMany<ModSubscription, $this>
     */
    public function modSubscriptions(): HasMany
    {
        return $this->hasMany(ModSubscription::class);
    }

    /**
     * The relationship between a user and their immutable default Favourites list.
     *
     * @return HasOne<ModList, $this>
     */
    public function favouritesList(): HasOne
    {
        return $this->hasOne(ModList::class, 'owner_id')->where('is_default', true);
    }

    /**
     * Build a query including mods the user owns or is a collaborator on.
     *
     * @return Builder<Mod>
     */
    public function ownedAndAuthoredMods(): Builder
    {
        return Mod::query()
            ->leftJoin('collaborators', function (JoinClause $join): void {
                $join->on('mods.id', '=', 'collaborators.authorable_id')
                    ->where('collaborators.authorable_type', '=', Mod::class);
            })
            ->where(function (Builder $query): void {
                $query->where('mods.owner_id', $this->id)
                    ->orWhere('collaborators.user_id', $this->id);
            })
            ->select('mods.*')
            ->distinct();
    }

    /**
     * Build a query for the mods that should appear on this user's profile for the given viewer.
     *
     * Wraps {@see self::ownedAndAuthoredMods()} with the same disabled/version filter the profile mods tab applies, so
     * the tab count and the rendered list are guaranteed to operate on a single builder.
     *
     * @return Builder<Mod>
     */
    public function visibleModsFor(?self $viewer): Builder
    {
        $query = $this->ownedAndAuthoredMods()->withoutIgnoredBy($viewer);

        if (! $viewer?->can('viewDisabledUserMods', $this)) {
            $query->whereDisabled(false)->whereHas('versions', function (Builder $versionQuery): void {
                $versionQuery->where('disabled', false)->whereNotNull('published_at');
            });
        }

        return $query;
    }

    /**
     * Build a query including addons the user owns or is a collaborator on.
     *
     * @return Builder<Addon>
     */
    public function ownedAndAuthoredAddons(): Builder
    {
        return Addon::query()
            ->leftJoin('collaborators', function (JoinClause $join): void {
                $join->on('addons.id', '=', 'collaborators.authorable_id')
                    ->where('collaborators.authorable_type', '=', Addon::class);
            })
            ->where(function (Builder $query): void {
                $query->where('addons.owner_id', $this->id)
                    ->orWhere('collaborators.user_id', $this->id);
            })
            ->whereNull('addons.detached_at')
            ->select('addons.*')
            ->distinct();
    }

    /**
     * Build a query for the addons that should appear on this user's profile for the given viewer.
     *
     * Wraps {@see self::ownedAndAuthoredAddons()} with the disabled/published-at filter the profile addons tab applies,
     * so the tab count and the rendered list are guaranteed to operate on a single builder.
     *
     * @return Builder<Addon>
     */
    public function visibleAddonsFor(?self $viewer): Builder
    {
        $query = $this->ownedAndAuthoredAddons()->withoutIgnoredBy($viewer);

        if (! $viewer?->can('viewDisabledUserAddons', $this)) {
            $query->where('addons.disabled', false)
                ->whereNotNull('addons.published_at')
                ->where('addons.published_at', '<=', now());
        }

        return $query;
    }

    /**
     * The addons the user is a collaborator on.
     *
     * @return MorphToMany<Addon, $this>
     */
    public function collaboratingAddons(): MorphToMany
    {
        return $this->morphedByMany(Addon::class, 'authorable', 'collaborators')
            ->withTimestamps();
    }

    /**
     * Get all messages sent by the user.
     *
     * @return HasMany<Message, $this>
     */
    public function messages(): HasMany
    {
        return $this->hasMany(Message::class);
    }

    /**
     * The mods the user is a collaborator on.
     *
     * @return MorphToMany<Mod, $this>
     */
    public function collaboratingMods(): MorphToMany
    {
        return $this->morphedByMany(Mod::class, 'authorable', 'collaborators');
    }

    /**
     * The relationship between a user and users that follow them.
     *
     * @return BelongsToMany<User, $this>
     */
    public function followers(): BelongsToMany
    {
        return $this->belongsToMany(self::class, 'user_follows', 'following_id', 'follower_id')
            ->withTimestamps();
    }

    /**
     * Follow another user.
     */
    public function follow(self|int $user): void
    {
        $userId = $user instanceof self ? $user->id : $user;

        if ($this->id === $userId) {
            // Don't allow following yourself.
            return;
        }

        // Don't allow following if there's a blocking relationship
        $targetUser = $user instanceof self ? $user : self::query()->find($userId);
        if ($targetUser && $this->isBlockedMutually($targetUser)) {
            return;
        }

        $this->following()->syncWithoutDetaching([$userId]);
    }

    /**
     * The relationship between a user and users they follow.
     *
     * @return BelongsToMany<User, $this>
     */
    public function following(): BelongsToMany
    {
        return $this->belongsToMany(self::class, 'user_follows', 'follower_id', 'following_id')
            ->withTimestamps();
    }

    /**
     * Users that this user has blocked.
     *
     * @return HasMany<UserBlock, $this>
     */
    public function blocking(): HasMany
    {
        return $this->hasMany(UserBlock::class, 'blocker_id');
    }

    /**
     * Users that have blocked this user.
     *
     * @return HasMany<UserBlock, $this>
     */
    public function blockedBy(): HasMany
    {
        return $this->hasMany(UserBlock::class, 'blocked_id');
    }

    /**
     * Unfollow another user.
     */
    public function unfollow(self|int $user): void
    {
        $userId = $user instanceof self ? $user->id : $user;

        if ($this->isFollowing($userId)) {
            $this->following()->detach($userId);
        }
    }

    /**
     * Check if the user is following another user.
     */
    public function isFollowing(self|int $user): bool
    {
        $userId = $user instanceof self ? $user->id : $user;

        return $this->following()->where('following_id', $userId)->exists();
    }

    /**
     * Block a user.
     */
    public function block(self $user, ?string $reason = null): UserBlock
    {
        // Remove any existing follow relationships
        $this->unfollow($user);
        $user->unfollow($this);

        return $this->blocking()->firstOrCreate([
            'blocked_id' => $user->id,
        ], [
            'reason' => $reason,
        ]);
    }

    /**
     * Unblock a user.
     */
    public function unblock(self $user): bool
    {
        return $this->blocking()->where('blocked_id', $user->id)->delete() > 0;
    }

    /**
     * Check if this user has blocked another user.
     */
    public function hasBlocked(self|int $user): bool
    {
        $userId = $user instanceof self ? $user->id : $user;

        return $this->blocking()->where('blocked_id', $userId)->exists();
    }

    /**
     * Check if this user is blocked by another user.
     */
    public function isBlockedBy(self|int $user): bool
    {
        $userId = $user instanceof self ? $user->id : $user;

        return $this->blockedBy()->where('blocker_id', $userId)->exists();
    }

    /**
     * Check if there is mutual blocking between users.
     */
    public function isBlockedMutually(self $user): bool
    {
        if ($this->hasBlocked($user)) {
            return true;
        }

        return $this->isBlockedBy($user);
    }

    /**
     * Mods this user has chosen to hide from everything they browse.
     *
     * @return HasMany<IgnoredMod, $this>
     */
    public function ignoredMods(): HasMany
    {
        return $this->hasMany(IgnoredMod::class);
    }

    /**
     * Users whose mods, addons and lists this user has chosen to hide.
     *
     * @return HasMany<IgnoredUser, $this>
     */
    public function ignoredUsers(): HasMany
    {
        return $this->hasMany(IgnoredUser::class);
    }

    public function ignoreMod(Mod $mod): void
    {
        $this->ignoredMods()->firstOrCreate(['mod_id' => $mod->id]);
        $this->forgetIgnoreDerivedState();
    }

    public function unignoreMod(Mod|int $mod): void
    {
        $this->ignoredMods()->where('mod_id', $mod instanceof Mod ? $mod->id : $mod)->delete();
        $this->forgetIgnoreDerivedState();
    }

    public function ignoreUser(self $user, bool $includeCoauthored = false): void
    {
        $this->ignoredUsers()->updateOrCreate(
            ['ignored_user_id' => $user->id],
            ['include_coauthored' => $includeCoauthored],
        );
        $this->forgetIgnoreDerivedState();
    }

    public function unignoreUser(self|int $user): void
    {
        $this->ignoredUsers()->where('ignored_user_id', $user instanceof self ? $user->id : $user)->delete();
        $this->forgetIgnoreDerivedState();
    }

    /**
     * Update the user's last seen timestamp. Saved quietly because Scout re-indexes the user on every save, and the
     * timestamp isn't in the search data.
     */
    public function updateLastSeen(): void
    {
        $this->updateQuietly(['last_seen_at' => now()]);
    }

    /**
     * The data that is searchable by Scout.
     *
     * @return array<string, mixed>
     */
    public function toSearchableArray(): array
    {
        if (! array_key_exists('mods_count', $this->attributes)) {
            $this->loadCount($this->searchableCounts());
        }

        $modCount = ($this->mods_count ?? 0) + ($this->collaborating_mods_count ?? 0);
        $addonCount = ($this->addons_count ?? 0) + ($this->collaborating_addons_count ?? 0);

        return [
            'id' => (int) $this->id,
            'name' => $this->name,
            'profile_photo_url' => $this->profile_photo_url,
            'mods_count' => $modCount,
            'addons_count' => $addonCount,
        ];
    }

    /**
     * Batch-load the contribution counts for the collection of users being made searchable so a bulk sync issues a
     * single count query per chunk rather than one per user.
     *
     * @param  SupportCollection<int, self>  $models
     * @return SupportCollection<int, self>
     */
    public function makeSearchableUsing(SupportCollection $models): SupportCollection
    {
        if (! $models instanceof Collection || $models->isEmpty()) {
            return $models;
        }

        $present = $this->newModelQuery()
            ->whereKey($models->modelKeys())
            ->pluck($this->getKeyName())
            ->all();

        if ($present === []) {
            return $models;
        }

        $models->whereIn($this->getKeyName(), $present)->loadCount($this->searchableCounts());

        return $models;
    }

    /**
     * Determine if the model instance should be searchable.
     */
    public function shouldBeSearchable(): bool
    {
        if ($this->isModeratorAccount()) {
            return false;
        }

        $this->loadMissing(['bans']);

        return $this->isNotBanned();
    }

    /**
     * The relationship between the user and their bans.
     *
     * @return MorphMany<Ban, $this>
     */
    public function bans(): MorphMany
    {
        return $this->morphMany(Ban::class, 'bannable');
    }

    /**
     * Ban the user with the given attributes.
     *
     * @param  array<string, mixed>  $attributes
     */
    public function ban(array $attributes = []): Ban
    {
        return $this->bans()->create($attributes);
    }

    /**
     * Check if the user is banned, reading the loaded bans relation when present and a cached ban state otherwise.
     */
    public function isBanned(): bool
    {
        if ($this->relationLoaded('bans')) {
            return $this->bans->contains(fn (Ban $ban): bool => $ban->expired_at === null || $ban->expired_at->isFuture());
        }

        $state = $this->banState();

        if ($state === 'permanent') {
            return true;
        }

        if ($state === 'none') {
            return false;
        }

        return CarbonImmutable::parse($state)->isFuture();
    }

    /**
     * Check if the user has a ban that never expires, reading the same sources as isBanned().
     */
    public function isPermanentlyBanned(): bool
    {
        if ($this->relationLoaded('bans')) {
            return $this->bans->contains(fn (Ban $ban): bool => $ban->expired_at === null);
        }

        return $this->banState() === 'permanent';
    }

    /**
     * The active ban that ends last, a permanent ban winning over any temporary one.
     */
    public function banInForce(): ?Ban
    {
        $active = $this->bans()
            ->where(fn (Builder $query): Builder => $query->whereNull('expired_at')->orWhere('expired_at', '>', now()))
            ->get();

        return $active->first(fn (Ban $ban): bool => $ban->expired_at === null)
            ?? $active->sortByDesc(fn (Ban $ban): int => $ban->expired_at?->getTimestamp() ?? 0)->first();
    }

    /**
     * @return HasMany<UserWarning, $this>
     */
    public function warnings(): HasMany
    {
        return $this->hasMany(UserWarning::class);
    }

    /**
     * @return HasMany<PublishingBlock, $this>
     */
    public function publishingBlocks(): HasMany
    {
        return $this->hasMany(PublishingBlock::class);
    }

    /**
     * Whether a block of this kind restricts the user. It never restricts anyone holding a moderator or staff role.
     */
    public function isBlockedFromPublishing(PublishingBlockKind $kind): bool
    {
        $this->loadMissing('publishingBlocks');

        // The block before the role, so that only blocked members cost a role query.
        return $this->publishingBlocks->contains('kind', $kind) && ! $this->isModOrAdmin();
    }

    /**
     * Check if the user has the role of a moderator, senior moderator, or staff.
     */
    public function isModOrAdmin(): bool
    {
        if ($this->isMod()) {
            return true;
        }

        if ($this->isSeniorMod()) {
            return true;
        }

        return $this->isAdmin();
    }

    /**
     * Check if the user has the role of a moderator.
     */
    public function isMod(): bool
    {
        return $this->roleName() === 'moderator';
    }

    /**
     * Check if the user has the role of a senior moderator.
     */
    public function isSeniorMod(): bool
    {
        return $this->roleName() === 'senior moderator';
    }

    /**
     * Check if the user has the role of a staff member.
     */
    public function isAdmin(): bool
    {
        return $this->roleName() === 'staff';
    }

    /**
     * Accounts created through Discord have no password, and Laravel ignores the remember-me cookie when this is null.
     */
    #[Override]
    public function getAuthPassword(): string
    {
        return (string) $this->password;
    }

    /**
     * Where mail notifications for this user are delivered
     */
    public function routeNotificationForMail(): ?string
    {
        if ($this->isModeratorAccount()) {
            return null;
        }

        return UndeliverableAddress::check($this->email) ? null : $this->email;
    }

    /**
     * Overwritten to instead use the queued version of the VerifyEmail notification.
     */
    #[Override]
    public function sendEmailVerificationNotification(): void
    {
        $this->notify(new VerifyEmail);
    }

    /**
     * Overwritten to instead use the queued version of the ResetPassword notification.
     *
     * If we still havent recovered the account, dont sent any emails as the email address
     * is a dummy.
     */
    #[Override]
    public function sendPasswordResetNotification(#[SensitiveParameter] $token): void // @pest-ignore-type
    {
        if ($this->email_tombstone !== null) {
            return;
        }

        $this->notify(new ResetPassword($token));
    }

    /**
     * Assign a role to the user.
     */
    public function assignRole(UserRole|int $userRole): bool
    {
        $roleId = $userRole instanceof UserRole ? $userRole->id : $userRole;

        if (! UserRole::query()->where('id', $roleId)->exists()) {
            Log::warning('Failed to assign role to user', [
                'attempted_role_id' => $roleId,
                'user_id' => $this->id,
                'user_email' => $this->email,
                'user_name' => $this->name,
                'available_role_ids' => UserRole::query()->pluck('id')->toArray(),
            ]);

            return false;
        }

        $this->role()->associate($roleId);
        $this->unsetRelation('role');

        return $this->save();
    }

    /**
     * The relationship between a user and their role.
     *
     * @return BelongsTo<UserRole, $this>
     */
    public function role(): BelongsTo
    {
        return $this->belongsTo(UserRole::class, 'user_role_id');
    }

    /**
     * The relationship between a user and their OAuth providers.
     *
     * @return HasMany<OAuthConnection, $this>
     */
    public function oAuthConnections(): HasMany
    {
        return $this->hasMany(OAuthConnection::class);
    }

    /**
     * Browsers this account has been signed in from.
     *
     * @return HasMany<UserDevice, $this>
     */
    public function devices(): HasMany
    {
        return $this->hasMany(UserDevice::class);
    }

    /**
     * Check to see if the user has two-factor authentication enabled. If the user has any OAuth connections, check if
     * every connection has MFA enabled.
     */
    public function hasMfaEnabled(): bool
    {
        if ($this->hasEnabledTwoFactorAuthentication()) {
            return true;
        }

        return $this->oAuthConnections->isNotEmpty()
        && $this->oAuthConnections->every(fn (OAuthConnection $connection): bool => (bool) $connection->mfa_enabled);
    }

    /**
     * The relationship between a user and their authored comments.
     *
     * @return HasMany<Comment, $this>
     */
    public function authoredComments(): HasMany
    {
        return $this->hasMany(Comment::class);
    }

    /**
     * Every reaction this user has given, across comments and mods. Users are not themselves reactable, so this is
     * always "reactions given", never "reactions received".
     *
     * @return HasMany<Reaction, $this>
     */
    public function reactions(): HasMany
    {
        return $this->hasMany(Reaction::class);
    }

    /**
     * Get every mod endorsement this user has given, including ones they have since withdrawn.
     *
     * @return HasMany<ModEndorsement, $this>
     */
    public function modEndorsements(): HasMany
    {
        return $this->hasMany(ModEndorsement::class);
    }

    /**
     * Get all comment subscriptions for this user.
     *
     * @return HasMany<CommentSubscription, $this>
     */
    public function commentSubscriptions(): HasMany
    {
        return $this->hasMany(CommentSubscription::class);
    }

    /**
     * Null only on an instance created in this request, before the column default has been read back.
     */
    public function issueNotificationLevel(): IssueNotificationLevel
    {
        return $this->issue_notifications ?? IssueNotificationLevel::All;
    }

    /**
     * @return HasMany<NotificationMute, $this>
     */
    public function notificationMutes(): HasMany
    {
        return $this->hasMany(NotificationMute::class);
    }

    public function hasMuted(Model $mutable): bool
    {
        return $this->notificationMutes()
            ->where('mutable_type', $mutable::class)
            ->where('mutable_id', $mutable->getKey())
            ->exists();
    }

    public function mute(Model $mutable): void
    {
        $this->notificationMutes()->firstOrCreate([
            'mutable_type' => $mutable::class,
            'mutable_id' => $mutable->getKey(),
        ]);
    }

    public function unmute(Model $mutable): void
    {
        $this->notificationMutes()
            ->where('mutable_type', $mutable::class)
            ->where('mutable_id', $mutable->getKey())
            ->delete();
    }

    /**
     * Determine if this user's profile can receive comments.
     * For now, all user profiles can receive comments.
     * In the future, this could check privacy settings, banned status, etc.
     */
    public function canReceiveComments(): bool
    {
        return true;
    }

    /**
     * Get the display name for this commentable model.
     */
    public function getCommentableDisplayName(): string
    {
        return 'profile';
    }

    /**
     * Get the URL to view this user's profile.
     */
    public function getCommentableUrl(): string
    {
        return route('user.show', [
            'userId' => $this->id,
            'slug' => $this->slug,
        ]);
    }

    /**
     * Get the title of this user's profile for display in notifications and UI.
     */
    public function getTitle(): string
    {
        return $this->name."'s Profile";
    }

    /**
     * Comments on user profiles are displayed on the 'wall' tab.
     */
    public function getCommentTabHash(): string
    {
        return 'wall';
    }

    /**
     * Get a human-readable display name for the reportable model.
     */
    public function getReportableDisplayName(): string
    {
        return 'user profile';
    }

    /**
     * Get the title of the reportable model.
     */
    public function getReportableTitle(): string
    {
        return $this->name ?? 'user #'.$this->id;
    }

    /**
     * Get an excerpt of the reportable content for display in notifications.
     */
    public function getReportableExcerpt(): ?string
    {
        return $this->about ? Str::words($this->about, 15, '...') : null;
    }

    /**
     * Get the URL to view the reportable content.
     */
    public function getReportableUrl(): string
    {
        return $this->profile_url;
    }

    /**
     * Get the URL to view this trackable resource.
     */
    public function getTrackingUrl(): string
    {
        return $this->profile_url;
    }

    /**
     * Get the display title for this trackable resource.
     */
    public function getTrackingTitle(): string
    {
        return $this->name;
    }

    /**
     * Get the snapshot data to store for this trackable resource.
     *
     * @return array<string, mixed>
     */
    public function getTrackingSnapshot(): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'email' => $this->email,
            'role' => $this->role?->name,
            'verified' => $this->hasVerifiedEmail(),
            'two_factor_enabled' => $this->hasEnabledTwoFactorAuthentication(),
        ];
    }

    /**
     * Get contextual information about this trackable resource.
     */
    public function getTrackingContext(): ?string
    {
        return $this->role?->name;
    }

    /**
     * Eager-load the ban state used by the searchable filter so a bulk reindex does not issue a separate ban query
     * per user.
     *
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    protected function makeAllSearchableUsing(Builder $query): Builder
    {
        return $query->with('bans');
    }

    /**
     * The constrained relationship counts included in the searchable data.
     *
     * @return array<string, Closure>
     */
    protected function searchableCounts(): array
    {
        $publishedMods = fn (Builder $query) => $query->where('disabled', false)
            ->whereNotNull('published_at')
            ->whereHas('versions', fn (Builder $q) => $q
                ->where('disabled', false)
                ->whereNotNull('published_at')
                ->whereHas('latestSptVersion'));

        $publishedAddons = fn (Builder $query) => $query->where('disabled', false)
            ->whereNotNull('published_at')
            ->where('published_at', '<=', now())
            ->whereHas('versions', fn (Builder $q) => $q
                ->where('disabled', false)
                ->whereNotNull('published_at')
                ->where('published_at', '<=', now()));

        return [
            'mods' => $publishedMods,
            'collaboratingMods' => $publishedMods,
            'addons' => $publishedAddons,
            'collaboratingAddons' => $publishedAddons,
        ];
    }

    /**
     * The link to the user's profile page.
     *
     * @return Attribute<string, never>
     */
    protected function profileUrl(): Attribute
    {
        return Attribute::make(
            get: function (mixed $value, array $attributes): string {
                /** @var string $name */
                $name = $attributes['name'] ?? '';
                /** @var int|string $id */
                $id = $attributes['id'] ?? 0;

                return route('user.show', [
                    'userId' => $id,
                    'slug' => Str::slug($name) ?: 'user-'.$id,
                ]);
            },
        )->shouldCache();
    }

    /**
     * Get the slug of the user's name.
     *
     * @return Attribute<string, never>
     */
    protected function slug(): Attribute
    {
        return Attribute::make(
            get: function (mixed $value, array $attributes): string {
                /** @var string $name */
                $name = $attributes['name'] ?? '';
                /** @var int|string $id */
                $id = $attributes['id'] ?? 0;

                return Str::slug($name) ?: 'user-'.$id;
            },
        )->shouldCache();
    }

    /**
     * Handle the about default value if empty. Ensures an empty string is retrieved if the DB value is NULL, and an
     * empty string is saved if the input is NULL or empty. Automatically trims whitespace.
     *
     * @return Attribute<string, string>
     */
    protected function about(): Attribute
    {
        return Attribute::make(
            get: fn (mixed $value): string => is_string($value) ? $value : '', // If DB value is NULL, return ''
            set: fn (?string $value): string => mb_trim($value ?? ''), // Trim whitespace and handle NULL
        );
    }

    /**
     * Get the about content processed as HTML with markdown formatting.
     *
     * @return Attribute<string, never>
     */
    protected function aboutHtml(): Attribute
    {
        return Attribute::make(
            get: function (): string {
                if (! $this->about) {
                    return '';
                }

                /** @var string $clean */
                $clean = Purify::config('comments')->clean(
                    Markdown::convert($this->about)->getContent()
                );

                return $clean;
            }
        )->shouldCache();
    }

    /**
     * The moderator account shows the shield image instead of initials.
     */
    protected function defaultProfilePhotoUrl(): string
    {
        return $this->isModeratorAccount()
            ? asset('images/moderator-avatar.svg')
            : $this->initialsProfilePhotoUrl();
    }

    /**
     * Get the disk that profile photos should be stored on.
     */
    protected function profilePhotoDisk(): string
    {
        return config()->string('filesystems.asset_upload', 'public');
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
            'id' => 'integer',
            'hub_id' => 'integer',
            'discord_id' => 'integer',
            'user_role_id' => 'integer',
            'profile_photo_variants' => 'array',
            'cover_photo_variants' => 'array',
            'email_verified_at' => 'datetime',
            'last_seen_at' => 'datetime',
            'mods_updated_viewed_at' => 'datetime',
            'mods_created_viewed_at' => 'datetime',
            'password' => 'hashed',
            'email_comment_notifications_enabled' => 'boolean',
            'email_reply_notifications_enabled' => 'boolean',
            'email_announcement_notifications_enabled' => 'boolean',
            'email_chat_notifications_enabled' => 'boolean',
            'email_moderation_notifications_enabled' => 'boolean',
            'email_alt_alert_notifications_enabled' => 'boolean',
            'email_mod_update_notifications_enabled' => 'boolean',
            'issue_notifications' => IssueNotificationLevel::class,
            'created_at' => 'datetime',
            'updated_at' => 'datetime',
        ];
    }

    /**
     * Filter out users blocked by the given user.
     *
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    #[Scope]
    protected function whereNotBlockedBy(Builder $query, self $user): Builder
    {
        return $query->whereDoesntHave('blockedBy', function (Builder $q) use ($user): void {
            $q->where('blocker_id', $user->id);
        });
    }

    /**
     * Filter out users blocking the given user.
     *
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    #[Scope]
    protected function whereNotBlocking(Builder $query, self $user): Builder
    {
        return $query->whereDoesntHave('blocking', function (Builder $q) use ($user): void {
            $q->where('blocked_id', $user->id);
        });
    }

    /**
     * Filter out mutually blocked users.
     *
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    #[Scope]
    protected function withoutBlocked(Builder $query, self $user): Builder
    {
        return $query->whereNotBlockedBy($user)
            ->whereNotBlocking($user);
    }

    /**
     * Users with the staff (admin) role.
     *
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    #[Scope]
    protected function admins(Builder $query): Builder
    {
        return $query->whereHas('role', function (Builder $query): void {
            $query->whereRaw('LOWER(name) = ?', ['staff']);
        });
    }

    /**
     * Staff lookup of an account by part of its name or email, or its exact id.
     *
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    #[Scope]
    protected function lookup(Builder $query, string $term): Builder
    {
        return $query->where(function (Builder $query) use ($term): void {
            $query->whereLike('name', '%'.$term.'%')
                ->orWhereLike('email', '%'.$term.'%');

            if (ctype_digit($term)) {
                $query->orWhere('id', $term);
            }
        });
    }

    /**
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    #[Scope]
    protected function conversationSearch(Builder $query, self $user, string $search): Builder
    {
        return $query->whereKeyNot($user)
            ->whereNotNull('email_verified_at')
            ->whereDoesntHave('bans', function (Builder $query): void {
                $query->whereNull('expired_at')->orWhere('expired_at', '>', now());
            })
            // Exclude users who have blocked the current user (they blocked us)
            ->whereDoesntHave('blocking', function (Builder $query) use ($user): void {
                $query->where('blocked_id', $user->id);
            })
            // Don't exclude users we've blocked
            ->where(function (Builder $query) use ($search): void {
                $query->whereLike('name', '%'.$search.'%');
            })
            ->withCount(['mods' => function (Builder $query): void {
                $query->whereNotNull('published_at')->where('published_at', '<=', now());
            }])
            // Prioritize exact matches, then starts-with matches, then contains matches
            ->orderByRaw('CASE WHEN LOWER(name) = LOWER(?) THEN 0 WHEN LOWER(name) LIKE LOWER(?) THEN 1 ELSE 2 END', [$search, $search.'%'])
            ->orderBy('name')
            ->limit(10);
    }

    /**
     * Decode the retired Forge's application key, used to pepper email tombstones.
     *
     * This is deliberately not app.key: the tombstones predate the handover and only the original key reproduces them.
     */
    private static function tombstonePepper(): string
    {
        $configured = config()->string('recovery.tombstone_key');

        throw_if($configured === '', RuntimeException::class, 'APP_KEY_TOMBSTONE must be set to hash email tombstones.');

        if (! str_starts_with($configured, 'base64:')) {
            return $configured;
        }

        $decoded = base64_decode(Str::after($configured, 'base64:'), true);

        throw_if($decoded === false, RuntimeException::class, 'APP_KEY_TOMBSTONE is not valid base64.');

        return $decoded;
    }

    /**
     * The per-request hidden sets and the nav "new mods" counts are both derived from the ignore tables.
     */
    private function forgetIgnoreDerivedState(): void
    {
        IgnoredContent::flush();
        Cache::forget(sprintf('user:%s:nav-updated-mods-count', $this->id));
        Cache::forget(sprintf('user:%s:nav-created-mods-count', $this->id));
    }

    private function banState(): string
    {
        return Cache::remember(self::banStateCacheKey($this->id), now()->addHour(), fn (): string => $this->freshBanState());
    }

    /**
     * Compute the ban state from the bans table: 'permanent', an ISO-8601 expiry, or 'none'.
     */
    private function freshBanState(): string
    {
        $bans = $this->bans()->get();

        if ($bans->contains(fn (Ban $ban): bool => $ban->expired_at === null)) {
            return 'permanent';
        }

        $latestExpiry = $bans->reduce(
            fn (?CarbonImmutable $latest, Ban $ban): ?CarbonImmutable => $ban->expired_at !== null && (! $latest instanceof CarbonImmutable || $ban->expired_at->greaterThan($latest))
                ? $ban->expired_at
                : $latest
        );

        return $latestExpiry?->isFuture() ? $latestExpiry->toIso8601String() : 'none';
    }

    /**
     * Get the user's lowercased role name, loading the relationship if needed.
     */
    private function roleName(): ?string
    {
        $this->loadMissing('role');

        return $this->role ? Str::lower($this->role->name) : null;
    }
}
