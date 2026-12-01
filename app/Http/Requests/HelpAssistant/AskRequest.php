<?php

namespace App\Http\Requests\HelpAssistant;

use Illuminate\Foundation\Http\FormRequest;

class AskRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'question' => ['required', 'string', 'min:3', 'max:300'],
            'page' => ['nullable', 'string', 'max:255'],
        ];
    }
}
