<?php

declare(strict_types=1);

use App\Exceptions\DiscordLinkRefusedException;
use App\Models\User;
use App\Services\DiscordLinkService;
use Flux\Flux;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Component;

new class extends Component
{
    /**
     * Store the current user.
     */
    #[Locked]
    public User $user;

    /**
     * Controls the confirmation modal visibility.
     */
    public bool $confirmingConnectionDeletion = false;

    /**
     * Stores the ID of the connection to be deleted.
     */
    #[Locked]
    public ?string $selectedConnectionId = null;

    /**
     * Controls the email mismatch warning modal visibility.
     */
    public bool $confirmingDiscordLink = false;

    #[Locked]
    public ?string $pendingDiscordName = null;

    #[Locked]
    public ?string $pendingDiscordEmail = null;

    /**
     * @var array{variant: string, message: string}|null
     */
    #[Locked]
    public ?array $linkStatus = null;

    /**
     * Initializes the component by loading the user's OAuth connections.
     */
    public function mount(): void
    {
        /** @var User $user */
        $user = auth()->user();
        $this->user = $user;

        /** @var array{variant: string, message: string}|null $status */
        $status = session()->pull(DiscordLinkService::STATUS);
        $this->linkStatus = $status;

        $pending = resolve(DiscordLinkService::class)->pending($user);

        if ($pending !== null) {
            $identity = $pending['identity'];
            $this->pendingDiscordName = $identity->name !== '' ? $identity->name : $identity->nickname;
            $this->pendingDiscordEmail = $identity->email;
            $this->confirmingDiscordLink = true;
        }
    }

    /**
     * Links the Discord account held in the session after the member accepts the email mismatch.
     */
    public function linkDiscordAnyway(): void
    {
        $this->confirmingDiscordLink = false;

        $service = resolve(DiscordLinkService::class);
        $pending = $service->pending($this->user);

        if ($pending === null) {
            $this->linkStatus = ['variant' => 'danger', 'message' => DiscordLinkService::EXPIRED];

            return;
        }

        try {
            $service->link($this->user, $pending['identity']);
        } catch (DiscordLinkRefusedException $discordLinkRefusedException) {
            $service->forgetPending();
            $this->linkStatus = ['variant' => 'danger', 'message' => $discordLinkRefusedException->getMessage()];

            return;
        }

        $service->forgetPending();

        if ($pending['return'] !== null) {
            $this->redirect($pending['return']);

            return;
        }

        $this->user->refresh();
        $this->linkStatus = ['variant' => 'success', 'message' => DiscordLinkService::LINKED];
    }

    /**
     * Discards the pending Discord link.
     */
    public function cancelDiscordLink(): void
    {
        resolve(DiscordLinkService::class)->forgetPending();
        $this->confirmingDiscordLink = false;
    }

    /**
     * Sets up the deletion confirmation.
     */
    public function confirmConnectionDeletion(string $connectionId): void
    {
        $this->confirmingConnectionDeletion = true;
        $this->selectedConnectionId = $connectionId;
    }

    /**
     * Deletes the selected OAuth connection.
     */
    public function deleteConnection(): void
    {
        $connection = $this->user->oauthConnections()->find($this->selectedConnectionId);

        // Ensure the user is authorized to delete the connection.
        $this->authorize('delete', $connection);

        // The user must have a password set before removing an OAuth connection.
        if ($this->user->password === null) {
            $this->addError('password_required', __('You must set a password before removing an OAuth connection.'));
            $this->confirmingConnectionDeletion = false;

            return;
        }

        if ($connection) {
            $connection->delete();

            $this->user->refresh();
            $this->confirmingConnectionDeletion = false;
            $this->selectedConnectionId = null;

            Flux::toast(heading: 'Connection Removed', text: 'Your OAuth connection has been removed.', variant: 'success');
        } else {
            Flux::toast(heading: 'Connection Not Found', text: 'We could not find that OAuth connection.', variant: 'danger');
        }
    }

    /**
     * Refreshes the user instance.
     */
    #[On('saved')]
    public function refreshUser(): void
    {
        $this->user->refresh();
    }
};
