<?php

declare(strict_types=1);

namespace App\Modules\Notifications;

use App\Modules\Identity\Models\User;
use App\Modules\Notifications\Broadcasting\UserChannel;
use App\Modules\Notifications\Channels\PushChannel;
use App\Modules\Notifications\Console\Commands\MailTestCommand;
use App\Modules\Notifications\Console\Commands\PruneDevicesCommand;
use App\Modules\Notifications\Contracts\PushNotifier;
use App\Modules\Notifications\Enums\DeliveryChannel;
use App\Modules\Notifications\Enums\NotificationType;
use App\Modules\Notifications\Http\Controllers\Web\MailAssetController;
use App\Modules\Notifications\Http\Controllers\Web\MailPreviewController;
use App\Modules\Notifications\Listeners\BroadcastNewNotification;
use App\Modules\Notifications\Listeners\NotifyAttachmentAdded;
use App\Modules\Notifications\Listeners\NotifyAwardIssued;
use App\Modules\Notifications\Listeners\NotifyAwardRevoked;
use App\Modules\Notifications\Listeners\NotifyBafoRoundEnded;
use App\Modules\Notifications\Listeners\NotifyBafoRoundStarted;
use App\Modules\Notifications\Listeners\NotifyCommentPosted;
use App\Modules\Notifications\Listeners\NotifyCommentVisibilityChanged;
use App\Modules\Notifications\Listeners\NotifyCompetitionCancelled;
use App\Modules\Notifications\Listeners\NotifyCompetitionClosed;
use App\Modules\Notifications\Listeners\NotifyCompetitionClosingSoon;
use App\Modules\Notifications\Listeners\NotifyCompetitionExtended;
use App\Modules\Notifications\Listeners\NotifyCompetitionFinalWindowStarted;
use App\Modules\Notifications\Listeners\NotifyCompetitionNotAwarded;
use App\Modules\Notifications\Listeners\NotifyCompetitionOpened;
use App\Modules\Notifications\Listeners\NotifyCompetitionUpdated;
use App\Modules\Notifications\Listeners\NotifyExportFinished;
use App\Modules\Notifications\Listeners\NotifyImportFinished;
use App\Modules\Notifications\Listeners\NotifyInvitationDeclined;
use App\Modules\Notifications\Listeners\NotifyInvitationJoined;
use App\Modules\Notifications\Listeners\NotifyInvitationSent;
use App\Modules\Notifications\Listeners\NotifyInvoiceIssued;
use App\Modules\Notifications\Listeners\NotifyOfferAccepted;
use App\Modules\Notifications\Listeners\NotifyOfferVoided;
use App\Modules\Notifications\Listeners\NotifyPaymentFailed;
use App\Modules\Notifications\Listeners\NotifySponsorshipPublishFailed;
use App\Modules\Notifications\Listeners\NotifySponsorshipSettled;
use App\Modules\Notifications\Listeners\NotifySubscriptionActivated;
use App\Modules\Notifications\Listeners\NotifySubscriptionExpired;
use App\Modules\Notifications\Listeners\NotifySubscriptionExpiring;
use App\Modules\Notifications\Listeners\NotifyVoucherIssued;
use App\Modules\Notifications\Listeners\NotifyWebhookEndpointDisabled;
use App\Modules\Notifications\Listeners\RemoveDeviceTokens;
use App\Modules\Notifications\Models\DeviceToken;
use App\Modules\Notifications\Policies\DeviceTokenPolicy;
use App\Modules\Notifications\Policies\NotificationPolicy;
use App\Modules\Notifications\Services\LogPushNotifier;
use App\Modules\Notifications\Services\SnsPlatformEndpoints;
use App\Modules\Notifications\Services\SnsPushNotifier;
use App\Modules\Notifications\Support\MailPreviewGate;
use App\Modules\Notifications\Support\MailPreviewRegistry;
use App\Modules\Notifications\Support\PushDriver;
use App\Modules\Notifications\Support\SampleNotifications;
use App\Support\Modules\ModuleServiceProvider;
use Aws\Sns\SnsClient;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Log\LogManager;
use Illuminate\Notifications\ChannelManager;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Notifications\Events\NotificationSent;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Notifications module.
 *
 * The notification catalogue (ARCHITECTURE §11), in-app notifications and the unread counter
 * (`user.{id}` channel), device tokens, push through PushNotifier (`log`, or `sns`: Amazon SNS
 * mobile push), and the shared mail theme (`resources/views/vendor/mail`).
 *
 * Contract bound here (§15.1): PushNotifier. Channel added: `push`. Broadcast channel: `user.{id}`.
 * HTTP routes: routes/app_v1/notifications.php. Web routes: the mail logo and, outside production
 * when MailPreviewGate allows it, the e-mail previews at /dev/mail-previews (FEEDBACK_R1 §12.3).
 * Command: `mail:test` (§12.1).
 * Conventions (config, migrations, views, web routes): App\Support\Modules\ModuleServiceProvider.
 */
final class NotificationsServiceProvider extends ModuleServiceProvider
{
    /**
     * Domain events (§10) → the Notifications listeners. Bound by class-string (§3.4): an event
     * class that does not exist yet simply never fires.
     *
     * @var array<string, class-string>
     */
    public const array EVENT_LISTENERS = [
        'App\Modules\Identity\Events\AccountDeleted' => RemoveDeviceTokens::class,
        'App\Modules\Competitions\Events\InvitationSent' => NotifyInvitationSent::class,
        'App\Modules\Competitions\Events\CompetitionUpdated' => NotifyCompetitionUpdated::class,
        'App\Modules\Competitions\Events\AttachmentAdded' => NotifyAttachmentAdded::class,
        'App\Modules\Competitions\Events\CompetitionOpened' => NotifyCompetitionOpened::class,
        'App\Modules\Competitions\Events\CompetitionFinalWindowStarted' => NotifyCompetitionFinalWindowStarted::class,
        'App\Modules\Competitions\Events\CompetitionClosingSoon' => NotifyCompetitionClosingSoon::class,
        'App\Modules\Competitions\Events\CompetitionExtended' => NotifyCompetitionExtended::class,
        'App\Modules\Competitions\Events\CompetitionClosed' => NotifyCompetitionClosed::class,
        'App\Modules\Competitions\Events\CompetitionCancelled' => NotifyCompetitionCancelled::class,
        'App\Modules\Competitions\Events\CompetitionClosedWithoutAward' => NotifyCompetitionNotAwarded::class,
        'App\Modules\Competitions\Events\CommentPosted' => NotifyCommentPosted::class,
        'App\Modules\Competitions\Events\CommentVisibilityChanged' => NotifyCommentVisibilityChanged::class,
        'App\Modules\Competitions\Events\InvitationJoined' => NotifyInvitationJoined::class,
        'App\Modules\Competitions\Events\InvitationDeclined' => NotifyInvitationDeclined::class,
        'App\Modules\Bidding\Events\OfferAccepted' => NotifyOfferAccepted::class,
        'App\Modules\Bidding\Events\BafoRoundStarted' => NotifyBafoRoundStarted::class,
        'App\Modules\Bidding\Events\BafoRoundEnded' => NotifyBafoRoundEnded::class,
        'App\Modules\Bidding\Events\AwardIssued' => NotifyAwardIssued::class,
        'App\Modules\Bidding\Events\AwardRevoked' => NotifyAwardRevoked::class,
        'App\Modules\Bidding\Events\OfferVoided' => NotifyOfferVoided::class,
        'App\Modules\Billing\Events\PaymentFailed' => NotifyPaymentFailed::class,
        'App\Modules\Billing\Events\SubscriptionActivated' => NotifySubscriptionActivated::class,
        'App\Modules\Billing\Events\SubscriptionExpiring' => NotifySubscriptionExpiring::class,
        'App\Modules\Billing\Events\SubscriptionExpired' => NotifySubscriptionExpired::class,
        'App\Modules\Billing\Events\InvoiceIssued' => NotifyInvoiceIssued::class,
        'App\Modules\Billing\Events\SponsorshipSettled' => NotifySponsorshipSettled::class,
        'App\Modules\Billing\Events\SponsorshipPublishFailed' => NotifySponsorshipPublishFailed::class,
        'App\Modules\Billing\Events\VoucherIssued' => NotifyVoucherIssued::class,
        'App\Modules\Integrations\Events\WebhookEndpointDisabled' => NotifyWebhookEndpointDisabled::class,
        'App\Modules\Integrations\Events\ImportFinished' => NotifyImportFinished::class,
        'App\Modules\Integrations\Events\ExportFinished' => NotifyExportFinished::class,
    ];

    /**
     * @var array<class-string, class-string>
     */
    protected array $policies = [
        DatabaseNotification::class => NotificationPolicy::class,
        DeviceToken::class => DeviceTokenPolicy::class,
    ];

    public function register(): void
    {
        parent::register();

        $this->app->singleton(MailPreviewRegistry::class);

        $this->app->singleton(PushNotifier::class, static function (Application $app): PushNotifier {
            $driver = PushDriver::current();

            return match ($driver) {
                PushDriver::LOG => new LogPushNotifier($app->make(LogManager::class), self::pushLogChannel()),
                PushDriver::SNS => new SnsPushNotifier(
                    $app->make(SnsPlatformEndpoints::class),
                    $app->make(LogManager::class)->channel(self::pushLogChannel()),
                ),
                default => throw new InvalidArgumentException('Unknown push driver ['.$driver.'] (bafo.notifications.push.driver).'),
            };
        });

        // The `sns` driver's endpoints. The client uses the default AWS credential chain (the ECS
        // task role in production); creating it makes no call.
        $this->app->singleton(SnsPlatformEndpoints::class, static function (Application $app): SnsPlatformEndpoints {
            $config = config('bafo.notifications.push.sns');
            $config = is_array($config) ? $config : [];
            $string = static fn (string $key, string $default = ''): string => isset($config[$key]) && is_string($config[$key]) && $config[$key] !== ''
                ? trim($config[$key])
                : $default;
            $number = static fn (string $key, int $default): int => isset($config[$key]) && is_numeric($config[$key]) ? (int) $config[$key] : $default;

            return new SnsPlatformEndpoints(
                client: new SnsClient([
                    'version' => '2010-03-31',
                    'region' => $string('region', 'me-central-1'),
                    'http' => [
                        'connect_timeout' => $number('connect_timeout', 2),
                        'timeout' => $number('timeout', 5),
                    ],
                    'retries' => ['mode' => 'standard', 'max_attempts' => max(1, $number('max_attempts', 2))],
                ]),
                fcmApplicationArn: $string('fcm_platform_application_arn'),
                apnsApplicationArn: $string('apns_platform_application_arn'),
                log: $app->make(LogManager::class)->channel(self::pushLogChannel()),
            );
        });
    }

    private static function pushLogChannel(): string
    {
        $channel = config('bafo.notifications.push.log_channel', 'push');

        return is_string($channel) && $channel !== '' ? $channel : 'push';
    }

    public function boot(): void
    {
        parent::boot();

        $this->callAfterResolving(ChannelManager::class, static function (ChannelManager $channels): void {
            $channels->extend('push', fn (Application $app): PushChannel => $app->make(PushChannel::class));
        });

        foreach (self::EVENT_LISTENERS as $event => $listener) {
            Event::listen($event, $listener);
        }

        Event::listen(NotificationSent::class, BroadcastNewNotification::class);

        // §9.2: the user's own channel only. Channel names carry public ids.
        Broadcast::channel(UserChannel::NAME, UserChannel::class);

        // `{notification}` is the row ULID (§5.8), any case; malformed ids are 404 before querying.
        Route::bind('notification', static function (string $value): DatabaseNotification {
            $notification = Str::isUlid($value) ? DatabaseNotification::query()->find(strtolower($value)) : null;

            return $notification instanceof DatabaseNotification
                ? $notification
                : throw (new ModelNotFoundException)->setModel(DatabaseNotification::class, [$value]);
        });

        $this->registerWebRoutes();
        $this->registerMailPreviews();

        if ($this->app->runningInConsole()) {
            $this->commands([PruneDevicesCommand::class, MailTestCommand::class]);
        }

        $this->callAfterResolving(Schedule::class, static function (Schedule $schedule): void {
            $schedule->command('notifications:prune-devices')->weekly()->onOneServer();
        });
    }

    /**
     * The mail logo (public, no session) and, in `local`, the mail preview.
     */
    private function registerWebRoutes(): void
    {
        if ($this->app->routesAreCached()) {
            return;
        }

        $logoPath = config('bafo.notifications.mail.logo_path', 'mail/brand/bafo-mark.png');

        Route::get(is_string($logoPath) ? $logoPath : 'mail/brand/bafo-mark.png', [MailAssetController::class, 'logo'])
            ->name('notifications.mail.logo');

        if (MailPreviewGate::enabled()) {
            self::registerMailPreviewRoutes();
        }
    }

    /**
     * `/dev/mail-previews` (FEEDBACK_R1 §12.3), only while MailPreviewGate allows it; the former
     * local `/dev/mail` is a permanent redirect to it. Public so tests can register the routes
     * after switching the environment.
     */
    public static function registerMailPreviewRoutes(): void
    {
        Route::middleware('web')->prefix('dev/mail-previews')->name('notifications.mail-preview.')->group(static function (): void {
            Route::get('/', [MailPreviewController::class, 'index'])->name('index');
            Route::get('{key}', [MailPreviewController::class, 'show'])->where('key', '[a-z0-9_.]+')->name('show');
        });

        Route::permanentRedirect('dev/mail', '/dev/mail-previews')->name('notifications.mail-preview.legacy');
        Route::permanentRedirect('dev/mail/{any}', '/dev/mail-previews')->where('any', '.*')->name('notifications.mail-preview.legacy-show');
    }

    /**
     * The catalogue notifications that send mail (FEEDBACK_R1 §12.3), rendered through the real
     * notification with sample parameters. Factories are only called by the preview page.
     */
    private function registerMailPreviews(): void
    {
        $this->callAfterResolving(MailPreviewRegistry::class, static function (MailPreviewRegistry $registry): void {
            self::registerNotificationPreviews($registry);
        });
    }

    private static function registerNotificationPreviews(MailPreviewRegistry $registry): void
    {
        foreach (NotificationType::cases() as $type) {
            if (! $type->sends(DeliveryChannel::Mail)) {
                continue;
            }

            $registry->register(
                $type->value,
                self::previewGroup($type),
                static function (string $locale) use ($type): MailMessage {
                    $name = __('notifications.preview.recipient_name', [], $locale);
                    $recipient = new User(['name' => is_string($name) ? $name : '', 'locale' => $locale]);

                    return $type->notificationClass()::fromPayload(SampleNotifications::payload($type))->toMail($recipient);
                },
            );
        }
    }

    private static function previewGroup(NotificationType $type): string
    {
        return match (true) {
            str_starts_with($type->value, 'subscription.'), str_starts_with($type->value, 'payment.'),
            str_starts_with($type->value, 'invoice.'), str_starts_with($type->value, 'sponsorship.'),
            str_starts_with($type->value, 'voucher.') => 'billing',
            str_starts_with($type->value, 'webhook.'), str_starts_with($type->value, 'import.'),
            str_starts_with($type->value, 'export.') => 'integrations',
            default => 'competitions',
        };
    }
}
