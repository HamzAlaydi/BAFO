<?php

declare(strict_types=1);

namespace App\Modules\Competitions\Http\Requests;

use Carbon\CarbonImmutable;
use Illuminate\Foundation\Http\FormRequest;

/**
 * `PUT /competitions/{competition}/qa` (FEEDBACK_R1 §9.2): `{closes_at: datetime | null}`; null
 * follows the effective close.
 */
final class UpdateQaRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, list<string>>
     */
    public function rules(): array
    {
        return [
            'closes_at' => ['present', 'nullable', 'date'],
        ];
    }

    public function closesAt(): ?CarbonImmutable
    {
        $value = $this->validated('closes_at');

        return is_string($value) && $value !== '' ? CarbonImmutable::parse($value)->utc() : null;
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        $value = __('competitions.attributes.qa_closes_at');

        return ['closes_at' => is_string($value) ? $value : 'closes_at'];
    }
}
