<?php

declare(strict_types=1);

namespace App\Traits\Livewire;

use App\Models\AddonVersion;
use App\Models\ModVersionBuild;
use App\Models\User;
use App\Services\Verification\ManualVerificationService;
use Flux\Flux;

/** @phpstan-ignore trait.unused */
trait SubmitsVerification
{
    /**
     * Build the event key suffix that identifies a build or addon version in verification status events.
     */
    public static function verificationEventKey(ModVersionBuild|AddonVersion $version): string
    {
        $prefix = $version instanceof ModVersionBuild ? 'mod-version-build-' : 'addon-version-';

        return $prefix.$version->id;
    }

    /**
     * Authorize and submit a build or addon version for manual verification, toast the outcome, and notify status
     * components.
     */
    protected function submitVerificationFor(ModVersionBuild|AddonVersion $version): void
    {
        $this->authorize('submitVerification', $version);

        /** @var User $user */
        $user = auth()->user();

        $submission = resolve(ManualVerificationService::class)->submit($version, $user);

        Flux::toast(
            heading: $submission->outcome->toastHeading(),
            text: $submission->outcome->toastText($submission->retryAfterSeconds),
            variant: $submission->outcome->toastVariant(),
        );

        $this->dispatch('verification-submitted.'.self::verificationEventKey($version));
    }
}
