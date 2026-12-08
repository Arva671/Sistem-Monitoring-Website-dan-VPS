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

        if ($this->ram_total_gb === '' || $this->ram_total_gb === null) {
            $this->merge(['ram_total_gb' => null]);
        }

        if ($this->disk_total_gb === '' || $this->disk_total_gb === null) {
            $this->merge(['disk_total_gb' => null]);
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
            'agent_token' => ['nullable', 'string', 'max:255'],
            'threshold_percent' => ['required', 'integer', 'min:1', 'max:100'],
            'ram_total_gb' => ['nullable', 'numeric', 'min:0.1', 'max:65536'],
            'disk_total_gb' => ['nullable', 'numeric', 'min:0.1', 'max:1048576'],
            'check_interval_minutes' => ['sometimes', 'integer', 'min:1', 'max:1440'],
            'is_active' => ['sometimes', 'boolean'],
            'is_maintenance' => ['sometimes', 'boolean'],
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
            'ram_total_gb.numeric' => 'Kapasitas total RAM harus berupa angka (dalam GB).',
            'ram_total_gb.min' => 'Kapasitas total RAM minimal 0,1 GB.',
            'disk_total_gb.numeric' => 'Kapasitas total Disk Storage harus berupa angka (dalam GB).',
            'disk_total_gb.min' => 'Kapasitas total Disk Storage minimal 0,1 GB.',
        ];
    }
}
