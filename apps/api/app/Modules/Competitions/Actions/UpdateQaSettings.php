<?php

declare(strict_types=1);

namespace App\Modules\Competitions\Actions;

use App\Modules\Competitions\Events\CompetitionUpdated;
use App\Modules\Competitions\Models\Competition;
use App\Modules\Competitions\Services\CompetitionSettings;
use App\Modules\Competitions\Services\DisplayTime;
use App\Modules\Competitions\Services\QaRoom;
use App\Support\Audit\AuditLogger;
use App\Support\Auth\Actor;
use App\Support\Exceptions\ApiException;
use App\Support\Http\Iso;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;

/**
 * `PUT /competitions/{competition}/qa` (FEEDBACK_R1 §9.2, D-R1-08): the date the Q&A room stops
 * accepting posts. Null follows the effective close (and its extensions). A date must be later
 * than now and at most `competitions.qa_max_days_after_close` days after the effective close
 * (the scheduled close in draft): 422 `qa_closes_at_invalid` with `details.max`. Terminal
 * statuses are 409 `competition_not_editable`.
 */
final readonly class UpdateQaSettings
{
    public function __construct(private CompetitionSettings $settings) {}

    public function handle(Competition $competition, ?CarbonImmutable $closesAt, Actor $actor): Competition
    {
        return DB::transaction(function () use ($competition, $closesAt, $actor): Competition {
            $locked = Competition::query()->whereKey($competition->id)->lockForUpdate()->firstOrFail();

            if (! in_array($locked->status, QaRoom::SETTINGS_STATUSES, true)) {
                throw UpdateCompetition::notEditable(['closes_at']);
            }

            if ($closesAt !== null) {
                $reference = ($locked->isDraft() ? $locked->scheduled_close_at : $locked->effective_close_at)
                    ?? $locked->scheduled_close_at;
                $max = $reference?->addDays($this->settings->qaMaxDaysAfterClose());
                $now = CarbonImmutable::instance(Date::now());

                if ($closesAt->lessThanOrEqualTo($now) || ($max !== null && $closesAt->greaterThan($max))) {
                    throw new ApiException(
                        errorCode: 'qa_closes_at_invalid',
                        messageKey: 'competitions.errors.qa_closes_at_invalid',
                        status: 422,
                        errors: ['closes_at' => [self::message($max)]],
                        replace: ['max' => self::display($max)],
                        details: ['max' => Iso::format($max)],
                    );
                }
            }

            $from = $locked->qa_closes_at;
            $locked->qa_closes_at = $closesAt;

            if ($locked->isDirty('qa_closes_at')) {
                $locked->save();

                AuditLogger::log('competition.qa_updated', $locked, [
                    'qa_closes_at' => ['from' => Iso::format($from), 'to' => Iso::format($closesAt)],
                ], actor: $actor, organizationId: $locked->organization_id);

                event(new CompetitionUpdated($locked, ['qa'], $actor));
            }

            return $locked;
        });
    }

    private static function message(?CarbonImmutable $max): string
    {
        $message = __('competitions.errors.qa_closes_at_invalid', ['max' => self::display($max)]);

        return is_string($message) ? $message : 'qa_closes_at_invalid';
    }

    /**
     * The bound in Riyadh time, in the request language (CONVENTIONS §9.1).
     */
    private static function display(?CarbonImmutable $max): string
    {
        return $max === null ? '' : DisplayTime::format($max, app()->getLocale());
    }
}
