// Livewire sends overlapping filter changes side by side, each built on the page as it was before any of them was
// answered, and applies every answer in turn. That can bring back a tables panel an earlier answer already removed, and
// leave an older filter in the address. Only the newest change counts, so the one still on its way is cancelled.
let underway = null;

$wire.$interceptMessage(({ message, onFinish }) => {
    underway?.cancel();
    underway = message;

    onFinish(() => {
        if (underway === message) underway = null;
    });
});
