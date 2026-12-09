<?php

namespace App\Http\Controllers;

use App\Http\Resources\ErrorLogResource;
use App\Models\ErrorLog;
use App\Services\AiDiagnosisService;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ErrorLogController extends Controller
{
    public function index(Request $request): View
    {
        $logModels = $this->buildFilteredQuery($request)->get();
        $logs = ErrorLogResource::collection($logModels)->resolve();

        $category = $request->string('category')->toString();
        $status = $request->string('status')->toString();
        $search = trim($request->string('search')->toString());

        $filters = [
            'category' => $category !== 'all' ? $category : '',
            'status' => in_array($status, ['unresolved', 'resolved'], true) ? $status : '',
            'search' => $search,
        ];

        $meta = [
            'total' => ErrorLog::query()->count(),
            'filtered' => count($logs),
            'unresolved' => ErrorLog::query()->where('status', 'unresolved')->count(),
        ];

        $initialSelectedLog = null;
        if ($request->filled('inspect')) {
            $inspectId = (int) $request->input('inspect');
            foreach ($logs as $logItem) {
                if ((int) $logItem['id'] === $inspectId) {
                    $initialSelectedLog = $logItem;
                    break;
                }
            }
            if ($initialSelectedLog === null) {
                $found = ErrorLog::query()->find($inspectId);
                if ($found) {
                    $initialSelectedLog = ErrorLogResource::make($found)->resolve();
                }
            }
        }

        return view('logs.index', compact('logs', 'filters', 'meta', 'initialSelectedLog'));
    }

    public function resolve(ErrorLog $errorLog): RedirectResponse
    {
        $errorLog->update([
            'status' => 'resolved',
            'resolved_at' => now(),
            'resolution_note' => 'Ditandai selesai oleh Admin IT.',
        ]);

        return back()->with('success', 'Insiden pada "'.$errorLog->target_name.'" telah ditandai selesai.');
    }

    public function analyze(
        Request $request,
        ErrorLog $errorLog,
        AiDiagnosisService $aiDiagnosisService
    ): JsonResponse|RedirectResponse {
        $forceRefresh = $request->boolean('force')
            || (is_string($errorLog->ai_summary) && trim($errorLog->ai_summary) !== '');

        $result = $aiDiagnosisService->analyzeIncident($errorLog, $forceRefresh);
        $freshResource = ErrorLogResource::make($errorLog->fresh())->resolve();

        if ($request->expectsJson()) {
            return response()->json([
                'success' => $result['success'],
                'cached' => $result['cached'],
                'message' => $result['message'],
                'log' => $freshResource,
            ], $result['success'] ? 200 : 422);
        }

        return back()->with($result['success'] ? 'success' : 'error', $result['message']);
    }

    public function export(Request $request): StreamedResponse
    {
        $logs = $this->buildFilteredQuery($request)->get();
        $filename = 'ardata-monitor-logs-'.now()->timezone('Asia/Jakarta')->format('Ymd-Hi').'.csv';

        $categoryLabels = [
            'website_down' => 'Website Down',
            'redirect_detected' => 'Redirect ke URL Asing',
            'login_failed' => 'Login/Backend Gagal',
            'content_defaced' => 'Indikasi Defacement / Spam (AI)',
            'vps_resource_full' => 'Resource VPS Penuh',
        ];

        return response()->streamDownload(function () use ($logs, $categoryLabels): void {
            $handle = fopen('php://output', 'w');
            if ($handle === false) {
                return;
            }

            fwrite($handle, "\xEF\xBB\xBF");

            fputcsv($handle, [
                'ID',
                'Waktu Kejadian Awal (WIB)',
                'Terakhir Terjadi (WIB)',
                'Frekuensi',
                'Tipe Target',
                'Nama Target',
                'Kategori Masalah',
                'Kode HTTP',
                'Response Time (ms)',
                'URL Awal',
                'URL Redirect',
                'Alert WA',
                'Status Penanganan',
                'Log Teknis',
            ]);

            foreach ($logs as $log) {
                $latest = $log->last_occurred_at ?? $log->occurred_at;

                fputcsv($handle, [
                    $log->id,
                    $log->occurred_at?->copy()->timezone('Asia/Jakarta')->format('Y-m-d H:i:s'),
                    $latest?->copy()->timezone('Asia/Jakarta')->format('Y-m-d H:i:s'),
                    $log->occurrence_count ?? 1,
                    strtoupper((string) $log->target_type),
                    $log->target_name,
                    $categoryLabels[$log->category] ?? $log->category,
                    $log->http_code ?? 'N/A',
                    $log->response_time_ms ?? 'N/A',
                    $log->initial_url ?? '',
                    $log->redirect_url ?? '',
                    $log->wa_sent ? 'Terkirim' : 'Belum Terkirim',
                    $log->status === 'resolved' ? 'Selesai' : 'Belum Selesai',
                    preg_replace('/\r\n|\r|\n/', ' | ', (string) ($log->technical_log ?? '')),
                ]);
            }

            fclose($handle);
        }, $filename, [
            'Content-Type' => 'text/csv; charset=UTF-8',
        ]);
    }

    protected function buildFilteredQuery(Request $request): Builder
    {
        $query = ErrorLog::query()
            ->orderByDesc('last_occurred_at')
            ->orderByDesc('occurred_at')
            ->orderByDesc('id');

        if ($request->filled('category') && $request->string('category')->toString() !== 'all') {
            $query->where('category', $request->string('category')->toString());
        }

        if ($request->filled('status') && in_array($request->string('status')->toString(), ['unresolved', 'resolved'], true)) {
            $query->where('status', $request->string('status')->toString());
        }

        if ($request->filled('search')) {
            $term = '%'.trim($request->string('search')->toString()).'%';
            $query->where(function (Builder $q) use ($term): void {
                $q->whereLike('target_name', $term, caseSensitive: false)
                    ->orWhereLike('http_code', $term, caseSensitive: false)
                    ->orWhereLike('initial_url', $term, caseSensitive: false)
                    ->orWhereLike('redirect_url', $term, caseSensitive: false)
                    ->orWhereLike('technical_log', $term, caseSensitive: false);
            });
        }

        return $query;
    }
}
