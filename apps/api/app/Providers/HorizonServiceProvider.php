<?php

declare(strict_types=1);

namespace App\Providers;

use App\Modules\Admin\Models\Admin;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Laravel\Horizon\Horizon;
use Laravel\Horizon\HorizonApplicationServiceProvider;

/**
 * Horizon dashboard at /horizon (middleware `web`). Open in the local environment; elsewhere only
 * to an ops admin signed in to the admin panel (guard `admin`, the panel's session): an active
 * super admin who, when `bafo.admin.mfa_required` (ADMIN_MFA_REQUIRED), has set up app
 * authentication. The dashboard shows job payloads and can retry or delete jobs, so operators and
 * organization users (guard `web` / Sanctum) never see it.
 */
final class HorizonServiceProvider extends HorizonApplicationServiceProvider
{
    public static function allows(mixed $admin): bool
    {
        if (! $admin instanceof Admin || ! $admin->is_active || ! $admin->isSuperAdmin()) {
            return false;
        }

        return config('bafo.admin.mfa_required') !== true || filled($admin->getAppAuthenticationSecret());
    }

    protected function authorization(): void
    {
        $this->gate();

        Horizon::auth(static fn (Request $request): bool => app()->environment('local')
            || self::allows(Auth::guard('admin')->user()));
    }

    /**
     * `viewHorizon`, for callers that check the Gate with the admin as argument. The Admin module's
     * Gate::before() denies admins every ability that does not concern the Admin model, so
     * Horizon::auth() above calls allows() directly.
     */
    protected function gate(): void
    {
        Gate::define('viewHorizon', static fn (mixed $user = null, mixed $admin = null): bool => self::allows($admin ?? $user));
    }
}
