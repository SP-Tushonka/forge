<div
    x-data="{
        init() {
                // Check for deep linked comment on page load
                const match = window.location.hash.match(/comment-(\d+)/);
                if (!match) return;
    
                // Defer until Livewire has finished its initial commit so $wire is ready.
                this.$nextTick(() => {
                    if (this.$wire?.handleDeepLink) {
                        this.$wire.handleDeepLink(parseInt(match[1], 10));
                    }
                });
            },
            scrollToAnchor(anchorId) {
                if (!anchorId) return;
                const deadline = performance.now() + 3000;
                const attempt = () => {
                    const element = document.getElementById(anchorId);
                    if (element) {
                        element.scrollIntoView({ block: 'start' });
                        const highlightTarget = element.parentElement?.parentElement ?? element;
                        const colorClasses = ['bg-sky-700'];
                        const transitionClasses = ['transition-colors', 'duration-1000'];
                        highlightTarget.classList.add(...transitionClasses, ...colorClasses);
                        setTimeout(() => highlightTarget.classList.remove(...colorClasses), 1500);
                        setTimeout(() => highlightTarget.classList.remove(...transitionClasses), 2500);
                        return;
                    }
                    if (performance.now() < deadline) {
                        setTimeout(attempt, 50);
                    }
                };
                setTimeout(attempt, 0);
            }
    }"
    @scroll-to-comment.window="scrollToAnchor($event.detail.anchorId)"
>
    @if ($visibleRootComments->count() === 0 && $commentable->canReceiveComments())
        <x-comment.empty-state
            :is-guest="auth()->guest()"
            :can-comment="auth()->check() && CachedGate::allows('create', [App\Models\Comment::class, $commentable])"
            :commentable="$commentable"
        />
    @endif

    @auth
        @if (CachedGate::allows('create', [App\Models\Comment::class, $commentable]))
            <div class="mb-6 rounded-xl bg-gray-950 p-6 shadow-md shadow-gray-950 drop-shadow-2xl filter-none">
                <div class="mb-4 flex items-center justify-between">
                    <h2 class="text-xl font-bold text-white">
                        {{ __('Discussion') }}
                        <span class="font-normal text-slate-400">{{ '(' . $this->commentCount . ')' ?? '' }}</span>
                    </h2>

                    <flux:button
                        wire:click="toggleSubscription"
                        data-test="subscription-toggle"
                        variant="{{ $isSubscribed ? 'primary' : 'outline' }}"
                        icon="eye"
                        size="sm"
                    >
                        {{ $isSubscribed ? __('Watching comments') : __('Watch comments') }}
                    </flux:button>
                </div>
                <div class="flex items-start">
                    <div class="mr-3">
                        <flux:avatar
                            src="{{ auth()->user()->profile_photo_url }}"
                            color="auto"
                            color:seed="{{ auth()->user()->id }}"
                            circle="circle"
                        />
                    </div>
                    <div class="min-w-0 flex-1">
                        <x-comment.form
                            form-key="newCommentBody"
                            data-test="new-comment-body"
                            submit-action="createComment"
                            submit-text="{{ __('Post Comment') }}"
                            :show-update-request-warning="!$this->trustedCommenter"
                        />
                    </div>
                </div>
            </div>
        @else
            <div class="mb-6 rounded-xl bg-gray-950 p-6 shadow-md shadow-gray-950 drop-shadow-2xl filter-none">
                <div class="py-8 text-center text-gray-400">
                    <flux:icon.chat-bubble-left-ellipsis class="mx-auto mb-4 h-12 w-12 opacity-50" />
                    @if (!$commentable->canReceiveComments())
                        <h3 class="mb-2 text-lg font-medium text-gray-100">{{ __('Comments Disabled') }}
                        </h3>
                        <p>{{ __('Comments are disabled.') }}</p>
                    @elseif (!auth()->user()->hasVerifiedEmail())
                        <h3 class="mb-2 text-lg font-medium text-gray-100">
                            {{ __('Email Verification Required') }}</h3>
                        <p class="mb-4">{{ __('Please verify your email address to participate in discussions.') }}</p>
                        <flux:button
                            href="{{ route('verification.notice') }}"
                            size="sm"
                        >{{ __('Verify Email') }}</flux:button>
                    @elseif ($this->commentBanNotice)
                        <h3 class="mb-2 text-lg font-medium text-gray-100">{{ __('Cannot Comment') }}
                        </h3>
                        <p data-test="comment-banned-notice">{{ $this->commentBanNotice }}</p>
                    @else
                        <h3 class="mb-2 text-lg font-medium text-gray-100">{{ __('Cannot Comment') }}
                        </h3>
                        <p>{{ __('You do not have permission to comment on this content.') }}</p>
                    @endif
                </div>
            </div>
        @endif
    @endauth

    @if ($rootComments->hasPages() && $visibleRootComments->count() > 0)
        <div class="mb-4">
            {{ $rootComments->onEachSide(1)->links(data: ['scrollTo' => '#comments']) }}
        </div>
    @endif

    @foreach ($visibleRootComments as $comment)
        <div
            wire:key="comment-container-{{ $comment->id }}"
            class="comment-container-{{ $comment->id }} relative mb-4 last:mb-0"
            x-data="{
                commentId: {{ $comment->id }},
                isExpanded: true,
                init() {
                    const storageKey = 'comment-expanded-' + this.commentId;
                    const saved = localStorage.getItem(storageKey);
                    if (saved !== null) {
                        this.isExpanded = saved === 'true';
                    }
                },
                toggleExpanded() {
                    this.isExpanded = !this.isExpanded;
                    const storageKey = 'comment-expanded-' + this.commentId;
                    localStorage.setItem(storageKey, this.isExpanded.toString());
                }
            }"
        >
            <livewire:ribbon.comment
                wire:key="ribbon-comment-{{ $comment->id }}"
                :comment-id="$comment->id"
                :spam-status="$comment->spam_status->value"
                :can-see-ribbon="$permissions->can($comment->id, 'seeRibbon')"
            />
            <div
                wire:key="comment-{{ $comment->id }}"
                class="rounded-xl bg-gray-950 p-6 shadow-md shadow-gray-950 drop-shadow-2xl filter-none"
            >
                <x-comment.display
                    :comment="$comment"
                    :permissions="$permissions"
                    :manager="$this"
                    :commentable="$commentable"
                />

                <div
                    x-show="isExpanded"
                    x-collapse
                >
                    @if (($showDescendants[$comment->id] ?? false) && isset($loadedDescendants[$comment->id]))
                        <div class="mt-4 space-y-4">
                            @foreach ($loadedDescendants[$comment->id] as $reply)
                                <div
                                    wire:key="reply-container-{{ $reply->id }}"
                                    class="relative"
                                >
                                    <livewire:ribbon.comment
                                        wire:key="ribbon-reply-{{ $reply->id }}"
                                        :comment-id="$reply->id"
                                        :spam-status="$reply->spam_status->value"
                                        :can-see-ribbon="$permissions->can($reply->id, 'seeRibbon')"
                                    />
                                    <div
                                        id="reply-container-{{ $reply->id }}"
                                        wire:key="reply-{{ $reply->id }}"
                                        class="rounded-xl bg-gray-900 p-6 shadow-md shadow-gray-950 drop-shadow-2xl filter-none"
                                    >
                                        <x-comment.display
                                            :comment="$reply"
                                            :permissions="$permissions"
                                            :manager="$this"
                                            :is-reply="true"
                                            :commentable="$commentable"
                                        />
                                    </div>
                                </div>
                            @endforeach
                        </div>
                    @endif
                </div>
            </div>
        </div>
    @endforeach

    @if ($rootComments->hasPages() && $visibleRootComments->count() > 0)
        <div class="mt-4">
            {{ $rootComments->onEachSide(1)->links(data: ['scrollTo' => '#comments']) }}
        </div>
    @endif

    {{-- Remove Comment Modal --}}
    @if ($showDeleteModal)
        <x-moderation.confirm-modal
            wire:model.self="showDeleteModal"
            icon="trash"
            color="red"
            :heading="__('Remove Comment')"
            :subheading="__('This action cannot be undone')"
            :confirm-label="__('Remove Comment')"
            confirm-wire="deleteComment"
            confirm-test="confirm-delete-comment"
            cancel-test="cancel-delete-comment"
        >
            <flux:text class="text-sm text-gray-300">
                {{ $deleteModalMessage }}
            </flux:text>
        </x-moderation.confirm-modal>
    @endif

    {{-- Hide Comment Modal --}}
    @if ($showSoftDeleteModal)
        @php($asksUserMessage = $this->showModerationUserMessage($softDeletingCommentId))
        <x-moderation.confirm-modal
            wire:model.self="showSoftDeleteModal"
            link-report
            warn
            :report-target="$this->moderatedComment"
            icon="eye-slash"
            color="amber"
            :heading="__('Soft-delete Comment')"
            :subheading="__('Comment will be hidden but can be restored')"
            :confirm-label="__('Soft-delete Comment')"
            confirm-wire="softDeleteComment"
            reason="required"
            :user-message="$asksUserMessage"
        >
            <flux:text class="text-sm text-gray-300">
                {{ __('This comment will be hidden from regular users but can be restored later by moderators.') }}
            </flux:text>
        </x-moderation.confirm-modal>
    @endif

    {{-- Mod Owner Soft-delete Comment Modal --}}
    @if ($showModOwnerSoftDeleteModal)
        <x-moderation.confirm-modal
            wire:model.self="showModOwnerSoftDeleteModal"
            icon="eye-slash"
            color="amber"
            :heading="__('Soft-delete Comment')"
            :subheading="__('Hide comment from public view')"
            :confirm-label="__('Soft-delete Comment')"
            confirm-wire="modOwnerSoftDeleteComment"
        >
            <flux:text class="text-sm text-gray-300">
                {{ __('Are you sure you want to soft-delete this comment? The comment will be hidden from public view but can be restored by moderators.') }}
            </flux:text>
        </x-moderation.confirm-modal>
    @endif

    {{-- Mod Owner Restore Comment Modal --}}
    @if ($showModOwnerRestoreModal)
        <x-moderation.confirm-modal
            wire:model.self="showModOwnerRestoreModal"
            icon="arrow-path"
            color="green"
            :heading="__('Restore Comment')"
            :subheading="__('Make comment visible again')"
            :confirm-label="__('Restore Comment')"
            confirm-wire="modOwnerRestoreComment"
        >
            <flux:text class="text-sm text-gray-300">
                {{ __('Are you sure you want to restore this comment? The comment will become visible to all users again.') }}
            </flux:text>
        </x-moderation.confirm-modal>
    @endif

    {{-- Permanently Remove Comment Modal --}}
    @if ($showHardDeleteModal)
        @php($asksUserMessage = $this->showModerationUserMessage($hardDeletingCommentId))
        <x-moderation.confirm-modal
            wire:model.self="showHardDeleteModal"
            link-report
            warn
            :report-target="$this->moderatedComment"
            icon="trash"
            color="red"
            :heading="__('Permanently Remove Comment')"
            :subheading="__('This action is irreversible')"
            :confirm-label="__('Remove Permanently')"
            confirm-wire="hardDeleteComment"
            reason="required"
            :user-message="$asksUserMessage"
            danger-note="Permanent deletion"
        >
            <flux:text class="text-sm text-gray-300">
                {{ __('You are about to permanently remove this comment. This action cannot be undone.') }}
            </flux:text>

            @if ($hardDeleteDescendantCount > 0)
                <div class="rounded-lg border border-amber-700 bg-amber-950/30 p-4">
                    <div class="flex items-start gap-3">
                        <flux:icon
                            name="exclamation-triangle"
                            class="mt-0.5 h-5 w-5 flex-shrink-0 text-amber-600"
                        />
                        <div>
                            <flux:text class="text-sm font-medium text-amber-200">
                                {{ __('Attention!') }}
                            </flux:text>
                            <flux:text class="mt-1 text-sm text-amber-300">
                                {{ __('This will also permanently delete :count replies in this comment thread. Consider using soft-delete instead if you want to preserve the replies.', ['count' => $hardDeleteDescendantCount]) }}
                            </flux:text>
                        </div>
                    </div>
                </div>
            @endif
        </x-moderation.confirm-modal>
    @endif

    {{-- Pin Comment Modal --}}
    @if ($showPinModal)
        <x-moderation.confirm-modal
            wire:model.self="showPinModal"
            :link-report="auth()->user()?->isModOrAdmin()"
            :report-target="$this->moderatedComment"
            icon="bookmark"
            color="blue"
            :heading="__('Pin Comment')"
            :subheading="__('Highlight important comment')"
            :confirm-label="__('Pin Comment')"
            confirm-wire="pinComment"
            reason="optional"
            confirm-test="confirm-pin-comment"
        >
            <flux:text class="text-sm text-gray-300">
                {{ __('Are you sure you want to pin this comment? Pinned comments appear at the top of the comment section.') }}
            </flux:text>
        </x-moderation.confirm-modal>
    @endif

    {{-- Unpin Comment Modal --}}
    @if ($showUnpinModal)
        <x-moderation.confirm-modal
            wire:model.self="showUnpinModal"
            :link-report="auth()->user()?->isModOrAdmin()"
            :report-target="$this->moderatedComment"
            icon="bookmark-slash"
            color="amber"
            :heading="__('Unpin Comment')"
            :subheading="__('Remove from pinned section')"
            :confirm-label="__('Unpin Comment')"
            confirm-wire="unpinComment"
            reason="optional"
            confirm-test="confirm-unpin-comment"
        >
            <flux:text class="text-sm text-gray-300">
                {{ __('Are you sure you want to unpin this comment? It will no longer appear at the top of the comment section.') }}
            </flux:text>
        </x-moderation.confirm-modal>
    @endif

    {{-- Staff Already Acted Modal --}}
    @if ($showStaffModeratedModal)
        <flux:modal
            wire:model.self="showStaffModeratedModal"
            class="md:w-[500px] lg:w-[600px]"
        >
            <div class="space-y-0">
                {{-- Header Section --}}
                <div class="mb-6 border-b border-gray-700 pb-6">
                    <div class="flex items-center gap-3">
                        <flux:icon
                            name="shield-exclamation"
                            class="h-8 w-8 text-amber-600"
                        />
                        <div>
                            <flux:heading
                                size="xl"
                                class="text-gray-100"
                            >
                                {{ __('Action Not Available') }}
                            </flux:heading>
                            <flux:text class="mt-1 text-sm text-gray-400">
                                {{ __('This comment is under moderator control') }}
                            </flux:text>
                        </div>
                    </div>
                </div>

                {{-- Content Section --}}
                <div class="space-y-4">
                    <flux:text class="text-sm text-gray-300">
                        {{ __('Cannot perform action as a moderator has already acted on this comment. Reversing or repeating a moderator decision is not something authors can do.') }}
                    </flux:text>

                    <flux:text class="text-sm text-gray-400">
                        {{ __('If you believe this is a mistake, please report the comment so a moderator can take another look.') }}
                    </flux:text>
                </div>

                {{-- Footer Actions --}}
                <div class="mt-6 flex items-center justify-end gap-3 border-t border-gray-700 pt-6">
                    <flux:button
                        x-on:click="$wire.showStaffModeratedModal = false"
                        data-test="dismiss-staff-moderated"
                        variant="primary"
                        size="sm"
                    >
                        {{ __('Understood') }}
                    </flux:button>
                </div>
            </div>
        </flux:modal>
    @endif

    {{-- Mark as Spam Modal --}}
    @if ($showMarkAsSpamModal)
        @php($asksUserMessage = $this->showModerationUserMessage($spamActionCommentId))
        <x-moderation.confirm-modal
            wire:model.self="showMarkAsSpamModal"
            link-report
            warn
            :report-target="$this->moderatedComment"
            icon="shield-exclamation"
            color="red"
            :heading="__('Mark as Spam')"
            :subheading="__('Flag content as spam')"
            :confirm-label="__('Mark as Spam')"
            confirm-wire="markCommentAsSpam"
            reason="required"
            :user-message="$asksUserMessage"
        >
            <flux:text class="text-sm text-gray-300">
                {{ __('This comment will be marked as spam and hidden from regular users.') }}
            </flux:text>
        </x-moderation.confirm-modal>
    @endif

    {{-- Mark as Clean Modal --}}
    @if ($showMarkAsCleanModal)
        <x-moderation.confirm-modal
            wire:model.self="showMarkAsCleanModal"
            link-report
            :report-target="$this->moderatedComment"
            icon="shield-check"
            color="green"
            :heading="__('Mark as Clean')"
            :subheading="__('Confirm content is not spam')"
            :confirm-label="__('Mark as Clean')"
            confirm-wire="markCommentAsHam"
            reason="optional"
        >
            <flux:text class="text-sm text-gray-300">
                {{ __('Are you sure you want to mark this comment as clean? This will remove any spam flags and make it visible to all users.') }}
            </flux:text>
        </x-moderation.confirm-modal>
    @endif

    {{-- Check for Spam Modal --}}
    @if ($showCheckForSpamModal)
        <x-moderation.confirm-modal
            wire:model.self="showCheckForSpamModal"
            icon="magnifying-glass"
            color="blue"
            :heading="__('Check for Spam')"
            :subheading="__('Analyze comment for spam content')"
            :confirm-label="__('Check for Spam')"
            confirm-wire="checkCommentForSpam"
        >
            <flux:text class="text-sm text-gray-300">
                {{ __('This will send the comment to the spam detection service for analysis. The system will automatically flag it if spam is detected.') }}
            </flux:text>
        </x-moderation.confirm-modal>
    @endif

    {{-- Restore Comment Modal --}}
    @if ($showRestoreModal)
        @php($asksUserMessage = $this->showModerationUserMessage($restoringCommentId))
        <x-moderation.confirm-modal
            wire:model.self="showRestoreModal"
            link-report
            :report-target="$this->moderatedComment"
            icon="arrow-path"
            color="green"
            :heading="__('Restore Comment')"
            :subheading="__('Make comment visible again')"
            :confirm-label="__('Restore Comment')"
            confirm-wire="restoreComment"
            reason="required"
            :user-message="$asksUserMessage"
        >
            <flux:text class="text-sm text-gray-300">
                {{ __('Are you sure you want to restore this comment? It will become visible to users again.') }}
            </flux:text>
        </x-moderation.confirm-modal>
    @endif

    {{-- Version History Modal --}}
    <flux:modal
        wire:model="showVersionModal"
        class="max-w-2xl"
    >
        @if ($this->viewingVersion && $this->viewingVersionComment)
            <div class="space-y-4">
                <flux:heading size="lg">
                    {{ __('Version :number', ['number' => $this->viewingVersion->version_number]) }}
                </flux:heading>

                <div class="text-sm text-gray-400">
                    {{ __('By') }} {{ $this->viewingVersionComment->user->name }}
                    {{ __('on') }} {{ $this->viewingVersion->created_at->format('F j, Y \a\t g:i A') }}
                </div>

                <flux:separator />

                <div class="user-markdown text-slate-200">
                    {!! $this->viewingVersion->body_html !!}
                </div>
            </div>
        @endif
    </flux:modal>
</div>
