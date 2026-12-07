<?php

namespace App\Http\Controllers;

use App\Http\Requests\UpdateWhatsappSettingRequest;
use App\Http\Resources\WhatsappSettingResource;
use App\Models\WhatsappSetting;
use App\Services\FonnteService;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class WhatsappSettingController extends Controller
{
    public function __construct(
        protected FonnteService $fonnteService
    ) {}

    public function index(): View
    {
        $settings = WhatsappSettingResource::make(WhatsappSetting::current())->resolve();

        return view('whatsapp.index', compact('settings'));
    }

    public function update(UpdateWhatsappSettingRequest $request): RedirectResponse
    {
        $validated = $request->validated();
        $setting = WhatsappSetting::query()->first() ?? new WhatsappSetting;

        if (! empty($validated['clear_token'])) {
            $setting->fonnte_token = null;
        } elseif (! empty($validated['fonnte_token'])) {
            $setting->fonnte_token = trim($validated['fonnte_token']);
        }

        $setting->target_recipient = isset($validated['target_recipient']) && trim($validated['target_recipient']) !== ''
            ? trim($validated['target_recipient'])
            : null;
        $setting->is_active = (bool) $validated['is_active'];
        $setting->trigger_website_down = (bool) $validated['trigger_website_down'];
        $setting->trigger_redirect = (bool) $validated['trigger_redirect'];
        $setting->trigger_login_failed = (bool) $validated['trigger_login_failed'];
        $setting->trigger_vps_full = (bool) $validated['trigger_vps_full'];
        $setting->alert_cooldown_minutes = (int) ($validated['alert_cooldown_minutes'] ?? $setting->alert_cooldown_minutes ?? 60);
        $setting->notify_on_recovery = array_key_exists('notify_on_recovery', $validated)
            ? (bool) $validated['notify_on_recovery']
            : ($setting->notify_on_recovery ?? true);
        $setting->save();

        return redirect()->route('whatsapp.index')->with('success', 'Pengaturan integrasi WhatsApp Fonnte berhasil disimpan.');
    }

    public function test(Request $request): RedirectResponse
    {
        $overrideToken = $request->filled('fonnte_token')
            ? trim($request->string('fonnte_token')->toString())
            : null;
        $overrideRecipient = $request->filled('target_recipient')
            ? trim($request->string('target_recipient')->toString())
            : null;

        $result = $this->fonnteService->sendTestMessage($overrideToken, $overrideRecipient);

        if ($result['success']) {
            return redirect()->route('whatsapp.index')->with('success', $result['message']);
        }

        return redirect()->route('whatsapp.index')->with('error', $result['message']);
    }
}
