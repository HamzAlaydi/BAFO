<?php

declare(strict_types=1);

namespace App\Modules\Notifications\Support;

/**
 * Whether the e-mail previews exist (FEEDBACK_R1 §12.3): never in production; always in `local`;
 * elsewhere (the hosted demo, `staging`) only with `DEMO_MAIL_PREVIEW=true`
 * (`bafo.notifications.mail_preview`).
 */
final class MailPreviewGate
{
    public static function enabled(): bool
    {
        $app = app();

        if ($app->environment('production')) {
            return false;
        }

        return $app->environment('local') || config('bafo.notifications.mail_preview') === true;
    }
}
