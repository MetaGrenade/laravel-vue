<?php

namespace App\Http\Requests\Api\V1\Forum;

use App\Rules\TextThatShows;
use Illuminate\Foundation\Http\FormRequest;

class UpdateForumThreadRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    public function rules(): array
    {
        return [
            'title' => ['required', 'string', 'max:255', new TextThatShows],
            'prefix' => ['sometimes', 'nullable', 'string', 'max:255'],
        ];
    }
}
