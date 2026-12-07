<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class StoreVpsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        if (is_string($this->agent_endpoint_url) && trim($this->agent_endpoint_url) !== '' && ! preg_match('#^https?://#i', trim($this->agent_endpoint_url))) {
            $this->merge(['agent_endpoint_url' => 'http://'.trim($this->agent_endpoint_url)]);
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:64'],
            'ip_address' => ['required', 'string', 'max:45'],
            'agent_endpoint_url' => ['required', 'url', 'max:255'],
            'threshold_percent' => ['required', 'integer', 'min:1', 'max:100'],
            'check_interval_minutes' => ['sometimes', 'integer', 'min:1', 'max:1440'],
            'is_active' => ['sometimes', 'boolean'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'name.required' => 'Nama Server VPS wajib diisi.',
            'ip_address.required' => 'Alamat IP server wajib diisi.',
            'agent_endpoint_url.required' => 'URL Endpoint Agent Monitoring wajib diisi.',
            'agent_endpoint_url.url' => 'Format URL Endpoint Agent Monitoring tidak valid.',
            'threshold_percent.required' => 'Ambang peringatan wajib diisi.',
            'threshold_percent.min' => 'Ambang peringatan minimal 1%.',
            'threshold_percent.max' => 'Ambang peringatan maksimal 100%.',
        ];
    }
}
