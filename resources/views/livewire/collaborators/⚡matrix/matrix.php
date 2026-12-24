<?php

declare(strict_types=1);

use App\Actions\Collaborators\CancelCollaboratorInvitation;
use App\Actions\Collaborators\InviteCollaborator;
use App\Actions\Collaborators\LeaveCollaboration;
use App\Actions\Collaborators\RemoveCollaborator;
use App\Actions\Collaborators\UpdateCollaboratorPermissions;
use App\Enums\CollaboratorPermission;
use App\Exceptions\CollaboratorActionException;
use App\Models\Addon;
use App\Models\Collaborator;
use App\Models\CollaboratorInvitation;
use App\Models\Mod;
use App\Models\Scopes\PublishedScope;
use App\Models\User;
use App\Support\DataTransferObjects\StaffModeration;
use App\Traits\Livewire\LinksModerationReport;
use Flux\Flux;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Component;

new class extends Component
{
    use LinksModerationReport;

    /** 'mod' or 'addon'. */
    #[Locked]
    public string $subjectType;

    #[Locked]
    public int $subjectId;

    /**
     * The boxes as ticked on screen, keyed "m{collaboratorId}" / "i{invitationId}", then by permission value.
     *
     * @var array<string, array<string, bool>>
     */
    public array $cells = [];

    /**
     * The boxes as the page loaded them. Save sends only the cells that differ from these.
     *
     * @var array<string, array<string, bool>>
     */
    #[Locked]
    public array $original = [];

    public string $moderationReason = '';

    public string $moderationUserMessage = '';

    public ?int $inviteeId = null;

    /**
     * The boxes ticked in the Invite dialog, as permission values.
     *
     * @var list<string>
     */
    public array $inviteBoxes = [];

    public function mount(string $subjectType, int $subjectId): void
    {
        abort_unless(in_array($subjectType, ['mod', 'addon'], true), 404);

        $this->subjectType = $subjectType;
        $this->subjectId = $subjectId;

        Gate::authorize('viewTeam', [Collaborator::class, $this->subject]);

        $this->loadCells();
        $this->inviteBoxes = $this->presetBoxes('maintainer');
    }

    /**
     * Re-authorize on every subsequent request, then line the columns up with the team as it is now.
     */
    public function hydrate(): void
    {
        Gate::authorize('viewTeam', [Collaborator::class, $this->subject]);

        $this->syncColumns();
    }

    /**
     * Loaded once per request with everything the policy reads, so checking every cell runs no queries.
     */
    #[Computed]
    public function subject(): Mod|Addon
    {
        $query = $this->subjectType === 'addon' ? Addon::query() : Mod::query();

        $subject = $query->withoutGlobalScope(PublishedScope::class)
            ->with([
                'owner',
                'memberships' => fn (Relation $memberships): Relation => $memberships->with(['grants', 'user'])->orderBy('id'),
                'collaboratorInvitations' => fn (Relation $invitations): Relation => $invitations->with('user')->orderBy('id'),
            ])
            ->findOrFail($this->subjectId);

        foreach ([...$subject->memberships, ...$subject->collaboratorInvitations] as $row) {
            $row->setRelation('authorable', $subject);
        }

        return $subject;
    }

    #[Computed]
    public function canEdit(): bool
    {
        return Gate::allows('manageTeam', [Collaborator::class, $this->subject]);
    }

    /**
     * Any staff member who isn't the owner: some of their changes count as staff actions even when they manage the team.
     */
    #[Computed]
    public function showStaffPanel(): bool
    {
        return $this->subject->staffModeration($this->viewer(), null);
    }

    /**
     * Staff who don't manage this team as a member: every change they make is a staff action.
     */
    #[Computed]
    public function staffPanelRequired(): bool
    {
        return $this->subject->staffModeration($this->viewer(), CollaboratorPermission::ManageCollaborators);
    }

    /**
     * The applicable boxes in matrix order, under their group names.
     *
     * @return array<string, list<CollaboratorPermission>>
     */
    #[Computed]
    public function groups(): array
    {
        $groups = [];

        foreach (CollaboratorPermission::applicableTo($this->subject) as $permission) {
            $groups[$permission->group()][] = $permission;
        }

        return $groups;
    }

    /**
     * The owner, then members, then pending invites.
     *
     * @return list<array{key: string, id: int|null, user: User, label: string, pending: bool, you: bool, action: 'remove'|'cancel'|'leave'|null}>
     */
    #[Computed]
    public function columns(): array
    {
        $viewer = $this->viewer();
        $gate = Gate::forUser($viewer);
        $columns = [];

        if ($this->subject->owner instanceof User) {
            $columns[] = [
                'key' => 'owner',
                'id' => null,
                'user' => $this->subject->owner,
                'label' => __('Owner'),
                'pending' => false,
                'you' => $this->subject->owner->id === $viewer->id,
                'action' => null,
            ];
        }

        foreach ($this->targets() as $key => $target) {
            $pending = $target instanceof CollaboratorInvitation;

            $columns[] = [
                'key' => $key,
                'id' => $target->id,
                'user' => $target->user,
                'label' => $target instanceof Collaborator ? $this->roleLabel($target) : __('Invite pending'),
                'pending' => $pending,
                'you' => $target->user_id === $viewer->id,
                'action' => match (true) {
                    $pending => $gate->allows('cancel', [Collaborator::class, $target]) ? 'cancel' : null,
                    $target->user_id === $viewer->id => $gate->allows('leave', [Collaborator::class, $target]) ? 'leave' : null,
                    default => $gate->allows('remove', [Collaborator::class, $target]) ? 'remove' : null,
                },
            ];
        }

        return $columns;
    }

    /**
     * Why each cell is locked, keyed like $cells plus "owner"; null means the viewer may change it. The policy alone
     * decides, the reason only explains its answer.
     *
     * @return array<string, array<string, string|null>>
     */
    #[Computed]
    public function locks(): array
    {
        $locks = [];

        foreach (CollaboratorPermission::applicableTo($this->subject) as $permission) {
            $locks['owner'][$permission->value] = $this->ownerLockReason();
        }

        foreach ($this->targets() as $key => $target) {
            foreach ($this->original[$key] ?? [] as $value => $held) {
                $locks[$key][$value] = $this->lockReason($target, CollaboratorPermission::from($value), $held);
            }
        }

        return $locks;
    }

    public function lockedReason(string $column, string $permission): ?string
    {
        if (! array_key_exists($permission, $this->locks[$column] ?? [])) {
            return __("You can't edit this team");
        }

        return $this->locks[$column][$permission];
    }

    /**
     * Who the next Save would give Manage collaborators to.
     *
     * @return list<string>
     */
    #[Computed]
    public function manageWarningTargets(): array
    {
        $manage = CollaboratorPermission::ManageCollaborators->value;

        return array_values(collect($this->columns)
            ->filter(fn (array $column): bool => ($this->original[$column['key']][$manage] ?? true) === false
                && (bool) ($this->cells[$column['key']][$manage] ?? false))
            ->map(fn (array $column): string => $column['user']->name)
            ->all());
    }

    /**
     * The boxes the viewer may offer in an invite, as permission values.
     *
     * @return list<string>
     */
    #[Computed]
    public function grantable(): array
    {
        return array_values(array_map(
            fn (CollaboratorPermission $permission): string => $permission->value,
            array_filter(
                CollaboratorPermission::applicableTo($this->subject),
                fn (CollaboratorPermission $permission): bool => Gate::allows('grant', [Collaborator::class, $this->subject, $permission]),
            ),
        ));
    }

    public function presetInvite(string $preset): void
    {
        $this->inviteBoxes = $this->presetBoxes($preset);
    }

    /**
     * @param  array<int, int|string>  $ids
     */
    #[On('updateAuthorIds')]
    public function updateAuthorIds(array $ids): void
    {
        $id = array_first($ids);

        $this->inviteeId = $id === null ? null : (int) $id;
    }

    public function save(): void
    {
        $this->resetErrorBag('cells');

        $changes = $this->changes();

        if ($changes === []) {
            Flux::toast(text: __('Nothing has changed.'));

            return;
        }

        $this->validateAction();

        $saved = $this->attempt(
            fn () => resolve(UpdateCollaboratorPermissions::class)
                ->execute($this->freshSubject(), $this->viewer(), $changes, $this->moderation()),
            __('Permissions saved.'),
            errorField: 'cells',
        );

        if ($saved) {
            $this->loadCells();
            $this->reset('inviteeId');

            return;
        }

        $this->reloadKeepingEdits($changes);
    }

    public function remove(int $collaboratorId): void
    {
        $this->validateAction();

        $membership = $this->subject->memberships->firstWhere('id', $collaboratorId);

        if (! $membership instanceof Collaborator) {
            Flux::toast(text: __('That member is no longer on the team.'), variant: 'danger');

            return;
        }

        $this->attempt(
            fn () => resolve(RemoveCollaborator::class)->execute($membership, $this->viewer(), $this->moderation()),
            __(':name was removed from the team.', ['name' => $membership->user->name]),
        );

        $this->syncColumns();
        $this->reset('inviteeId');
    }

    public function cancelInvite(int $invitationId): void
    {
        $this->validateAction();

        $invitation = $this->subject->collaboratorInvitations->firstWhere('id', $invitationId);

        if (! $invitation instanceof CollaboratorInvitation) {
            Flux::toast(text: __('This invite is no longer pending.'), variant: 'danger');

            return;
        }

        $this->attempt(
            fn () => resolve(CancelCollaboratorInvitation::class)->execute($invitation, $this->viewer(), $this->moderation()),
            __('The invite to :name was cancelled.', ['name' => $invitation->user->name]),
        );

        $this->syncColumns();
        $this->reset('inviteeId');
    }

    public function leave(): void
    {
        $viewer = $this->viewer();
        $membership = $this->subject->membershipFor($viewer);

        if (! $membership instanceof Collaborator) {
            Flux::toast(text: __("You're no longer on this team."), variant: 'danger');

            return;
        }

        $left = $this->attempt(
            fn () => resolve(LeaveCollaboration::class)->execute($membership, $viewer),
            __('You left :name.', ['name' => $this->subject->name]),
        );

        if ($left) {
            $this->redirectRoute('dashboard', navigate: true);

            return;
        }

        $this->syncColumns();
        $this->reset('inviteeId');
    }

    public function sendInvite(): void
    {
        $this->validateAction(
            [
                'inviteeId' => 'required|integer',
                'inviteBoxes' => 'array',
                'inviteBoxes.*' => 'string|in:'.implode(',', array_column(CollaboratorPermission::cases(), 'value')),
            ],
            ['inviteeId.required' => __('Choose someone to invite.')],
        );

        $invitee = User::query()->find($this->inviteeId);

        if (! $invitee instanceof User) {
            $this->addError('inviteeId', __('That account no longer exists.'));

            return;
        }

        $sent = $this->attempt(
            fn () => resolve(InviteCollaborator::class)
                ->execute(
                    $this->freshSubject(),
                    $invitee,
                    $this->viewer(),
                    array_map(CollaboratorPermission::from(...), $this->inviteBoxes),
                    $this->moderation(),
                ),
            __('Invite sent to :name.', ['name' => $invitee->name]),
        );

        $this->syncColumns();

        if ($sent) {
            $this->reset('inviteeId');
            $this->inviteBoxes = $this->presetBoxes('maintainer');
            $this->dispatch('modal-close', name: 'collaborator-invite');
        }
    }

    private function ownerLockReason(): string
    {
        return __('The owner holds every permission');
    }

    private function lockReason(Collaborator|CollaboratorInvitation $target, CollaboratorPermission $permission, bool $held): ?string
    {
        $viewer = $this->viewer();
        $gate = Gate::forUser($viewer);

        if (! $this->canEdit) {
            return __("You can't edit this team");
        }

        if ($gate->allows('changePermission', [Collaborator::class, $target, $permission, ! $held])) {
            return null;
        }

        if ($target->user_id === $viewer->id) {
            return __("You can't change your own permissions");
        }

        if ($gate->denies('grant', [Collaborator::class, $this->subject, $permission])) {
            return __("You don't hold this permission");
        }

        return __('Only the owner or staff can remove this');
    }

    /**
     * 'collaborator' gives the Collaborator set, anything else the Maintainer set; either is limited to what the viewer
     * may grant.
     *
     * @return list<string>
     */
    private function presetBoxes(string $preset): array
    {
        $permissions = $preset === 'collaborator'
            ? CollaboratorPermission::collaboratorPreset()
            : CollaboratorPermission::maintainerPreset($this->subject);

        return array_values(array_intersect(
            array_map(fn (CollaboratorPermission $permission): string => $permission->value, $permissions),
            $this->grantable,
        ));
    }

    private function viewer(): User
    {
        $user = Auth::user();

        abort_unless($user instanceof User, 403);

        return $user;
    }

    /**
     * Members and pending invites, keyed like $cells.
     *
     * @return array<string, Collaborator|CollaboratorInvitation>
     */
    private function targets(): array
    {
        $targets = [];

        foreach ($this->subject->memberships as $membership) {
            $targets['m'.$membership->id] = $membership;
        }

        foreach ($this->subject->collaboratorInvitations as $invitation) {
            $targets['i'.$invitation->id] = $invitation;
        }

        return $targets;
    }

    private function roleLabel(Collaborator $membership): string
    {
        return match (true) {
            $membership->isManager() => __('Manager'),
            $membership->holds(CollaboratorPermission::ManageVersions) => __('Maintainer'),
            default => __('Collaborator'),
        };
    }

    /**
     * The boxes as stored now, keyed like $cells.
     *
     * @return array<string, array<string, bool>>
     */
    private function currentCells(): array
    {
        $cells = [];

        foreach ($this->targets() as $key => $target) {
            $held = $target instanceof Collaborator ? $target->permissions() : $target->permissions->all();

            foreach (CollaboratorPermission::applicableTo($this->subject) as $permission) {
                $cells[$key][$permission->value] = in_array($permission, $held, true);
            }
        }

        return $cells;
    }

    private function loadCells(): void
    {
        $this->original = $this->currentCells();
        $this->cells = $this->original;
    }

    /**
     * Reloads both arrays, then puts back the unsaved ticks wherever the viewer may still change that box, so a refused
     * save can be fixed (a staff reason added, say) and sent again.
     *
     * @param  list<array{target: 'member'|'invitation', id: int, permission: CollaboratorPermission, grant: bool}>  $staged
     */
    private function reloadKeepingEdits(array $staged): void
    {
        $this->loadCells();

        foreach ($staged as ['target' => $target, 'id' => $id, 'permission' => $permission, 'grant' => $grant]) {
            $key = ($target === 'member' ? 'm' : 'i').$id;

            if (isset($this->cells[$key]) && $this->lockedReason($key, $permission->value) === null) {
                $this->cells[$key][$permission->value] = $grant;
            }
        }
    }

    /**
     * Adds whoever joined since the page loaded, at their stored boxes, and drops whoever left. Everyone else keeps
     * the state the page loaded and any unsaved ticks, so Save still sends only what this viewer changed.
     */
    private function syncColumns(): void
    {
        $current = $this->currentCells();

        // The invite picker is keyed on the team and remounts empty when it changes, so the pick it held goes too.
        if (array_diff_key($current, $this->original) !== [] || array_diff_key($this->original, $current) !== []) {
            $this->reset('inviteeId');
        }

        $this->original = array_intersect_key($this->original, $current) + $current;
        $this->cells = array_intersect_key($this->cells, $current) + $current;
    }

    /**
     * @return list<array{target: 'member'|'invitation', id: int, permission: CollaboratorPermission, grant: bool}>
     */
    private function changes(): array
    {
        $changes = [];

        foreach ($this->original as $key => $permissions) {
            foreach ($permissions as $value => $held) {
                $ticked = (bool) ($this->cells[$key][$value] ?? $held);

                if ($ticked !== $held) {
                    $changes[] = [
                        'target' => str_starts_with($key, 'm') ? 'member' : 'invitation',
                        'id' => (int) mb_substr($key, 1),
                        'permission' => CollaboratorPermission::from($value),
                        'grant' => $ticked,
                    ];
                }
            }
        }

        return $changes;
    }

    /**
     * Read straight from the database: the actions judge moderation by the grants as they are now, not as this page
     * loaded them.
     */
    private function freshSubject(): Mod|Addon
    {
        return $this->subject->fresh() ?? abort(404);
    }

    /**
     * Passed whenever the panel is filled in; the action decides whether the change needs it.
     */
    private function moderation(): ?StaffModeration
    {
        if (! $this->showStaffPanel || blank($this->moderationReason) || blank($this->moderationUserMessage)) {
            return null;
        }

        return new StaffModeration($this->moderationReason, $this->moderationUserMessage);
    }

    /**
     * @param  array<string, string>  $rules
     * @param  array<string, string>  $messages
     */
    private function validateAction(array $rules = [], array $messages = []): void
    {
        if ($this->showStaffPanel) {
            $presence = $this->staffPanelRequired ? 'required' : 'nullable';
            $rules['moderationReason'] = $presence.'|string|max:1000';
            $rules['moderationUserMessage'] = $presence.'|string|max:1000';
        }

        if ($rules !== []) {
            $this->validate($rules, $messages, [
                'moderationReason' => __('reason'),
                'moderationUserMessage' => __('message to the user'),
            ]);
        }
    }

    /**
     * Runs a team action. A refusal, including a policy denial on a page that went stale, becomes a toast rather than
     * an error page. Either way the cached team is dropped, so the caller reloads what's stored now.
     *
     * @param  string|null  $errorField  Also keeps the refusal on the page. Livewire drops it on the next request unless this names a property.
     */
    private function attempt(Closure $action, string $success, ?string $errorField = null): bool
    {
        try {
            $this->withModerationReport($this->moderationReason, $action);
        } catch (CollaboratorActionException|AuthorizationException $exception) {
            $this->forgetTeam();

            $refusal = $exception instanceof CollaboratorActionException
                ? $exception->getMessage()
                : __("You're no longer allowed to make that change.");

            Flux::toast(text: $refusal, variant: 'danger');

            if ($errorField !== null) {
                $this->addError($errorField, $refusal);
            }

            return false;
        }

        $this->forgetTeam();
        $this->reset('moderationReason', 'moderationUserMessage');
        $this->resetModerationReport();

        Flux::toast(text: $success, variant: 'success');

        return true;
    }

    private function forgetTeam(): void
    {
        unset(
            $this->subject,
            $this->canEdit,
            $this->showStaffPanel,
            $this->staffPanelRequired,
            $this->columns,
            $this->locks,
            $this->manageWarningTargets,
            $this->grantable,
        );
    }
};
