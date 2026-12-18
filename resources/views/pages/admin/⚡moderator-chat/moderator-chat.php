<?php

declare(strict_types=1);

use App\Events\MessageRead;
use App\Events\UserStartedTyping;
use App\Events\UserStoppedTyping;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\Report;
use App\Models\User;
use App\Services\ModeratorChatService;
use Flux\Flux;
use Illuminate\Broadcasting\BroadcastException;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Renderless;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

new #[Layout('layouts::base')] #[Title('Moderator Chats - The Forge')] class extends Component
{
    use WithPagination;

    /** Either open or closed. */
    #[Url]
    public string $status = 'open';

    #[Locked]
    public ?string $conversationHash = null;

    public string $messageText = '';

    public bool $isTyping = false;

    public function mount(?string $conversationHash = null): void
    {
        $this->authorize('viewAny', Report::class);

        $this->conversationHash = $conversationHash;

        $this->markRead();
    }

    public function updatedStatus(): void
    {
        $this->resetPage(pageName: 'chats-page');
    }

    /**
     * Staff's own Moderator chats are left out: those they read as the user.
     *
     * @return LengthAwarePaginator<int, Conversation>
     */
    #[Computed]
    public function chats(): LengthAwarePaginator
    {
        $viewerId = (int) Auth::id();
        $query = $this->status === 'closed'
            ? Conversation::query()->closedModeratorChats()
            : Conversation::query()->openModeratorChats();

        return $query
            ->where('user1_id', '!=', $viewerId)
            ->where('user2_id', '!=', $viewerId)
            ->with(['user1', 'user2', 'lastMessage.author'])
            ->orderByDesc('last_message_at')
            ->orderByDesc('id')
            ->paginate(25, pageName: 'chats-page');
    }

    #[Computed]
    public function selected(): ?Conversation
    {
        if ($this->conversationHash === null) {
            return null;
        }

        $conversation = Conversation::query()
            ->with(['user1', 'user2'])
            ->where('hash_id', $this->conversationHash)
            ->firstOrFail();

        $this->authorize('moderate', $conversation);

        return $conversation;
    }

    /**
     * @return Collection<int, Message>
     */
    #[Computed]
    public function thread(): Collection
    {
        return $this->selected?->messages()->with('author')->orderBy('id')->get() ?? new Collection();
    }

    /**
     * Another staff member has written in the chat and the viewer hasn't yet.
     */
    #[Computed]
    public function needsJoinWarning(): bool
    {
        $authorIds = $this->thread->pluck('author_id')->filter();

        return $authorIds->isNotEmpty() && ! $authorIds->contains(Auth::id());
    }

    #[Computed]
    public function moderatorId(): ?int
    {
        return User::moderatorAccountId();
    }

    /**
     * Only needed once a chat is selected, which implies the account exists.
     */
    #[Computed]
    public function moderator(): User
    {
        return User::moderatorAccount();
    }

    #[Computed]
    public function isSubscribed(): bool
    {
        $staff = Auth::user();

        return $this->selected instanceof Conversation
            && $staff instanceof User
            && resolve(ModeratorChatService::class)->isSubscribed($this->selected, $staff);
    }

    #[Computed]
    public function moderationEmailsOff(): bool
    {
        return ! (Auth::user()?->email_moderation_notifications_enabled ?? true);
    }

    public function toggleSubscription(): void
    {
        $staff = Auth::user();
        abort_unless($staff instanceof User, 403);

        $conversation = $this->selected;

        if (! $conversation instanceof Conversation || $conversation->isClosed()) {
            return;
        }

        $subscribed = ! $this->isSubscribed;
        resolve(ModeratorChatService::class)->setSubscribed($conversation, $staff, $subscribed);
        unset($this->isSubscribed);

        Flux::toast(
            text: $subscribed ? __("You'll get an email when the user replies.") : __("You won't get emails about this chat anymore."),
            variant: 'success',
        );
    }

    public function refreshChat(): void
    {
        $this->markRead();
    }

    public function send(): void
    {
        $staff = Auth::user();
        abort_unless($staff instanceof User, 403);

        $conversation = $this->selected;

        if (! $conversation instanceof Conversation || $conversation->isClosed()) {
            return;
        }

        $this->validate(['messageText' => 'required|string|max:1000']);

        resolve(ModeratorChatService::class)->postStaffReply($conversation, $staff, mb_trim($this->messageText));

        $this->messageText = '';
        $this->stopTyping();

        unset($this->thread, $this->needsJoinWarning, $this->chats);

        $this->dispatch('moderator-chat-sent');
    }

    /**
     * Clears Waiting for all staff. Only the message the viewer was looking at is dismissed, so a reply that arrived
     * since then stays waiting.
     */
    public function markViewed(int $messageId): void
    {
        $conversation = $this->selected;

        if ($conversation instanceof Conversation && $conversation->isWaitingOnStaff($this->moderatorId)) {
            $dismissed = Conversation::query()
                ->whereKey($conversation->id)
                ->where('last_message_id', $messageId)
                ->update(['waiting_dismissed_message_id' => $messageId]);

            if ($dismissed === 0) {
                Flux::toast(text: __('A new message arrived. Read it before marking the chat viewed.'), variant: 'warning');
            } else {
                $this->dispatch('moderator-chat-waiting-changed');
            }
        }

        unset($this->selected, $this->chats);
    }

    #[Renderless]
    public function startTyping(): void
    {
        $conversation = $this->selected;

        if ($this->isTyping || ! $conversation instanceof Conversation || $conversation->isClosed()) {
            return;
        }

        $this->isTyping = true;
        $this->broadcastSafely(new UserStartedTyping($conversation, $this->moderator));
    }

    #[Renderless]
    public function stopTyping(): void
    {
        $conversation = $this->selected;

        if (! $this->isTyping || ! $conversation instanceof Conversation) {
            return;
        }

        $this->isTyping = false;
        $this->broadcastSafely(new UserStoppedTyping($conversation, $this->moderator));
    }

    /**
     * Read receipts go out as Moderator, and only when something was unread, so the user's page isn't refreshed on
     * every poll.
     */
    private function markRead(): void
    {
        $conversation = $this->selected;

        if (! $conversation instanceof Conversation || $conversation->getUnreadCountForUser($this->moderator) === 0) {
            return;
        }

        $conversation->markReadBy($this->moderator);
        $this->broadcastSafely(new MessageRead($conversation, $this->moderator));
    }

    /**
     * Broadcast without letting a websocket outage fail the request; the change is already stored.
     */
    private function broadcastSafely(ShouldBroadcast $event): void
    {
        try {
            broadcast($event)->toOthers();
        } catch (BroadcastException $broadcastException) {
            Log::warning('Moderator chat broadcast failed; realtime update skipped.', [
                'event' => $event::class,
                'exception' => $broadcastException->getMessage(),
            ]);
        }
    }
};
