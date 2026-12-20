<?php

namespace App\Http\Requests\Settings;

use App\Rules\NameThatShows;
use App\Rules\NotAMadeUpAddress;
use App\Rules\UniqueIgnoringCase;
use App\Support\Localization\PreferenceOptions;
use App\Support\Security\EmailChange;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ProfileUpdateRequest extends FormRequest
{
    protected function prepareForValidation(): void
    {
        $payload = [];

        if ($this->exists('avatar_url')) {
            $avatar = is_string($this->input('avatar_url')) ? trim($this->input('avatar_url')) : '';
            $payload['avatar_url'] = $avatar !== '' ? $avatar : null;
        }

        if ($this->exists('profile_bio')) {
            $bio = is_string($this->input('profile_bio')) ? trim($this->input('profile_bio')) : '';
            $payload['profile_bio'] = $bio !== '' ? $bio : null;
        }

        if ($this->exists('social_links')) {
            $socialLinks = $this->input('social_links');

            if (! is_array($socialLinks)) {
                $socialLinks = [];
            } else {
                $socialLinks = array_values(array_map(
                    fn ($link) => is_array($link) ? $link : [],
                    $socialLinks,
                ));
            }

            $payload['social_links'] = $socialLinks;
        }

        if ($this->exists('timezone')) {
            $timezone = is_string($this->input('timezone')) ? trim($this->input('timezone')) : '';
            $payload['timezone'] = $timezone;
        }

        if ($this->exists('locale')) {
            $locale = is_string($this->input('locale')) ? trim($this->input('locale')) : '';
            $payload['locale'] = $locale;
        }

        if (! empty($payload)) {
            $this->merge($payload);
        }
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        $rules = [
            'nickname' => [
                'required',
                'string',
                'max:255',
                new NameThatShows,
                UniqueIgnoringCase::in('users', 'nickname')->ignore($this->user()->id),
            ],
            'email' => [
                'required',
                'string',
                'lowercase',
                'email',
                'max:255',
                new NotAMadeUpAddress(keeping: $this->user()->email),
                UniqueIgnoringCase::in('users', 'email')->ignore($this->user()->id),
            ],
            'avatar_url' => [
                'nullable',
                'url',
                'max:2048',
            ],
            'forum_signature' => [
                'nullable',
                'string',
                'max:500',
            ],
            'profile_bio' => [
                'nullable',
                'string',
                'max:16000',
            ],
            'social_links' => [
                'nullable',
                'array',
            ],
            'social_links.*.label' => [
                'nullable',
                'string',
                'max:255',
            ],
            'social_links.*.url' => [
                'nullable',
                'url',
                'max:2048',
            ],
            'timezone' => [
                'sometimes',
                'filled',
                'string',
                Rule::in(PreferenceOptions::timezoneValues()),
            ],
            'locale' => [
                'sometimes',
                'filled',
                'string',
                Rule::in(PreferenceOptions::localeValues()),
            ],
        ];

        // A new address is where "Forgot your password?" writes to, so it is asked for with the password (docs/two-factor.md). Only then:
        // a save that leaves the address as it is asks for nothing, and neither does a member whose address the site made up.
        if (EmailChange::needsPassword($this->user(), $this->input('email'))) {
            $rules['current_password'] = ['bail', 'required', 'string', 'current_password'];
        }

        return $rules;
    }
}
