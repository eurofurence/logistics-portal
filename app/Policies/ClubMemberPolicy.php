<?php

namespace App\Policies;

use App\Models\ClubMember;
use App\Models\User;

class ClubMemberPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->checkPermissionTo('view-any-ClubMember') && $user->checkPermissionTo('view-ClubMember');
    }

    public function view(User $user, ClubMember $member): bool
    {
        return $user->checkPermissionTo('view-ClubMember');
    }

    public function create(User $user): bool
    {
        return $this->viewAny($user) && $user->checkPermissionTo('create-ClubMember');
    }

    public function inviteNewMember(User $user): bool
    {
        return $this->create($user) && $user->checkPermissionTo('send-portal-invitation-ClubMember');
    }

    public function update(User $user, ClubMember $member): bool
    {
        return ! $member->trashed() && $this->view($user, $member) && $user->checkPermissionTo('update-ClubMember');
    }

    public function delete(User $user, ClubMember $member): bool
    {
        return ! $member->trashed() && $this->view($user, $member) && $user->checkPermissionTo('delete-ClubMember');
    }

    public function restore(User $user, ClubMember $member): bool
    {
        return $member->trashed() && $this->view($user, $member) && $user->checkPermissionTo('restore-ClubMember');
    }

    public function sendEmail(User $user, ClubMember $member): bool
    {
        return ! $member->trashed() && $this->view($user, $member) && $user->checkPermissionTo('send-email-ClubMember');
    }

    public function bulkSendEmail(User $user, ?ClubMember $member = null): bool
    {
        return $this->viewAny($user) && $user->checkPermissionTo('bulk-send-email-ClubMember')
            && ! $member?->trashed();
    }

    public function bulkSetJoiningDate(User $user, ?ClubMember $member = null): bool
    {
        return $this->viewAny($user) && $user->checkPermissionTo('bulk-set-joining-date-ClubMember')
            && ! $member?->trashed();
    }

    public function bulkSendPortalInvitation(User $user, ?ClubMember $member = null): bool
    {
        return $this->viewAny($user) && $user->checkPermissionTo('bulk-send-portal-invitation-ClubMember')
            && ($member === null || $member->canUsePortal());
    }

    public function bulkResetPortalAccess(User $user, ?ClubMember $member = null): bool
    {
        return $this->viewAny($user) && $user->checkPermissionTo('bulk-reset-portal-access-ClubMember')
            && ($member === null || $member->canUsePortal());
    }

    public function manageFiles(User $user, ClubMember $member): bool
    {
        return ! $member->trashed() && $this->view($user, $member) && $user->checkPermissionTo('manage-files-ClubMember');
    }

    public function sendPortalInvitation(User $user, ClubMember $member): bool
    {
        return $member->canUsePortal() && $this->view($user, $member) && $this->viewAny($user)
            && $user->checkPermissionTo('send-portal-invitation-ClubMember');
    }

    public function viewHistory(User $user, ClubMember $member): bool
    {
        return $this->view($user, $member) && $this->viewAny($user) && $user->checkPermissionTo('view-history-ClubMember');
    }

    public function forceDelete(User $user, ClubMember $member): bool
    {
        return false;
    }
}
