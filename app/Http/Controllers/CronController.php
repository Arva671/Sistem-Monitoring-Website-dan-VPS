<?php

namespace App\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;

class CronController extends Controller
{
    public function monitor(Request $request): JsonResponse
    {
        if ($denied = $this->authorizeCron($request)) {
            return $denied;
        }

        Artisan::call('monitor:run', ['--max-seconds' => 200]);

        return response()->json([
            'ok' => true,
            'task' => 'monitor:run',
            'output' => trim(Artisan::output()),
            'ran_at' => now()->toIso8601String(),
        ]);
    }

    public function seo(Request $request): JsonResponse
    {
        if ($denied = $this->authorizeCron($request)) {
            return $denied;
        }

        Artisan::call('seo:check-indexing');

        return response()->json([
            'ok' => true,
            'task' => 'seo:check-indexing',
            'output' => trim(Artisan::output()),
            'ran_at' => now()->toIso8601String(),
        ]);
    }

    public function recap(Request $request): JsonResponse
    {
        if ($denied = $this->authorizeCron($request)) {
            return $denied;
        }

        if (! config('services.fonnte.error_recap_enabled', false)) {
            return response()->json([
                'ok' => true,
                'task' => 'monitor:whatsapp-recap',
                'output' => 'Notifikasi error website & VPS ke WhatsApp sedang dinonaktifkan.',
                'ran_at' => now()->toIso8601String(),
            ]);
        }

        Artisan::call('monitor:whatsapp-recap');

        return response()->json([
            'ok' => true,
            'task' => 'monitor:whatsapp-recap',
            'output' => trim(Artisan::output()),
            'ran_at' => now()->toIso8601String(),
        ]);
    }

    public function articles(Request $request): JsonResponse
    {
        if ($denied = $this->authorizeCron($request)) {
            return $denied;
        }

        $date = trim($request->string('date')->toString());
        $params = $date !== '' ? ['--date' => $date] : ['--auto' => true];

        Artisan::call('articles:send-recap', $params);

        return response()->json([
            'ok' => true,
            'task' => 'articles:send-recap',
            'output' => trim(Artisan::output()),
            'ran_at' => now()->toIso8601String(),
        ]);
    }

    public function prune(Request $request): JsonResponse
    {
        if ($denied = $this->authorizeCron($request)) {
            return $denied;
        }

        Artisan::call('monitor:prune-logs', ['--days' => 30]);

        return response()->json([
            'ok' => true,
            'task' => 'monitor:prune-logs',
            'output' => trim(Artisan::output()),
            'ran_at' => now()->toIso8601String(),
        ]);
    }

    protected function authorizeCron(Request $request): ?JsonResponse
    {
        $configuredSecret = trim((string) config('services.cron.secret', ''));
        if ($configuredSecret === '') {
            return response()->json([
                'ok' => false,
                'message' => 'CRON_SECRET belum dikonfigurasi pada environment.',
            ], 401);
        }

        $provided = trim((string) ($request->bearerToken()
            ?: $request->header('X-Cron-Secret')
            ?: $request->query('secret', '')));

        if ($provided === '' || ! hash_equals($configuredSecret, $provided)) {
            return response()->json([
                'ok' => false,
                'message' => 'Token cron tidak valid.',
            ], 401);
        }

        return null;
    }
}
