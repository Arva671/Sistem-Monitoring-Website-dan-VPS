<?php

namespace App\Http\Requests;

use App\Services\GoogleSearchConsoleService;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;
use Throwable;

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

        if (is_string($this->sitemap_url) && trim($this->sitemap_url) !== '' && ! preg_match('#^https?://#i', trim($this->sitemap_url))) {
            $this->merge(['sitemap_url' => 'https://'.trim($this->sitemap_url)]);
        }

        if (is_string($this->gsc_site_url) && trim($this->gsc_site_url) === '') {
            $this->merge(['gsc_site_url' => null]);
        }

        if (is_string($this->sitemap_url) && trim($this->sitemap_url) === '') {
            $this->merge(['sitemap_url' => null]);
        }

        if (is_string($this->gsc_service_account_json) && trim($this->gsc_service_account_json) === '') {
            $this->merge(['gsc_service_account_json' => null]);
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
            // SEO & Google Search Console (live_and_indexing)
            'gsc_site_url' => [
                'nullable',
                'string',
                'max:255',
                function (string $attribute, mixed $value, \Closure $fail): void {
                    if ($value === null || trim((string) $value) === '') {
                        return;
                    }
                    $str = trim((string) $value);
                    if (str_starts_with($str, 'sc-domain:')) {
                        $domain = substr($str, strlen('sc-domain:'));
                        if ($domain === '' || ! str_contains($domain, '.')) {
                            $fail('Format sc-domain: tidak valid (contoh: sc-domain:domainanda.com).');
                        }

                        return;
                    }
                    if (! filter_var($str, FILTER_VALIDATE_URL) || ! preg_match('#^https?://#i', $str)) {
                        $fail('GSC Site URL harus berupa sc-domain:domain.com atau URL http/https yang valid.');
                    }
                },
            ],
            'sitemap_url' => ['nullable', 'url', 'max:255'],
            'preferred_method' => ['nullable', 'string', Rule::in(['auto', 'gsc_api', 'serper'])],
            'gsc_service_account_file' => ['nullable', 'file', 'max:512'],
            'gsc_service_account_json' => ['nullable', 'string', 'max:32768'],
            'clear_gsc_json' => ['sometimes', 'boolean'],
            'monitor_cwv' => ['sometimes', 'boolean'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }

            $rawJson = $this->resolveServiceAccountJsonInput();
            if ($rawJson === null) {
                return;
            }

            try {
                app(GoogleSearchConsoleService::class)->parseServiceAccountJson($rawJson);
            } catch (Throwable $e) {
                $validator->errors()->add(
                    'gsc_service_account_json',
                    'Service Account JSON Google tidak valid: '.$e->getMessage()
                );
            }
        });
    }

    public function resolveServiceAccountJsonInput(): ?string
    {
        if ($this->hasFile('gsc_service_account_file') && $this->file('gsc_service_account_file')?->isValid()) {
            $contents = file_get_contents($this->file('gsc_service_account_file')->getRealPath());

            return is_string($contents) && trim($contents) !== '' ? trim($contents) : null;
        }

        $pasted = $this->input('gsc_service_account_json');

        return is_string($pasted) && trim($pasted) !== '' ? trim($pasted) : null;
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
            'sitemap_url.url' => 'Format URL Sitemap tidak valid.',
            'preferred_method.in' => 'Metode cek indexing tidak valid.',
        ];
    }
}
