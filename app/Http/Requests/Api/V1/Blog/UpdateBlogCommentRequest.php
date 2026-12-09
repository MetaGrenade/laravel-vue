<?php

namespace App\Http\Requests\Api\V1\Blog;

use App\Rules\TextThatShows;
use Illuminate\Foundation\Http\FormRequest;

class UpdateBlogCommentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    public function rules(): array
    {
        return [
            'body' => ['required', 'string', 'max:2000', new TextThatShows],
        ];
    }
}
