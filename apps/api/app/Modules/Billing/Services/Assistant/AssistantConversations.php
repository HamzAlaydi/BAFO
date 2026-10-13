<?php

declare(strict_types=1);

namespace App\Modules\Billing\Services\Assistant;

use App\Modules\Billing\Models\EnterpriseAssistantConversation;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Finds a «مساعد بافو» conversation for the visitor asking. Conversations are guest-owned: the
 * only proof of ownership is the unguessable id plus the same IP (stored as an HMAC, never in
 * clear). Unknown, expired or another IP's conversation → 404 `not_found`.
 */
final class AssistantConversations
{
    /** HMAC-SHA256 of the IP with the app key: comparable, not reversible, not linkable across apps. */
    public static function ipHash(?string $ip): string
    {
        return hash_hmac('sha256', (string) $ip, (string) config('app.key'));
    }

    /**
     * @throws NotFoundHttpException
     */
    public static function findForVisitor(string $publicId, ?string $ip): EnterpriseAssistantConversation
    {
        $publicId = mb_strtolower(trim($publicId));
        $conversation = preg_match('/^[0-9a-hjkmnp-tv-z]{26}$/', $publicId) === 1
            ? EnterpriseAssistantConversation::query()->where('public_id', $publicId)->first()
            : null;

        if ($conversation === null
            || ! hash_equals($conversation->ip_hash, self::ipHash($ip))
            || $conversation->isExpired()) {
            throw new NotFoundHttpException;
        }

        return $conversation;
    }
}
