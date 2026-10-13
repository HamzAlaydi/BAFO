<?php

declare(strict_types=1);

namespace App\Modules\Competitions\Enums;

/**
 * Which invitation e-mail an invitee gets (FEEDBACK_R1 §12.4, item 19):
 *
 *   subscriber      a known organisation with a current plan: "open the competition"
 *   non_subscriber  a known organisation without a plan: "start the free trial" or "subscribe"
 *   sponsored       a sponsored pass is reserved for the invitation: "open the invitation"
 *   unknown_email   no organisation yet: "create an account and start the free trial"
 */
enum InvitationMailVariant: string
{
    case Subscriber = 'subscriber';
    case NonSubscriber = 'non_subscriber';
    case Sponsored = 'sponsored';
    case UnknownEmail = 'unknown_email';

    /** Label in the given locale (default: the app locale). Key: `competitions.enums.invitation_mail_variant.<value>`. */
    public function label(?string $locale = null): string
    {
        $label = __('competitions.enums.invitation_mail_variant.'.$this->value, [], $locale);

        return is_string($label) ? $label : $this->value;
    }
}
