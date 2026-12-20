<?php

declare(strict_types=1);

namespace App\View\Components\Moderation;

use App\Actions\Staff\IssueWarning;
use App\Actions\Staff\WarnResponsibleUser;
use App\Models\User;
use App\Support\DataTransferObjects\WarningOutcome;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\Component;
use Illuminate\View\View;

final class WarnPicker extends Component
{
    public const string RESET_JS = '$wire.moderationWarn = false; $wire.moderationWarnUserId = null';

    /**
     * @var Collection<int, array{user: User, outcome: ?WarningOutcome}>|null
     */
    private ?Collection $resolved = null;

    public function __construct(public ?Model $subject = null) {}

    public function shouldRender(): bool
    {
        return $this->candidates()->contains(fn (array $candidate): bool => $candidate['outcome'] instanceof WarningOutcome);
    }

    /**
     * @return Collection<int, array{user: User, outcome: ?WarningOutcome}>
     */
    public function candidates(): Collection
    {
        if ($this->resolved instanceof Collection) {
            return $this->resolved;
        }

        $staff = Auth::user();

        if (! $staff instanceof User || ! $this->subject instanceof Model) {
            return $this->resolved = new Collection;
        }

        return $this->resolved = resolve(WarnResponsibleUser::class)->candidatesFor($staff, $this->subject)
            ->map(fn (User $user): array => [
                'user' => $user,
                'outcome' => Gate::allows('warn', $user) ? resolve(IssueWarning::class)->outcomeFor($user) : null,
            ])
            ->values();
    }

    public function render(): View
    {
        return view('components.moderation.warn-picker');
    }
}
