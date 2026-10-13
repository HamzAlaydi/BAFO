<?php

declare(strict_types=1);

namespace App\Modules\Notifications\Support;

use Closure;
use Illuminate\Mail\Mailable;
use Illuminate\Notifications\Messages\MailMessage;
use InvalidArgumentException;

/**
 * The e-mails `/dev/mail-previews` can render (FEEDBACK_R1 §12.3). Modules register theirs from
 * `boot()` (the ARCHITECTURE §3.4 extension-point style):
 *
 *   app(MailPreviewRegistry::class)->register('invitation.subscriber', 'invitations', fn (string $locale): Mailable => …);
 *
 * Factories build their sample data in memory (no database writes) and are only called when a
 * preview is rendered. Groups: invitations, account, competitions, billing, integrations.
 */
final class MailPreviewRegistry
{
    public const array GROUPS = ['invitations', 'account', 'competitions', 'billing', 'integrations'];

    /**
     * @var array<string, array{group: string, factory: Closure(string): (Mailable|MailMessage)}>
     */
    private array $previews = [];

    /**
     * @param  Closure(string): (Mailable|MailMessage)  $factory  builds the mail in the given locale
     */
    public function register(string $key, string $group, Closure $factory): void
    {
        if (! in_array($group, self::GROUPS, true)) {
            throw new InvalidArgumentException("Unknown mail preview group [{$group}].");
        }

        $this->previews[$key] = ['group' => $group, 'factory' => $factory];
    }

    public function has(string $key): bool
    {
        return isset($this->previews[$key]);
    }

    /**
     * Keys by group, in group order then registration order.
     *
     * @return array<string, list<string>>
     */
    public function grouped(): array
    {
        $groups = array_fill_keys(self::GROUPS, []);

        foreach ($this->previews as $key => $preview) {
            $groups[$preview['group']][] = $key;
        }

        return array_filter($groups, static fn (array $keys): bool => $keys !== []);
    }

    /**
     * @return list<string>
     */
    public function keys(): array
    {
        return array_keys($this->previews);
    }

    public function make(string $key, string $locale): Mailable|MailMessage
    {
        $preview = $this->previews[$key] ?? throw new InvalidArgumentException("Unknown mail preview [{$key}].");

        return ($preview['factory'])($locale);
    }
}
