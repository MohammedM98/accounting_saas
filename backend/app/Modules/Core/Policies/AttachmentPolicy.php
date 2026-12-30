<?php

namespace App\Modules\Core\Policies;

use App\Modules\Core\Models\Attachment;
use App\Modules\Core\Models\User;
use App\Modules\Core\Services\AttachmentService;

/**
 * A file is read and written on the abilities of its document's type (config/attachables.php; screens S3-06, decision 161
 * (2)): its view ability to list and download, its create ability to add and to delete. A type that is not there is refused
 * to a user who holds the ability of no type; the others reach the validation, which refuses the type. A stored row of such a
 * type is refused to everyone.
 */
final class AttachmentPolicy extends Policy
{
    public function viewAny(User $user, ?string $type = null): bool
    {
        return $this->ofType($user, 'view', $type);
    }

    public function view(User $user, Attachment $attachment): bool
    {
        return $this->listed($attachment) && $this->ofType($user, 'view', $attachment->attachable_type);
    }

    public function create(User $user, ?string $type = null): bool
    {
        return $this->ofType($user, 'create', $type);
    }

    public function delete(User $user, Attachment $attachment): bool
    {
        return $this->listed($attachment) && $this->ofType($user, 'create', $attachment->attachable_type);
    }

    private function listed(Attachment $attachment): bool
    {
        return isset(AttachmentService::types()[$attachment->attachable_type]);
    }

    /** @param  'view'|'create'  $action */
    private function ofType(User $user, string $action, ?string $type): bool
    {
        $types = AttachmentService::types();
        foreach (isset($types[$type]) ? [$types[$type]] : $types as $document) {
            if ($this->allows($user, $document[$action])) {
                return true;
            }
        }

        return false;
    }
}
