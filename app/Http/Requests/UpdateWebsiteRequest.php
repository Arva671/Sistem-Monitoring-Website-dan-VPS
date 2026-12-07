<?php

namespace App\Http\Requests;

use App\Models\Website;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateWebsiteRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        if (is_string($this->url) && $this->url !== '' && ! preg_match('#^https?://#i', $this->url)) {
            $this->merge(['url' => 'https://'.trim($this->url)]);
        }

        if (is_string($this->login_endpoint_url) && $this->login_endpoint_url !== '' && ! preg_match('#^https?://#i', $this->login_endpoint_url)) {
            $this->merge(['login_endpoint_url' => 'https://'.trim($this->login_endpoint_url)]);
        }
    }

    public function rules(): array
    {
        $routeWebsite = $this->route('website') ?? $this->route('id');
        $existing = $routeWebsite instanceof Website
            ? $routeWebsite
            : ($routeWebsite ? Website::query()->find($routeWebsite) : null);

        $needsPassword = $this->input('check_category') === 'live_and_system'
            && (! $existing || empty($existing->dummy_password));

        return [
            'name' => ['required', 'string', 'max:120'],
            'url' => ['required', 'url', 'max:255'],
            'tech_stack' => ['required', 'string', 'max:80'],
            'check_category' => ['required', 'string', Rule::in(['live_only', 'live_and_system'])],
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
            'dummy_password' => array_filter([
                $needsPassword ? 'required' : 'nullable',
                'string',
                'max:255',
            ]),
            'check_interval_minutes' => ['required', 'integer', 'min:1', 'max:1440'],
        ];
    }

    public function messages(): array
    {
        return [
            'name.required' => 'Nama website wajib diisi.',
            'url.required' => 'URL target website wajib diisi.',
            'url.url' => 'Format URL target website tidak valid.',
            'login_endpoint_url.required_if' => 'URL Endpoint Login / Register wajib diisi untuk kategori Live + Fungsi Sistem.',
            'login_endpoint_url.url' => 'Format URL Endpoint Login / Register tidak valid.',
            'dummy_email.required_if' => 'Email / Username Dummy wajib diisi untuk kategori Live + Fungsi Sistem.',
            'dummy_password.required' => 'Password Dummy wajib diisi untuk kategori Live + Fungsi Sistem.',
        ];
    }
}
