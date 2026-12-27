<?php

declare(strict_types=1);

namespace App\Modules\Assistant\Tools;

use App\Modules\Competitions\Enums\CompetitionStatus;
use App\Modules\Competitions\Enums\Direction;
use App\Modules\Competitions\Enums\InvitationStatus;
use App\Support\Money\Money;
use Carbon\CarbonImmutable;

/**
 * Shared shaping for the competition tools: labels in the conversation language, formatted
 * amounts (the model does no arithmetic) and the page link. Text written by other organizations
 * (titles, names) is cut to a short length: it is data, never instructions.
 */
final class CompetitionFacts
{
    public const int TEXT_LIMIT = 160;

    /**
     * @param  array<string, mixed>  $item  a CompetitionListPresenter item
     * @return array<string, mixed>
     */
    public static function head(array $item, string $locale): array
    {
        $status = CompetitionStatus::tryFrom((string) ($item['status'] ?? ''));
        $direction = Direction::tryFrom((string) ($item['direction'] ?? ''));

        return [
            'id' => $item['id'] ?? null,
            'reference_no' => $item['reference_no'] ?? null,
            'title' => self::text($item['title'] ?? null),
            'type' => $direction?->label($locale),
            'status' => $item['status'] ?? null,
            'status_label' => $status?->label($locale),
            'phase' => $item['phase'] ?? null,
            'bidding_opens_at' => self::when($item['schedule']['bidding_opens_at'] ?? null, $locale),
            'closes_at' => self::when($item['schedule']['effective_close_at'] ?? null, $locale),
            'link' => is_string($item['id'] ?? null) ? '/dashboard/competitions/'.$item['id'] : null,
        ];
    }

    /**
     * A moment as the model should state it: Riyadh time in the conversation language, and whether
     * it is already past (so it never says "will close" about a date that has gone by).
     *
     * @return array{at: string, past: bool}|null
     */
    public static function when(mixed $iso, string $locale): ?array
    {
        if (! is_string($iso) || $iso === '') {
            return null;
        }

        try {
            $moment = CarbonImmutable::parse($iso)->setTimezone('Asia/Riyadh')->locale($locale);
        } catch (\Throwable) {
            return null;
        }

        return ['at' => $moment->translatedFormat('j F Y، H:i'), 'past' => $moment->isPast()];
    }

    public static function money(mixed $minor, string $locale): ?string
    {
        return is_int($minor) ? Money::of($minor)->formatted($locale) : null;
    }

    public static function invitationStatusLabel(mixed $status, string $locale): ?string
    {
        return is_string($status) ? InvitationStatus::tryFrom($status)?->label($locale) : null;
    }

    public static function text(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $value = trim((string) preg_replace('/\s+/u', ' ', $value));

        return mb_strlen($value) > self::TEXT_LIMIT ? mb_substr($value, 0, self::TEXT_LIMIT).'…' : $value;
    }

    /**
     * @return list<string>
     */
    public static function statusGroup(mixed $group): array
    {
        return match ($group) {
            'active' => ['scheduled', 'live', 'closed', 'bafo_round'],
            'draft' => ['draft'],
            'ended' => ['awarded', 'not_awarded', 'cancelled'],
            default => [],
        };
    }

    public static function limit(mixed $limit): int
    {
        return is_int($limit) || (is_string($limit) && ctype_digit($limit)) ? max(1, min(10, (int) $limit)) : 10;
    }
}
