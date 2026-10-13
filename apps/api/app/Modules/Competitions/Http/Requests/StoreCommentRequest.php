<?php

declare(strict_types=1);

namespace App\Modules\Competitions\Http\Requests;

use App\Modules\Competitions\Enums\CommentVisibility;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * `POST /competitions/{competition}/comments` (API.md §1.4, FEEDBACK_R1 §9.2): `body` 1–2000,
 * `parent_id` (a top-level comment of the same competition; checked by the controller) and, for
 * issuer replies only, `visibility` (public by default). Participants and invitees may not send
 * `visibility` (PostComment answers 422 on it).
 */
final class StoreCommentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, list<mixed>>
     */
    public function rules(): array
    {
        return [
            'body' => ['required', 'string', 'min:1', 'max:2000'],
            'parent_id' => ['nullable', 'string', 'max:26'],
            'visibility' => ['sometimes', 'nullable', Rule::enum(CommentVisibility::class)],
        ];
    }

    public function visibility(): ?CommentVisibility
    {
        $value = $this->validated('visibility');

        return is_string($value) ? CommentVisibility::from($value) : null;
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        $attributes = [];

        foreach (['body', 'parent_id', 'visibility'] as $field) {
            $value = __('competitions.attributes.'.$field);
            $attributes[$field] = is_string($value) ? $value : $field;
        }

        return $attributes;
    }
}
