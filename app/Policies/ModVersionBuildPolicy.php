<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\ModVersion;
use App\Models\ModVersionBuild;
use App\Models\User;
use Illuminate\Support\Facades\Gate;

final class ModVersionBuildPolicy
{
    public function create(User $user, ModVersion $modVersion): bool
    {
        return ! $modVersion->isLegacy()
            && Gate::forUser($user)->allows('create', [ModVersion::class, $modVersion->mod]);
    }

    public function update(User $user, ModVersionBuild $build): bool
    {
        return Gate::forUser($user)->allows('update', $build->modVersion);
    }

    public function delete(User $user, ModVersionBuild $build): bool
    {
        return $build->modVersion->builds()->count() > 1
            && Gate::forUser($user)->allows('delete', $build->modVersion);
    }

    public function disable(User $user, ModVersionBuild $build): bool
    {
        return ! $build->disabled && Gate::forUser($user)->allows('disable', $build->modVersion);
    }

    public function enable(User $user, ModVersionBuild $build): bool
    {
        return $build->disabled && Gate::forUser($user)->allows('enable', $build->modVersion);
    }

    public function download(?User $user, ModVersionBuild $build): bool
    {
        if ($build->disabled) {
            return false;
        }

        if ($build->isHeld() && ! $user?->isModOrAdmin() && ! $build->modVersion->mod->isCollaborator($user)) {
            return false;
        }

        return Gate::forUser($user)->allows('download', $build->modVersion);
    }

    public function submitVerification(User $user, ModVersionBuild $build): bool
    {
        return Gate::forUser($user)->allows('submitVerification', $build->modVersion);
    }
}
