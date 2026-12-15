<?php

namespace App\Http\Requests;

use App\Models\User;
use App\Rules\AllowedEmailDomain;
use App\Rules\PersonName;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ProfileUpdateRequest extends FormRequest
{
    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:255', new PersonName],
            'email' => [
                'required',
                'string',
                'lowercase',
                'email',
                'max:255',
                Rule::unique(User::class)->ignore($this->user()->id),
                // Registration alone is not enough: an account opened with a
                // real address and switched to a throwaway one afterwards
                // ends up in exactly the same place.
                new AllowedEmailDomain,
            ],
            'phone' => ['nullable', 'string', 'regex:/^(\+?880|0)1[3-9]\d{8}$/', 'max:20'],
        ];
    }
}
