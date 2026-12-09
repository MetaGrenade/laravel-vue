<?php

namespace App\Http\Requests\Commerce;

use App\Rules\TextThatShows;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

/**
 * A review as a customer writes it: a rating, an optional headline and the text. All of it is plain text.
 */
class ProductReviewRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    /**
     * @return array<string, array<int, string|ValidationRule>>
     */
    public function rules(): array
    {
        $titleMax = (int) config('commerce.reviews.title_max', 120);
        $bodyMin = (int) config('commerce.reviews.body_min', 10);
        $bodyMax = (int) config('commerce.reviews.body_max', 5000);

        return [
            'rating' => ['required', 'integer', 'between:1,5'],
            'title' => ['nullable', 'string', "max:{$titleMax}", new TextThatShows],
            'body' => ['required', 'string', "min:{$bodyMin}", "max:{$bodyMax}", new TextThatShows],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'rating.required' => __('forms.reviews.rating_required'),
            'rating.between' => __('forms.reviews.rating_between'),
            'body.required' => __('forms.reviews.body_required'),
            'body.min' => __('forms.reviews.body_min'),
        ];
    }
}
