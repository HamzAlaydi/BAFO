<?php

declare(strict_types=1);

namespace App\Modules\Competitions\Enums;

/**
 * `comments.visibility` (FEEDBACK_R1 §9.1, D-R1-07): a question is `private` (the issuer and the
 * asker's organisation) until the issuer answers it publicly; announcements are `public`.
 */
enum CommentVisibility: string
{
    case Public = 'public';
    case Private = 'private';

    /** Label in the given locale (default: the app locale). Key: `competitions.enums.comment_visibility.<value>`. */
    public function label(?string $locale = null): string
    {
        $label = __('competitions.enums.comment_visibility.'.$this->value, [], $locale);

        return is_string($label) ? $label : $this->value;
    }
}
