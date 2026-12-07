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
        $merged = [
            'is_active' => $this->boolean('is_active'),
            'trigger_website_down' => $this->boolean('trigger_website_down'),
            'trigger_redirect' => $this->boolean('trigger_redirect'),
            'trigger_login_failed' => $this->boolean('trigger_login_failed'),
            'trigger_vps_full' => $this->boolean('trigger_vps_full'),
        ];

        if ($this->has('notify_on_recovery')) {
            $merged['notify_on_recovery'] = $this->boolean('notify_on_recovery');
        }

        $this->merge($merged);
    }

    /**
     * @return array<string, mixed>
     */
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
            'alert_cooldown_minutes' => ['sometimes', 'integer', 'min:1', 'max:1440'],
            'notify_on_recovery' => ['sometimes', 'boolean'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'target_recipient.max' => 'Nomor WhatsApp / ID Grup tujuan terlalu panjang.',
        ];
    }
}
