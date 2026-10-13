<?php

declare(strict_types=1);

namespace App\Modules\Identity\Events;

use App\Modules\Identity\Models\User;

/**
 * A verified user signed in with e-mail and password (FEEDBACK_R1 §7.1, ARCHITECTURE §10).
 * Competitions binds the pending invitations addressed to the user's e-mail again, so an
 * invitation sent after the verification still reaches the user's organization.
 */
final readonly class UserLoggedIn
{
    public function __construct(
        public User $user,
    ) {}
}
