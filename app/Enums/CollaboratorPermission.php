<?php

declare(strict_types=1);

namespace App\Enums;

use App\Models\Addon;
use App\Models\Mod;

enum CollaboratorPermission: string
{
    case EditDetails = 'edit_details';
    case ManageVersions = 'manage_versions';
    case ManageAddons = 'manage_addons';
    case ViewStats = 'view_stats';
    case PinComments = 'pin_comments';
    case ModerateComments = 'moderate_comments';
    case BanFromComments = 'ban_from_comments';
    case TriageIssues = 'triage_issues';
    case LockIssues = 'lock_issues';
    case DeleteIssues = 'delete_issues';
    case ModerateIssueThreads = 'moderate_issue_threads';
    case BanFromIssues = 'ban_from_issues';
    case ManageCollaborators = 'manage_collaborators';

    /**
     * @return list<self>
     */
    public static function applicableTo(Mod|Addon $subject): array
    {
        return array_values(array_filter(self::cases(), fn (self $permission): bool => $permission->appliesTo($subject)));
    }

    /**
     * @return list<self>
     */
    public static function maintainerPreset(Mod|Addon $subject): array
    {
        return array_values(array_filter(
            self::applicableTo($subject),
            fn (self $permission): bool => $permission !== self::ManageCollaborators,
        ));
    }

    /**
     * @return list<self>
     */
    public static function collaboratorPreset(): array
    {
        return [self::PinComments, self::ModerateComments];
    }

    public function label(): string
    {
        return match ($this) {
            self::EditDetails => __('Edit details'),
            self::ManageVersions => __('Manage versions'),
            self::ManageAddons => __('Manage addons'),
            self::ViewStats => __('View stats'),
            self::PinComments => __('Pin comments'),
            self::ModerateComments => __('Soft-delete & restore comments'),
            self::BanFromComments => __('Ban from commenting'),
            self::TriageIssues => __('Triage issues'),
            self::LockIssues => __('Lock / unlock issues'),
            self::DeleteIssues => __('Delete & restore issues'),
            self::ModerateIssueThreads => __('Moderate issue threads'),
            self::BanFromIssues => __('Ban from issues'),
            self::ManageCollaborators => __('Manage collaborators'),
        };
    }

    public function group(): string
    {
        return match ($this) {
            self::EditDetails, self::ManageVersions, self::ManageAddons, self::ViewStats => 'Content',
            self::PinComments, self::ModerateComments, self::BanFromComments => 'Comments',
            self::TriageIssues, self::LockIssues, self::DeleteIssues, self::ModerateIssueThreads, self::BanFromIssues => 'Issues',
            self::ManageCollaborators => 'Team',
        };
    }

    public function groupIcon(): string
    {
        return match ($this) {
            self::EditDetails, self::ManageVersions, self::ManageAddons, self::ViewStats => 'document-text',
            self::PinComments, self::ModerateComments, self::BanFromComments => 'chat-bubble-left-ellipsis',
            self::TriageIssues, self::LockIssues, self::DeleteIssues, self::ModerateIssueThreads, self::BanFromIssues => 'bug-ant',
            self::ManageCollaborators => 'user-group',
        };
    }

    public function appliesTo(Mod|Addon $subject): bool
    {
        if ($subject instanceof Mod) {
            return true;
        }

        return match ($this) {
            self::EditDetails, self::ManageVersions, self::ViewStats, self::PinComments, self::ModerateComments, self::BanFromComments, self::ManageCollaborators => true,
            default => false,
        };
    }
}
