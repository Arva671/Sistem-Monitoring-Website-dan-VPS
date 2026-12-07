<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class UpdateWhatsappSettingRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $this->merge([
            'is_active' => $this->boolean('is_active'),
            'trigger_website_down' => $this->boolean('trigger_website_down'),
            'trigger_redirect' => $this->boolean('trigger_redirect'),
            'trigger_login_failed' => $this->boolean('trigger_login_failed'),
            'trigger_vps_full' => $this->boolean('trigger_vps_full'),
        ]);
    }

    public function rules(): array
    {
        return [
            'fonnte_token' => ['nullable', 'string', 'max:500'],
            'clear_token' => ['sometimes', 'boolean'],
            'target_recipient' => ['nullable', 'string', 'max:120'],
            'is_active' => ['required', 'boolean'],
            'trigger_website_down' => ['required', 'boolean'],
            'trigger_redirect' => ['required', 'boolean'],
            'trigger_login_failed' => ['required', 'boolean'],
            'trigger_vps_full' => ['required', 'boolean'],
        ];
    }

    public function messages(): array
    {
        return [
            'target_recipient.max' => 'Nomor WhatsApp / ID Grup tujuan terlalu panjang.',
        ];
    }
}
