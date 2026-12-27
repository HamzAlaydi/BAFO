<?php

declare(strict_types=1);

namespace App\Modules\Platform\Console\Commands;

use App\Support\Features\FeatureFlags;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Auth\AuthManager;
use Illuminate\Auth\EloquentUserProvider;
use Illuminate\Console\Command;
use Illuminate\Contracts\Console\Isolatable;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;
use Throwable;

/**
 * `platform:bootstrap` prepares an environment after `migrate --force` (the `migrate` role of
 * infra/aws/ENV_CONTRACT.md), and runs on every deploy:
 *
 * - runs every module reference seeder (DatabaseSeeder::referenceSeeders()) in **create-missing**
 *   mode: rows the seeders do not find (by code) are created, rows that exist are never changed.
 *   While the seeders run, Eloquent refuses every update of a row that existed before the run
 *   (`updating` answers false), so a seeder's updateOrCreate or feature-list sync becomes a no-op
 *   on existing rows: categories, regions, close reasons and presets deactivated or edited in the
 *   panel, plan feature lists, settings (the release scope among them) and legal documents keep
 *   the ops admins' values. A seeded row deleted in the panel is created again (deactivate it to
 *   retire it);
 * - `--sync-reference` runs the seeders without that guard, as `db:seed` does: the catalogue and
 *   the feature lists of the synced plans go back to the seeded values (panel edits are lost);
 * - creates the ops admin of ADMIN_SEED_EMAIL / ADMIN_SEED_PASSWORD only while no active super
 *   admin exists (the first deploy, or a recovery). Once one exists the Admin reference seeder is
 *   skipped: an existing seed admin is never changed (its password may have been changed in the
 *   panel), and a seed admin deleted in the panel is **not** recreated by later deploys. Blank
 *   ADMIN_SEED_PASSWORD once the personal admins exist: the command then keeps the existing
 *   admins. App authentication (ADMIN_MFA_REQUIRED) is set up by the admin at the first sign-in;
 * - never seeds demo data (DemoSeeder, demo:ensure).
 *
 * The summary names no secret (the admin e-mail is masked). Exit code 1 when a seeder fails, or
 * when no admin exists and none can be created.
 *
 * The admin belongs to the Admin module, which Platform must not depend on: it is read through
 * the `admins` user provider (columns `email`, `role`, `is_active`), and created by the Admin
 * reference seeder.
 */
final class PlatformBootstrapCommand extends Command implements Isolatable
{
    protected $signature = 'platform:bootstrap
        {--sync-reference : Also reset existing reference rows (catalogue, plan feature lists) to the seeded values, undoing their edits in the panel}';

    protected $description = 'Create the missing reference data and the first ops admin (never demo data, never changes existing rows); runs on every deploy';

    /**
     * The Admin module's reference seeder, by basename (Platform does not import Admin classes).
     */
    private const string ADMIN_SEEDER = 'AdminReferenceSeeder';

    /**
     * `admins.role` of a super admin (AdminRole::SuperAdmin in the Admin module).
     */
    private const string SUPER_ADMIN_ROLE = 'super_admin';

    public function handle(FeatureFlags $flags, AuthManager $auth): int
    {
        $admins = $auth->createUserProvider('admins');

        if (! $admins instanceof EloquentUserProvider) {
            $this->components->error('The `admins` user provider is not configured.');

            return self::FAILURE;
        }

        $credentials = self::adminCredentials();

        if ($credentials !== null) {
            // The Admin reference seeder stores ADMIN_SEED_EMAIL as given (lower-cased only): hand
            // it the trimmed address the summary below looks up.
            config()->set('bafo.admin.seed.email', $credentials['email']);
        }

        $existed = $credentials !== null && $admins->retrieveByCredentials(['email' => $credentials['email']]) !== null;
        $superAdminActive = $this->activeSuperAdminExists($admins);
        $sync = $this->option('sync-reference') === true;

        $this->components->info('Bootstrapping ['.$this->laravel->environment().'], '
            .($sync ? 'syncing existing reference rows to the seeded values.' : 'creating missing reference rows only.'));

        foreach (DatabaseSeeder::referenceSeeders() as $seeder) {
            $name = Str::before(class_basename($seeder), 'ReferenceSeeder');

            if ($superAdminActive && class_basename($seeder) === self::ADMIN_SEEDER) {
                $this->components->twoColumnDetail("Reference data: {$name}", 'skipped: an active super admin exists');

                continue;
            }

            try {
                $seed = fn (): int => $this->callSilently('db:seed', ['--class' => $seeder, '--force' => true]);

                if ($sync) {
                    $seed();
                } else {
                    $this->keepingExistingRows($seed);
                }
            } catch (Throwable $e) {
                report($e);
                $this->components->twoColumnDetail("Reference data: {$name}", '<fg=red;options=bold>FAILED</>');
                $this->components->error($e->getMessage());

                return self::FAILURE;
            }

            $this->components->twoColumnDetail("Reference data: {$name}", '<fg=green;options=bold>DONE</>');
        }

        $result = $this->reportAdmin($admins, $credentials, $existed, $superAdminActive);

        $this->components->twoColumnDetail('Release scope (kept)', $flags->scope()->value);
        $this->reportPayments();

        return $result;
    }

    /**
     * One deploy-log line on the payment gateway (PAYMENT_GATEWAY, PAYTABS_*, MOYASAR_*), read from
     * the Billing config only (no Billing class) and never printing a key. Informational: payments
     * that cannot run answer 503 payments_unavailable; the deploy goes on.
     */
    private function reportPayments(): void
    {
        $driver = config('bafo.billing.gateway.driver');
        $production = $this->laravel->isProduction();

        if ($driver === 'paytabs') {
            $this->reportPayTabs($production);

            return;
        }

        if ($driver === 'moyasar') {
            $this->reportMoyasar($production);

            return;
        }

        $state = is_string($driver) ? $driver : '?';
        $this->components->twoColumnDetail('Payments (PAYMENT_GATEWAY)', $production ? "<fg=yellow>{$state}: refused in production</>" : $state);
    }

    private function reportPayTabs(bool $production): void
    {
        $profileId = config('bafo.billing.gateway.paytabs.profile_id');
        $profileId = is_scalar($profileId) ? trim((string) $profileId) : '';
        $serverKey = config('bafo.billing.gateway.paytabs.server_key');
        $baseUrl = config('bafo.billing.gateway.paytabs.base_url');

        if ($profileId === '' || ! is_string($serverKey) || trim($serverKey) === '') {
            $this->components->twoColumnDetail('Payments (PAYMENT_GATEWAY)', '<fg=yellow>paytabs: PAYTABS_PROFILE_ID or PAYTABS_SERVER_KEY not set, payments answer 503</>');

            return;
        }

        // The same checks as PayTabsPaymentGateway::available().
        if (! ctype_digit($profileId) || (int) $profileId <= 0) {
            $this->components->twoColumnDetail('Payments (PAYMENT_GATEWAY)', '<fg=yellow>paytabs: PAYTABS_PROFILE_ID is not a numeric profile id, payments answer 503</>');

            return;
        }

        if (! is_string($baseUrl) || ! str_starts_with(trim($baseUrl), 'https://')) {
            $this->components->twoColumnDetail('Payments (PAYMENT_GATEWAY)', '<fg=yellow>paytabs: PAYTABS_BASE_URL is not https, payments answer 503</>');

            return;
        }

        if ($production && config('bafo.billing.gateway.paytabs.allow_test_mode') === true) {
            $this->components->twoColumnDetail('Payments (PAYMENT_GATEWAY)', '<fg=red>paytabs: test mode allowed</>');
            $this->components->warn('PAYTABS_ALLOW_TEST_MODE is true in production: test-card payments are accepted. Turn it off before launch.');

            return;
        }

        // A test profile cannot be told from its keys: its TST… transactions are refused in
        // production (PayTabsPaymentGateway).
        $this->components->twoColumnDetail('Payments (PAYMENT_GATEWAY)', 'paytabs: configured');
    }

    private function reportMoyasar(bool $production): void
    {
        $secretKey = config('bafo.billing.gateway.moyasar.secret_key');

        if (! is_string($secretKey) || $secretKey === '') {
            $this->components->twoColumnDetail('Payments (PAYMENT_GATEWAY)', '<fg=yellow>moyasar: MOYASAR_SECRET_KEY not set, payments answer 503</>');

            return;
        }

        if (str_starts_with($secretKey, 'sk_test_')) {
            if ($production && config('bafo.billing.gateway.moyasar.allow_test_keys') !== true) {
                $this->components->twoColumnDetail('Payments (PAYMENT_GATEWAY)', '<fg=red>moyasar: test key refused in production</>');
                $this->components->warn('MOYASAR_SECRET_KEY is a test key (sk_test_…): payments answer 503 until the live key is set.');

                return;
            }

            $this->components->twoColumnDetail('Payments (PAYMENT_GATEWAY)', 'moyasar: test key');

            return;
        }

        $this->components->twoColumnDetail('Payments (PAYMENT_GATEWAY)', 'moyasar: configured');
    }

    /**
     * Runs $seed while Eloquent refuses to update any row that existed before (an `updating`
     * listener answers false; rows created during the run may still be updated). Seeders only
     * write through Eloquent models (updateOrCreate, firstOrCreate, save), so existing rows keep
     * their values. The listener is switched off afterwards (it stays registered, inert, until
     * the process ends: the dispatcher cannot remove one wildcard listener alone).
     *
     * @template T
     *
     * @param  callable(): T  $seed
     * @return T
     */
    private function keepingExistingRows(callable $seed): mixed
    {
        $guard = new class
        {
            public bool $active = true;
        };

        $this->laravel->make(Dispatcher::class)->listen(
            'eloquent.updating: *',
            static function (string $event, array $payload) use ($guard): ?bool {
                $model = $payload[0] ?? null;

                return $guard->active && $model instanceof Model && ! $model->wasRecentlyCreated ? false : null;
            },
        );

        try {
            return $seed();
        } finally {
            $guard->active = false;
        }
    }

    /**
     * Whether an active super admin exists (the seed admin is then never created).
     */
    private function activeSuperAdminExists(EloquentUserProvider $admins): bool
    {
        return $admins->createModel()->newQuery()
            ->where('role', self::SUPER_ADMIN_ROLE)
            ->where('is_active', true)
            ->exists();
    }

    /**
     * @param  array{email: string}|null  $credentials
     */
    private function reportAdmin(EloquentUserProvider $admins, ?array $credentials, bool $existed, bool $superAdminActive): int
    {
        $mfaRequired = config('bafo.admin.mfa_required') === true;

        if ($credentials === null) {
            if (! $admins->createModel()->newQuery()->exists()) {
                $this->components->error('No ops admin exists: set ADMIN_SEED_EMAIL and ADMIN_SEED_PASSWORD, then run platform:bootstrap again.');

                return self::FAILURE;
            }

            $this->components->twoColumnDetail('Ops admin', '<fg=yellow>ADMIN_SEED_EMAIL / ADMIN_SEED_PASSWORD not set; existing admins kept</>');
        } else {
            $label = 'Ops admin '.self::mask($credentials['email']);
            $admin = $admins->retrieveByCredentials(['email' => $credentials['email']]);

            if ($admin !== null) {
                $state = $existed ? 'exists, left unchanged' : 'created';
                $active = method_exists($admin, 'getAttribute') && $admin->getAttribute('is_active') === false ? ' (deactivated)' : '';

                $this->components->twoColumnDetail($label, $state.$active);
            } elseif ($superAdminActive) {
                // Deleted in the panel (or ADMIN_SEED_EMAIL changed) while another super admin is
                // active: never recreated with the long-lived seed password and no MFA.
                $this->components->twoColumnDetail($label, '<fg=yellow>absent, not recreated: an active super admin exists</>');
            } else {
                $this->components->error('The ops admin ['.self::mask($credentials['email']).'] could not be created.');

                return self::FAILURE;
            }
        }

        $this->components->twoColumnDetail('Admin MFA (ADMIN_MFA_REQUIRED)', $mfaRequired ? 'required: authenticator app at the first sign-in' : 'optional');

        if (! $mfaRequired && $this->laravel->isProduction()) {
            $this->components->warn('ADMIN_MFA_REQUIRED is false in production.');
        }

        return self::SUCCESS;
    }

    /**
     * ADMIN_SEED_EMAIL and ADMIN_SEED_PASSWORD (`bafo.admin.seed`), lower-cased e-mail, or null
     * when either is missing.
     *
     * @return array{email: string}|null
     */
    private static function adminCredentials(): ?array
    {
        $email = config('bafo.admin.seed.email');
        $password = config('bafo.admin.seed.password');

        if (! is_string($email) || trim($email) === '' || ! is_string($password) || $password === '') {
            return null;
        }

        return ['email' => mb_strtolower(trim($email))];
    }

    /**
     * `o***@bafo.sa`: enough to recognise the admin in a deploy log.
     */
    private static function mask(string $email): string
    {
        [$local, $domain] = array_pad(explode('@', $email, 2), 2, '');

        return mb_substr($local, 0, 1).'***@'.$domain;
    }
}
