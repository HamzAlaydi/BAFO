<?php

declare(strict_types=1);

namespace App\Modules\Integrations\Policies;

use App\Modules\Identity\Enums\Permission;
use App\Modules\Identity\Models\User;
use App\Modules\Integrations\Models\VendorTag;
use Illuminate\Auth\Access\Response;

/**
 * The supplier book's tags (FEEDBACK_R1 §10.2): like VendorPolicy, every issuer member with
 * `competitions.create`, own organization only (another organization's tag is 404).
 */
final class VendorTagPolicy
{
    use ChecksOrganization;

    public function viewAny(User $user): Response
    {
        return self::permitted($user, Permission::CompetitionsCreate);
    }

    public function create(User $user): Response
    {
        return self::permitted($user, Permission::CompetitionsCreate);
    }

    public function update(User $user, VendorTag $tag): Response
    {
        return self::owned($user, $tag->organization_id, Permission::CompetitionsCreate);
    }

    public function delete(User $user, VendorTag $tag): Response
    {
        return self::owned($user, $tag->organization_id, Permission::CompetitionsCreate);
    }
}
