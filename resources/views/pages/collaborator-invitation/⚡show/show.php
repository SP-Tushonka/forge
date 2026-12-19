<?php

declare(strict_types=1);

use App\Actions\Collaborators\AcceptCollaboratorInvitation;
use App\Actions\Collaborators\DeclineCollaboratorInvitation;
use App\Enums\CollaboratorPermission;
use App\Exceptions\CollaboratorActionException;
use App\Models\Addon;
use App\Models\Collaborator;
use App\Models\CollaboratorInvitation;
use App\Models\Mod;
use App\Models\User;
use Flux\Flux;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Component;

new #[Layout('layouts::base')] class extends Component
{
    #[Locked]
    public int $invitationId;

    public function mount(int $invitationId): void
    {
        $this->invitationId = $invitationId;
    }

    /**
     * Null when missing, cancelled or someone else's. A void invite (no permissions) is hidden by the view.
     */
    #[Computed]
    public function invitation(): ?CollaboratorInvitation
    {
        $invitation = CollaboratorInvitation::query()->with(['authorable', 'invitedBy'])->find($this->invitationId);

        return $invitation instanceof CollaboratorInvitation && Gate::allows('respond', [Collaborator::class, $invitation])
            ? $invitation
            : null;
    }

    /**
     * Surviving boxes in enum declaration order, which an edited invite may not have stored in.
     *
     * @return list<CollaboratorPermission>
     */
    #[Computed]
    public function permissions(): array
    {
        if (! $this->invitation instanceof CollaboratorInvitation) {
            return [];
        }

        $surviving = AcceptCollaboratorInvitation::survivingPermissions($this->invitation);

        return array_values(array_filter(
            CollaboratorPermission::cases(),
            fn (CollaboratorPermission $permission): bool => in_array($permission, $surviving, true),
        ));
    }

    public function accept(): void
    {
        $invitation = $this->invitation;

        if (! $invitation instanceof CollaboratorInvitation) {
            return;
        }

        try {
            resolve(AcceptCollaboratorInvitation::class)->execute($invitation, $this->viewer());
        } catch (CollaboratorActionException $collaboratorActionException) {
            Flux::toast(text: $collaboratorActionException->getMessage(), variant: 'danger');
            unset($this->invitation, $this->permissions);

            return;
        }

        $subject = $invitation->authorable;

        Flux::toast(text: __('You joined :name.', ['name' => $subject->name]), variant: 'success');

        $this->redirect($this->collaboratorsUrl($subject), navigate: true);
    }

    public function decline(): void
    {
        $invitation = $this->invitation;

        if (! $invitation instanceof CollaboratorInvitation) {
            return;
        }

        try {
            resolve(DeclineCollaboratorInvitation::class)->execute($invitation, $this->viewer());
        } catch (CollaboratorActionException $collaboratorActionException) {
            Flux::toast(text: $collaboratorActionException->getMessage(), variant: 'danger');
            unset($this->invitation, $this->permissions);

            return;
        }

        Flux::toast(text: __('Invite declined.'), variant: 'success');

        $this->redirectRoute('notifications', navigate: true);
    }

    private function collaboratorsUrl(Mod|Addon $subject): string
    {
        return $subject instanceof Mod
            ? route('mod.collaborators', ['modId' => $subject->id, 'slug' => $subject->slug])
            : route('addon.collaborators', ['addonId' => $subject->id, 'slug' => $subject->slug]);
    }

    private function viewer(): User
    {
        $user = Auth::user();

        abort_unless($user instanceof User, 403);

        return $user;
    }
};
