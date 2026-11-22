<?php

declare(strict_types=1);

namespace App\Modules\Platform\Console\Commands;

use App\Support\Features\FeatureFlags;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Auth\AuthManager;
use Illuminate\Auth\EloquentUserProvider;
use Illuminate\Console\Command;
use Illuminate\Contracts\Console\Isolatable;
use Illuminate\Support\Str;
use Throwable;

/**
 * `platform:bootstrap` prepares an environment after `migrate --force` (the `migrate` role of
 * infra/aws/ENV_CONTRACT.md), and is safe to run on every deploy:
 *
 * - runs every module reference seeder (DatabaseSeeder::referenceSeeders(), all idempotent): the
 *   settings defaults (existing values, the release scope among them, are never overwritten),
 *   the legal documents, the catalogue, the plans and the ops admin;
 * - makes sure the ops admin of ADMIN_SEED_EMAIL / ADMIN_SEED_PASSWORD exists: created when
 *   missing, never changed when it exists (its password may have been changed in the panel). App
 *   authentication (ADMIN_MFA_REQUIRED) is set up by the admin at the first sign-in;
 * - never seeds demo data (DemoSeeder, demo:ensure).
 *
 * The summary names no secret (the admin e-mail is masked). Exit code 1 when a seeder fails, or
 * when no admin exists and none can be created.
 *
 * The admin belongs to the Admin module, which Platform must not depend on: it is read through
 * the `admins` user provider, and created by the Admin reference seeder.
 */
final class PlatformBootstrapCommand extends Command implements Isolatable
{
    protected $signature = 'platform:bootstrap';

    protected $description = 'Idempotently seed the reference data and the ops admin (never demo data); safe on every deploy';

    public function handle(FeatureFlags $flags, AuthManager $auth): int
    {
        $admins = $auth->createUserProvider('admins');

        if (! $admins instanceof EloquentUserProvider) {
            $this->components->error('The `admins` user provider is not configured.');

            return self::FAILURE;
        }

        $credentials = self::adminCredentials();
        $existed = $credentials !== null && $admins->retrieveByCredentials(['email' => $credentials['email']]) !== null;

        $this->components->info('Bootstrapping ['.$this->laravel->environment().'].');

        foreach (DatabaseSeeder::referenceSeeders() as $seeder) {
            $name = Str::before(class_basename($seeder), 'ReferenceSeeder');

            try {
                $this->callSilently('db:seed', ['--class' => $seeder, '--force' => true]);
            } catch (Throwable $e) {
                report($e);
                $this->components->twoColumnDetail("Reference data: {$name}", '<fg=red;options=bold>FAILED</>');
                $this->components->error($e->getMessage());

                return self::FAILURE;
            }

            $this->components->twoColumnDetail("Reference data: {$name}", '<fg=green;options=bold>DONE</>');
        }

        $result = $this->reportAdmin($admins, $credentials, $existed);

        $this->components->twoColumnDetail('Release scope (kept)', $flags->scope()->value);
        $this->reportPayments();

        return $result;
    }

    /**
     * One deploy-log line on the payment gateway (PAYMENT_GATEWAY, MOYASAR_*), read from the
     * Billing config only (no Billing class) and never printing a key. Informational: payments
     * that cannot run answer 503 payments_unavailable; the deploy goes on.
     */
    private function reportPayments(): void
    {
        $driver = config('bafo.billing.gateway.driver');
        $secretKey = config('bafo.billing.gateway.moyasar.secret_key');
        $production = $this->laravel->isProduction();

        if ($driver !== 'moyasar') {
            $state = is_string($driver) ? $driver : '?';
            $this->components->twoColumnDetail('Payments (PAYMENT_GATEWAY)', $production ? "<fg=yellow>{$state}: refused in production</>" : $state);

            return;
        }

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
     * @param  array{email: string}|null  $credentials
     */
    private function reportAdmin(EloquentUserProvider $admins, ?array $credentials, bool $existed): int
    {
        $mfaRequired = config('bafo.admin.mfa_required') === true;

        if ($credentials === null) {
            if (! $admins->createModel()->newQuery()->exists()) {
                $this->components->error('No ops admin exists: set ADMIN_SEED_EMAIL and ADMIN_SEED_PASSWORD, then run platform:bootstrap again.');

                return self::FAILURE;
            }

            $this->components->twoColumnDetail('Ops admin', '<fg=yellow>ADMIN_SEED_EMAIL / ADMIN_SEED_PASSWORD not set; existing admins kept</>');
        } else {
            $admin = $admins->retrieveByCredentials(['email' => $credentials['email']]);

            if ($admin === null) {
                $this->components->error('The ops admin ['.self::mask($credentials['email']).'] could not be created.');

                return self::FAILURE;
            }

            $state = $existed ? 'exists, left unchanged' : 'created';
            $active = method_exists($admin, 'getAttribute') && $admin->getAttribute('is_active') === false ? ' (deactivated)' : '';

            $this->components->twoColumnDetail('Ops admin '.self::mask($credentials['email']), $state.$active);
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
