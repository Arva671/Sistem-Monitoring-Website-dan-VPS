<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreWebsiteRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        if (is_string($this->url) && trim($this->url) !== '' && ! preg_match('#^https?://#i', trim($this->url))) {
            $this->merge(['url' => 'https://'.trim($this->url)]);
        }

        if (is_string($this->login_endpoint_url) && trim($this->login_endpoint_url) !== '' && ! preg_match('#^https?://#i', trim($this->login_endpoint_url))) {
            $this->merge(['login_endpoint_url' => 'https://'.trim($this->login_endpoint_url)]);
        }

        if (is_string($this->tech_stack) && trim($this->tech_stack) === '') {
            $this->merge(['tech_stack' => null]);
        }

        if (is_string($this->expected_keyword) && trim($this->expected_keyword) === '') {
            $this->merge(['expected_keyword' => null]);
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:120'],
            'url' => ['required', 'url', 'max:255'],
            'tech_stack' => ['nullable', 'string', 'max:80'],
            'check_category' => ['required', 'string', Rule::in(['live_only', 'live_and_system', 'live_and_indexing'])],
            'login_endpoint_url' => [
                'nullable',
                'required_if:check_category,live_and_system',
                'url',
                'max:255',
            ],
            'dummy_email' => [
                'nullable',
                'required_if:check_category,live_and_system',
                'string',
                'max:180',
            ],
            'dummy_password' => $this->dummyPasswordRules(),
            'check_interval_minutes' => ['required', 'integer', 'min:1', 'max:1440'],
            'expected_keyword' => ['nullable', 'string', 'max:120'],
            'is_active' => ['sometimes', 'boolean'],
            'is_maintenance' => ['sometimes', 'boolean'],
        ];
    }

    /**
     * @return array<int, string>
     */
    protected function dummyPasswordRules(): array
    {
        return [
            'nullable',
            'required_if:check_category,live_and_system',
            'string',
            'max:255',
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'name.required' => 'Nama website wajib diisi.',
            'url.required' => 'URL target website wajib diisi.',
            'url.url' => 'Format URL target website tidak valid.',
            'check_category.in' => 'Kategori pengecekan tidak valid.',
            'login_endpoint_url.required_if' => 'URL Endpoint Login / Register wajib diisi untuk kategori Live + Fungsi Sistem.',
            'login_endpoint_url.url' => 'Format URL Endpoint Login / Register tidak valid.',
            'dummy_email.required_if' => 'Email / Username Dummy wajib diisi untuk kategori Live + Fungsi Sistem.',
            'dummy_password.required_if' => 'Password Dummy wajib diisi untuk kategori Live + Fungsi Sistem.',
            'dummy_password.required' => 'Password Dummy wajib diisi untuk kategori Live + Fungsi Sistem.',
        ];
    }
}
