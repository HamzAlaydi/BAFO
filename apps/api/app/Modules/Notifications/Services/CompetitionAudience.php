<?php

declare(strict_types=1);

namespace App\Modules\Notifications\Services;

use App\Modules\Competitions\Enums\InvitationStatus;
use App\Modules\Competitions\Models\Competition;
use App\Modules\Competitions\Models\Participant;
use App\Modules\Identity\Models\User;
use App\Modules\Notifications\Data\ParticipantRecipient;
use Illuminate\Database\Eloquent\Collection;

/**
 * The competition recipient sets of ARCHITECTURE §11.1: the issuer team (active members of the
 * issuer organization), the participant users (active members of each participant
 * organization) and, since FEEDBACK_R1 §8.1, the invitee users (members of the organizations
 * whose invitation is still open).
 */
final readonly class CompetitionAudience
{
    public function __construct(private Recipients $recipients) {}

    /**
     * @return Collection<int, User>
     */
    public function issuerTeam(Competition $competition): Collection
    {
        return $this->recipients->members($competition->organization_id);
    }

    /**
     * The users of the given participants (default: every participant of the competition).
     *
     * @param  iterable<Participant>|null  $participants
     * @return list<ParticipantRecipient>
     */
    public function participantUsers(Competition $competition, ?iterable $participants = null): array
    {
        $rows = [];

        foreach ($participants ?? $competition->participants()->orderBy('id')->get() as $participant) {
            $rows[] = $participant;
        }

        $users = $this->recipients->membersByOrganization(
            array_map(static fn (Participant $participant): int => $participant->organization_id, $rows),
        );

        $recipients = [];

        foreach ($rows as $participant) {
            foreach ($users[$participant->organization_id] ?? [] as $user) {
                $recipients[] = new ParticipantRecipient($participant, $user);
            }
        }

        return $recipients;
    }

    /**
     * The users of the invitee organizations whose invitation is still open (sent or viewed):
     * the known organizations that have not joined (FEEDBACK_R1 §8.1, §9.2).
     *
     * @return list<User>
     */
    public function inviteeUsers(Competition $competition): array
    {
        $organizations = $competition->invitations()
            ->whereIn('status', [InvitationStatus::Sent->value, InvitationStatus::Viewed->value])
            ->whereNotNull('organization_id')
            ->pluck('organization_id')
            ->map(static fn (mixed $id): int => (int) $id)
            ->unique()
            ->values()
            ->all();

        $users = [];

        foreach ($this->recipients->membersByOrganization($organizations) as $members) {
            foreach ($members as $user) {
                $users[] = $user;
            }
        }

        return $users;
    }

    /**
     * The template parameters every competition notification carries.
     *
     * @return array{competition_title: string, direction: string}
     */
    public static function params(Competition $competition): array
    {
        return [
            'competition_title' => $competition->title,
            'direction' => $competition->direction->value,
        ];
    }
}
