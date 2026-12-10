<?php

namespace App\Http\Controllers;

use App\Models\SeoSetting;
use App\Services\GoogleSearchConsoleService;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Throwable;

class SeoSettingController extends Controller
{
    public function __construct(
        protected GoogleSearchConsoleService $gscService
    ) {}

    public function index(): View
    {
        $setting = SeoSetting::current();
        $hasJson = $setting->hasGscServiceAccount();
        $clientEmail = $setting->clientEmail();
        $fromEnv = empty($setting->gsc_service_account_json) && ! empty(config('services.gsc.service_account_json'));

        return view('seo.settings', compact('hasJson', 'clientEmail', 'fromEnv'));
    }

    public function update(Request $request): RedirectResponse
    {
        $request->validate([
            'gsc_service_account_file' => ['nullable', 'file', 'max:512'],
            'gsc_service_account_json' => ['nullable', 'string', 'max:32768'],
            'clear_gsc_json' => ['sometimes', 'boolean'],
        ]);

        $setting = SeoSetting::query()->first() ?? new SeoSetting;

        if ($request->boolean('clear_gsc_json')) {
            $setting->gsc_service_account_json = null;
            $setting->save();

            return back()->with('success', 'Kredensial Default Global GSC JSON berhasil dihapus.');
        }

        $rawJson = null;
        if ($request->hasFile('gsc_service_account_file') && $request->file('gsc_service_account_file')?->isValid()) {
            $contents = file_get_contents($request->file('gsc_service_account_file')->getRealPath());
            $rawJson = is_string($contents) && trim($contents) !== '' ? trim($contents) : null;
        } else {
            $pasted = $request->input('gsc_service_account_json');
            $rawJson = is_string($pasted) && trim($pasted) !== '' ? trim($pasted) : null;
        }

        if ($rawJson === null) {
            return back()->withErrors([
                'gsc_service_account_json' => 'Pilih file .json atau tempel isi JSON Service Account terlebih dahulu.',
            ]);
        }

        try {
            $parsed = $this->gscService->parseServiceAccountJson($rawJson);
        } catch (Throwable $e) {
            return back()->withErrors([
                'gsc_service_account_json' => 'Format Service Account JSON tidak valid: '.$e->getMessage(),
            ])->withInput();
        }

        $setting->gsc_service_account_json = $rawJson;
        $setting->save();

        return back()->with(
            'success',
            sprintf('Default Global GSC JSON (%s) berhasil disimpan terenkripsi dan aktif untuk semua website.', $parsed['client_email'])
        );
    }

    public function destroy(): RedirectResponse
    {
        $setting = SeoSetting::query()->first();
        if ($setting) {
            $setting->gsc_service_account_json = null;
            $setting->save();
        }

        return back()->with('success', 'Kredensial Default Global GSC JSON berhasil dihapus.');
    }
}
