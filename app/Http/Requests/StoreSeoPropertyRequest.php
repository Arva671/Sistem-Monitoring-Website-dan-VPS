<?php

namespace App\Http\Requests;

use App\Services\GoogleSearchConsoleService;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Throwable;

class StoreSeoPropertyRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        if (is_string($this->base_url) && trim($this->base_url) !== '' && ! preg_match('#^https?://#i', trim($this->base_url))) {
            $this->merge(['base_url' => 'https://'.trim($this->base_url)]);
        }

        if (is_string($this->sitemap_url) && trim($this->sitemap_url) !== '' && ! preg_match('#^https?://#i', trim($this->sitemap_url))) {
            $this->merge(['sitemap_url' => 'https://'.trim($this->sitemap_url)]);
        }

        $merge = [
            'is_active' => $this->has('is_active') ? $this->boolean('is_active') : true,
        ];

        if (is_string($this->sitemap_url) && trim($this->sitemap_url) === '') {
            $merge['sitemap_url'] = null;
        }

        if (is_string($this->gsc_site_url) && trim($this->gsc_site_url) === '') {
            $merge['gsc_site_url'] = null;
        }

        if ($this->input('website_id') === '') {
            $merge['website_id'] = null;
        }

        if ($this->hasFile('gsc_service_account_file') && $this->file('gsc_service_account_file')?->isValid()) {
            $merge['gsc_service_account_json'] = (string) file_get_contents($this->file('gsc_service_account_file')->getRealPath());
        } elseif (is_string($this->gsc_service_account_json) && trim($this->gsc_service_account_json) === '') {
            $merge['gsc_service_account_json'] = null;
        }

        $this->merge($merge);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'website_id' => ['nullable', 'integer', 'exists:websites,id'],
            'name' => ['required', 'string', 'max:120'],
            'base_url' => ['required', 'url', 'max:255'],
            'gsc_site_url' => [
                'nullable',
                'string',
                'max:255',
                function (string $attribute, mixed $value, \Closure $fail): void {
                    if ($value === null || $value === '') {
                        return;
                    }
                    $str = trim((string) $value);
                    if (! str_starts_with($str, 'sc-domain:') && ! preg_match('#^https?://#i', $str)) {
                        $fail('Format GSC Site URL harus berupa "sc-domain:domain.com" atau "https://domain.com/".');
                    }
                },
            ],
            'sitemap_url' => ['nullable', 'url', 'max:255'],
            'preferred_method' => ['required', 'string', Rule::in(['auto', 'gsc_api', 'serper'])],
            'gsc_service_account_json' => [
                'nullable',
                'string',
                'max:20000',
                function (string $attribute, mixed $value, \Closure $fail): void {
                    if ($value === null || trim((string) $value) === '') {
                        return;
                    }
                    try {
                        app(GoogleSearchConsoleService::class)->parseServiceAccountJson((string) $value);
                    } catch (Throwable $e) {
                        $fail($e->getMessage());
                    }
                },
            ],
            'clear_gsc_json' => ['sometimes', 'boolean'],
            'check_interval_minutes' => ['required', 'integer', 'min:5', 'max:10080'],
            'is_active' => ['required', 'boolean'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'name.required' => 'Nama properti SEO wajib diisi.',
            'base_url.required' => 'URL utama website wajib diisi.',
            'base_url.url' => 'Format URL utama website tidak valid.',
            'sitemap_url.url' => 'Format URL sitemap.xml tidak valid.',
            'preferred_method.in' => 'Metode pengecekan tidak valid.',
        ];
    }
}
