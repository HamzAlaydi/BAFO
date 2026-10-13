<?php

declare(strict_types=1);

namespace App\Modules\Competitions\Http\Requests;

use App\Modules\Competitions\Enums\CommentVisibility;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * `PATCH /competitions/{competition}/comments/{comment}` (FEEDBACK_R1 §9.2): `{visibility}`.
 */
final class UpdateCommentVisibilityRequest extends FormRequest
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
            'visibility' => ['required', Rule::enum(CommentVisibility::class)],
        ];
    }

    public function visibility(): CommentVisibility
    {
        return CommentVisibility::from((string) $this->validated('visibility'));
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        $value = __('competitions.attributes.visibility');

        return ['visibility' => is_string($value) ? $value : 'visibility'];
    }
}
