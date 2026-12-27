<?php

declare(strict_types=1);

namespace App\Modules\Assistant\Services;

use App\Modules\Identity\Models\Organization;
use App\Modules\Identity\Models\User;

/**
 * Who is asking, built once per message by the controller and never from the model's output:
 * the signed-in user and their organization (null for a visitor), the page language and the page
 * the browser is on. Tools only ever read data of this user and organization.
 */
final readonly class AssistantContext
{
    public function __construct(
        public ?User $user,
        public ?Organization $organization,
        public string $locale,
        public ?string $page = null,
    ) {}

    public function signedIn(): bool
    {
        return $this->user !== null && $this->organization !== null;
    }
}
