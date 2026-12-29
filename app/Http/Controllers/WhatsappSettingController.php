<?php

namespace App\Http\Controllers;

use App\Http\Requests\UpdateWhatsappSettingRequest;
use App\Http\Resources\WhatsappSettingResource;
use App\Models\AlertHistory;
use App\Models\WhatsappSetting;
use App\Services\FonnteService;
use App\Support\MonitorFormat;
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

        $recentChats = AlertHistory::query()
            ->orderByDesc('sent_at')
            ->orderByDesc('id')
            ->limit(5)
            ->get()
            ->reverse()
            ->values()
            ->map(function (AlertHistory $item): array {
                $isArticleRecap = $item->alert_type === 'recap'
                    && str_starts_with((string) $item->target_name, 'Rekap Artikel');

                $typeMeta = match (true) {
                    $isArticleRecap => ['label' => 'Rekap Artikel Terbaru', 'tone' => 'tone-ok'],
                    $item->alert_type === 'recap' => ['label' => 'Rekap Error 3 Jam', 'tone' => 'tone-warn'],
                    $item->alert_type === 'recovery' => ['label' => 'Pemulihan Sistem', 'tone' => 'tone-ok'],
                    $item->alert_type === 'test' => ['label' => 'Uji Coba Gateway', 'tone' => 'tone-accent'],
                    default => ['label' => 'Alert Insiden', 'tone' => 'tone-danger'],
                };

                $sentWib = MonitorFormat::toWib($item->sent_at);

                return [
                    'id' => $item->id,
                    'alert_type' => $item->alert_type,
                    'type_label' => $typeMeta['label'],
                    'type_tone' => $typeMeta['tone'],
                    'target_name' => $item->target_name,
                    'recipient' => $item->recipient,
                    'message' => $item->message,
                    'is_success' => (bool) $item->is_success,
                    'error_message' => $item->error_message,
                    'sent_date_full' => MonitorFormat::fullDateId($item->sent_at),
                    'sent_short_time' => $sentWib ? $sentWib->format('H:i') : '-',
                    'sent_full_wib' => MonitorFormat::drawerTimestamp($item->sent_at),
                ];
            })
            ->all();

        return view('whatsapp.index', compact('settings', 'recentChats'));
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
        $setting->is_active = true;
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

    public function sendRecap(): RedirectResponse
    {
        $result = $this->fonnteService->sendErrorRecap(3);

        if ($result['sent']) {
            return redirect()->route('whatsapp.index')->with('success', $result['reason']);
        }

        return redirect()->route('whatsapp.index')->with('error', $result['reason']);
    }
}
