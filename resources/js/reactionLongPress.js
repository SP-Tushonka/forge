import { Alpine } from '../../vendor/livewire/livewire/dist/livewire.esm';

const HOLD_MS = 500;
const MOVE_TOLERANCE_PX = 10;
const GAP_PX = 4;

// Opens a chat bubble's reaction picker from the hover smiley, or when a finger holds the bubble. The picker is placed
// next to the smiley or the finger, above it when it fits inside `bounds` and below it otherwise, and always inside
// `bounds`, so it stays visible on the first message and on bubbles taller than the screen.
Alpine.data('reactionLongPress', ({ bounds }) => ({
    open: false,
    held: false,
    timer: null,
    start: null,
    position: {},

    press(event) {
        this.held = false;

        if (this.open || event.pointerType !== 'touch' || event.target.closest('a')) {
            return;
        }

        this.start = { x: event.clientX, y: event.clientY };
        this.timer = setTimeout(() => this.hold(), HOLD_MS);
    },

    hold() {
        this.release();
        this.held = true;
        this.openAt(this.start.y, this.start.y);
    },

    move(event) {
        if (this.timer && Math.hypot(event.clientX - this.start.x, event.clientY - this.start.y) > MOVE_TOLERANCE_PX) {
            this.release();
        }
    },

    release() {
        clearTimeout(this.timer);
        this.timer = null;
    },

    toggleFrom(button) {
        if (this.open) {
            this.open = false;

            return;
        }

        const { top, bottom } = button.getBoundingClientRect();
        this.openAt(top, bottom);
    },

    async openAt(anchorTop, anchorBottom) {
        this.open = true;
        await this.$nextTick();

        const area = document.querySelector(bounds).getBoundingClientRect();
        const height = this.$refs.picker.offsetHeight;
        const roomAbove = anchorTop - area.top;
        const above = roomAbove >= height + GAP_PX || roomAbove > area.bottom - anchorBottom;
        const wanted = above ? anchorTop - height - GAP_PX : anchorBottom + GAP_PX;
        // With no room on either side, it overlaps the bubble rather than leaving the area.
        const top = Math.max(area.top, Math.min(wanted, area.bottom - height));

        this.position = { top: `${top - this.$root.getBoundingClientRect().top}px`, marginTop: '0px' };
    },

    // Android reports its own long-press as a contextmenu event at about the same moment as the timer.
    menu(event) {
        if (this.timer || this.held) {
            event.preventDefault();
            this.hold();
        }
    },

    // Lifting the finger after a hold can fire a click, which the picker's click.outside would take as "close".
    swallowClick(event) {
        if (this.held) {
            event.preventDefault();
            event.stopPropagation();
            this.held = false;
        }
    },

    copy(done, failed) {
        // Called straight from the tap, not from a later promise step: Safari only lets the clipboard be written
        // while it still counts the tap as the reason.
        let writing;

        try {
            writing = navigator.clipboard.writeText(this.$refs.bubble.innerText.trim());
        } catch (error) {
            writing = Promise.reject(error);
        }

        writing.then(
            () => this.$flux.toast(done),
            () => this.$flux.toast({ text: failed, variant: 'danger' }),
        );
        this.open = false;
    },
}));
