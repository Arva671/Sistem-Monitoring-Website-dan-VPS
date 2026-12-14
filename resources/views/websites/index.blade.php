@extends('layouts.app')

@section('title', 'Manajemen Website')

@php
    use App\Support\MonitorFormat;

    $techStackOptions = [
        'React + Laravel',
        'WordPress',
        'Node.js',
        'Laravel',
        'Next.js',
        'CodeIgniter',
        'Custom PHP',
    ];

    $alpineConfig = [
        'reopenModal' => $errors->any(),
        'isEdit' => (bool) old('_edit_website_id'),
        'editId' => old('_edit_website_id') ? (int) old('_edit_website_id') : null,
        'storeUrl' => url('/websites'),
        'old' => [
            'name' => old('name', ''),
            'tech_stack' => old('tech_stack', ''),
            'url' => old('url', ''),
            'check_category' => old('check_category', 'live_and_system'),
            'login_endpoint_url' => old('login_endpoint_url', ''),
            'dummy_email' => old('dummy_email', ''),
            'check_interval_minutes' => (int) old('check_interval_minutes', 5),
            'has_dummy_password' => (bool) old('_has_dummy_password', false),
            'gsc_site_url' => old('gsc_site_url', ''),
            'sitemap_url' => old('sitemap_url', ''),
            'preferred_method' => old('preferred_method', 'auto'),
            'has_gsc_credentials' => (bool) old('_has_gsc_credentials', false),
            'gsc_client_email' => old('_gsc_client_email', ''),
            'monitor_cwv' => (bool) old('monitor_cwv', false),
        ],
    ];
@endphp

@section('content')
    <div
        x-data="websitePage(@js($alpineConfig))"
        @keydown.escape.window="closeModal(); closeDelete(); closeUrlPopup(); closeDebug();"
        style="display: contents;"
    >
        <header class="page-header">
            <div>
                <h1>Manajemen Website</h1>
                <p>Kelola target monitoring website dan pengecekan fungsi sistem secara dinamis</p>
            </div>
            <div class="header-actions" x-data="{ checkingAll: false }">
                <x-auto-refresh-toggle />

                @if(($filters['category'] ?? '') === 'live_and_indexing' || ($meta['indexing_count'] ?? 0) > 0)
                    <a
                        href="{{ route('websites.seo-export') }}"
                        class="button button-outline"
                        title="Ekspor laporan audit SEO & Live Indexing ke CSV"
                    >
                        <svg aria-hidden="true" class="icon" width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round">
                            <path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"></path>
                            <polyline points="7 10 12 15 17 10"></polyline>
                            <line x1="12" y1="15" x2="12" y2="3"></line>
                        </svg>
                        <span>Ekspor SEO CSV</span>
                    </a>
                @endif

                @if(!auth()->check() || auth()->user()->isAdmin())
                    @if($meta['total'] > 0)
                        <form method="POST" action="{{ route('websites.check-all') }}" @submit="checkingAll = true">
                            @csrf
                            <button
                                type="submit"
                                class="button button-outline"
                                :disabled="checkingAll"
                                :aria-busy="checkingAll ? 'true' : 'false'"
                            >
                                <svg aria-hidden="true" class="icon" :class="checkingAll ? 'spin-icon' : ''" width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round">
                                    <path d="M19.5 10A7.7 7.7 0 0 0 6 6.5L4 9m0 0V4m0 5h5m-4.5 5A7.7 7.7 0 0 0 18 17.5l2-2.5m0 0v5m0-5h-5"></path>
                                </svg>
                                <span x-text="checkingAll ? 'Memeriksa...' : 'Cek Semua'">Cek Semua</span>
                            </button>
                        </form>
                    @endif

                    <button type="button" class="button button-primary" @click="openCreate()">
                        <svg aria-hidden="true" class="icon" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round">
                            <path d="M12 5v14M5 12h14"></path>
                        </svg>
                        Tambah Website
                    </button>
                @endif
            </div>
        </header>

        <div class="workspace-content website-content">
            <header class="section-header">
                <div>
                    <h2>Target Pemantauan</h2>
                    <p>Status ketersediaan dan fungsi sistem setiap website.</p>
                </div>
            </header>

            <form method="GET" action="{{ route('websites.index') }}" class="filter-bar">
                <label class="search">
                    <svg aria-hidden="true" class="icon" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round">
                        <circle cx="10.5" cy="10.5" r="5.8"></circle>
                        <path d="m15 15 4.5 4.5"></path>
                    </svg>
                    <input
                        type="search"
                        name="search"
                        value="{{ $filters['search'] }}"
                        aria-label="Cari nama website atau URL..."
                        placeholder="Cari nama website atau URL..."
                    />
                </label>

                <span class="select-wrap">
                    <select
                        name="category"
                        aria-label="Filter kategori"
                        onchange="this.form.submit()"
                    >
                        <option value="" @selected($filters['category'] === '')>Semua Kategori</option>
                        <option value="live_only" @selected($filters['category'] === 'live_only')>Live Saja</option>
                        <option value="live_and_system" @selected($filters['category'] === 'live_and_system')>Live + Fungsi Sistem</option>
                        <option value="live_and_indexing" @selected($filters['category'] === 'live_and_indexing')>Live + Indexing</option>
                    </select>
                    <svg aria-hidden="true" class="icon" width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round">
                        <path d="m6.5 9 5.5 5.5L17.5 9"></path>
                    </svg>
                </span>

                <span class="select-wrap">
                    <select
                        name="status"
                        aria-label="Filter status"
                        onchange="this.form.submit()"
                    >
                        <option value="" @selected($filters['status'] === '')>Semua Status</option>
                        <option value="normal" @selected($filters['status'] === 'normal')>Normal</option>
                        <option value="problem" @selected($filters['status'] === 'problem')>Bermasalah</option>
                        <option value="pending" @selected($filters['status'] === 'pending')>Menunggu Cek</option>
                    </select>
                    <svg aria-hidden="true" class="icon" width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round">
                        <path d="m6.5 9 5.5 5.5L17.5 9"></path>
                    </svg>
                </span>

                <span class="select-wrap">
                    <select
                        name="per_page"
                        aria-label="Tampilkan per halaman"
                        onchange="this.form.submit()"
                    >
                        <option value="25" @selected(($filters['per_page'] ?? '25') === '25')>25 / halaman</option>
                        <option value="50" @selected(($filters['per_page'] ?? '25') === '50')>50 / halaman</option>
                        <option value="100" @selected(($filters['per_page'] ?? '25') === '100')>100 / halaman</option>
                        <option value="all" @selected(($filters['per_page'] ?? '25') === 'all')>Semua ({{ $meta['total'] }})</option>
                    </select>
                    <svg aria-hidden="true" class="icon" width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round">
                        <path d="m6.5 9 5.5 5.5L17.5 9"></path>
                    </svg>
                </span>
            </form>

            <div class="panel table-panel">
                <div class="table-scroll" @if(($filters['per_page'] ?? '25') === 'all') style="max-height: 75vh; overflow-y: auto;" @endif>
                    <table class="website-table">
                    <colgroup>
                        <col style="width: 21%;" />
                        <col style="width: 10%;" />
                        <col style="width: 14%;" />
                        <col style="width: 16%;" />
                        <col style="width: 13%;" />
                        <col style="width: 12%;" />
                        <col style="width: 14%;" />
                    </colgroup>
                    <thead>
                        <tr>
                            <th>Nama &amp; URL Website</th>
                            <th>Tech Stack</th>
                            <th>Kategori Pengecekan</th>
                            <th>Status Live &amp; Anti-Redirect</th>
                            <th>Status Fungsi Sistem</th>
                            <th>Response Time</th>
                            <th>Aksi</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse($websites as $website)
                            <tr style="content-visibility: auto; contain-intrinsic-size: auto 72px;">
                                <td>
                                    <div style="display: flex; align-items: center; gap: 6px; flex-wrap: wrap;">
                                        <strong>{{ $website['name'] }}</strong>
                                        @if(!empty($website['is_maintenance']))
                                            <span class="badge tone-warn" title="Alert WhatsApp dibungkam sementara">Maintenance</span>
                                        @endif
                                    </div>
                                    <span class="cell-sub mono">{{ $website['domain'] }}</span>
                                    @if($website['ssl_days_remaining'] !== null)
                                        @php
                                            $sslDays = (int) $website['ssl_days_remaining'];
                                            $sslTone = $sslDays <= 7 ? 'tone-danger' : ($sslDays <= 14 ? 'tone-warn' : 'tone-ok');
                                        @endphp
                                        <span class="badge {{ $sslTone }}" style="margin-top: 4px; font-size: 11px;">
                                            SSL: {{ $sslDays <= 0 ? 'Kedaluwarsa' : $sslDays . ' hari' }}
                                        </span>
                                    @endif
                                </td>
                                <td>
                                    @if(!empty($website['tech_stack']))
                                        {{ $website['tech_stack'] }}
                                    @elseif(($website['live_status'] ?? '') === 'redirect')
                                        <span class="badge tone-neutral" title="Tech stack tidak dapat dideteksi karena website mengalami redirect">Tidak Terdeteksi</span>
                                    @elseif(($website['live_status'] ?? '') === 'down')
                                        <span class="badge tone-neutral" title="Tech stack tidak dapat dideteksi karena website sedang down">Tidak Terdeteksi</span>
                                    @elseif(($website['live_status'] ?? '') === 'online')
                                        <span class="badge tone-neutral">Custom / Lainnya</span>
                                    @else
                                        <span class="badge tone-neutral">Menunggu Cek</span>
                                    @endif
                                </td>
                                <td>
                                    @if($website['check_category'] === 'live_and_system')
                                        <span class="badge tone-accent">Live + Fungsi Sistem</span>
                                    @elseif($website['check_category'] === 'live_and_indexing')
                                        <span class="badge tone-ok">Live + Indexing</span>
                                    @else
                                        <span class="badge tone-neutral">Live Saja</span>
                                    @endif
                                </td>
                                <td>
                                    @if($website['live_status'] === 'online')
                                        <span class="badge tone-ok">
                                            <span class="status-dot"></span>
                                            Utuh ({{ $website['http_status'] ?: 200 }} OK)
                                        </span>
                                    @elseif($website['live_status'] === 'redirect')
                                        <span class="badge tone-danger">
                                            <span class="status-dot"></span>
                                            Terdeteksi Redirect
                                        </span>
                                    @elseif($website['live_status'] === 'down')
                                        <span class="badge tone-danger">
                                            <span class="status-dot"></span>
                                            Down{{ $website['http_status'] ? ' (' . $website['http_status'] . ')' : '' }}
                                        </span>
                                    @else
                                        <span class="badge tone-neutral">
                                            <span class="status-dot"></span>
                                            Menunggu Cek
                                        </span>
                                    @endif
                                </td>
                                <td>
                                    @if($website['check_category'] === 'live_and_indexing')
                                        @php
                                            $seoIdxStatus = $website['seo_index_status'] ?? $website['google_index_status'] ?? 'pending';
                                            $seoMethod = $website['seo_method_used'] ?? null;
                                            $metaStr = strtolower((string) ($website['meta_robots'] ?? ''));
                                            $hasMetaNoindex = str_contains($metaStr, 'noindex') || preg_match('/\bnone\b/', $metaStr) === 1;
                                            $robotsBlocked = ($website['robots_txt_allowed'] ?? true) === false;
                                            $canonicalMismatch = ($website['canonical_status'] ?? '') === 'mismatch';

                                            [$idxLabel, $idxTone] = match ($seoIdxStatus) {
                                                'indexed' => ['Terindeks (GSC Resmi)', 'tone-ok'],
                                                'indexable' => ['Indexable (Teknis OK)', 'tone-ok'],
                                                'not_indexed_yet' => ['Belum Terindeks', 'tone-warn'],
                                                'blocked_technical' => ['Diblokir Teknis', 'tone-danger'],
                                                'deindexed' => ['De-indexed', 'tone-danger'],
                                                default => $website['login_status'] === 'failed'
                                                    ? ['Diblokir Teknis', 'tone-danger']
                                                    : ($website['login_status'] === 'success'
                                                        ? ['Indexable (Teknis OK)', 'tone-ok']
                                                        : ['Menunggu Cek', 'tone-neutral']),
                                            };

                                            $auditChips = [];
                                            if ($website['http_status']) {
                                                $auditChips[] = 'HTTP '.$website['http_status'];
                                            }
                                            if ($hasMetaNoindex) {
                                                $auditChips[] = 'Noindex';
                                            }
                                            if ($robotsBlocked) {
                                                $auditChips[] = 'Robots Disallow';
                                            }
                                            if ($canonicalMismatch) {
                                                $auditChips[] = 'Canonical Mismatch';
                                            }
                                        @endphp
                                        <span class="badge {{ $idxTone }}">
                                            <span class="status-dot"></span>
                                            {{ $idxLabel }}
                                        </span>
                                        @if(count($auditChips) > 0)
                                            <span class="cell-sub mono">{{ implode(' • ', $auditChips) }}</span>
                                        @endif
                                        @php
                                            $extraChips = [];
                                            if (($website['ai_blocked_count'] ?? 0) > 0) {
                                                $extraChips[] = 'AI Blokir: '.$website['ai_blocked_count'].' bot';
                                            }
                                            if ($website['has_llms_txt'] === true) {
                                                $extraChips[] = 'llms.txt ✓';
                                            }
                                            if (($website['cwv_mobile_score'] ?? null) !== null) {
                                                $extraChips[] = 'CWV '.$website['cwv_mobile_score'];
                                            }
                                            if (($website['sitemap_removed_count'] ?? 0) > 0) {
                                                $extraChips[] = 'Sitemap -'.$website['sitemap_removed_count'];
                                            }
                                            if (!empty($website['has_gsc_credentials'])) {
                                                $extraChips[] = 'GSC '.($website['daily_gsc_quota_used'] ?? 0).'/2000';
                                            }
                                        @endphp
                                        @if(count($extraChips) > 0)
                                            <span class="cell-sub mono">{{ implode(' • ', $extraChips) }}</span>
                                        @endif

                                        @php
                                            $discoveredCount = (int) ($website['seo_urls_count'] ?? 0);
                                        @endphp
                                        <button
                                            type="button"
                                            class="seo-url-trigger"
                                            @click="openUrlPopup(@js([
                                                'id' => $website['id'],
                                                'name' => $website['name'],
                                                'url' => $website['url'],
                                                'list_url' => route('websites.seo-urls.index', $website['id']),
                                                'discover_url' => route('websites.discover-urls', $website['id']),
                                                'import_url' => route('websites.seo-urls.store', $website['id']),
                                            ]))"
                                        >
                                            <svg aria-hidden="true" class="icon" width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                                                <path d="M10 13a5 5 0 0 0 7.54.54l3-3a5 5 0 0 0-7.07-7.07l-1.72 1.71"></path>
                                                <path d="M14 11a5 5 0 0 0-7.54-.54l-3 3a5 5 0 0 0 7.07 7.07l1.71-1.71"></path>
                                            </svg>
                                            <span
                                                x-text="(discoveredCounts[{{ $website['id'] }}] ?? {{ $discoveredCount }}) > 0 ? ((discoveredCounts[{{ $website['id'] }}] ?? {{ $discoveredCount }}) + ' URL ditemukan • Lihat daftar') : 'Scan URL • Lihat daftar'"
                                            >{{ $discoveredCount > 0 ? ($discoveredCount.' URL ditemukan • Lihat daftar') : 'Scan URL • Lihat daftar' }}</span>
                                        </button>
                                    @elseif($website['check_category'] !== 'live_and_system' || $website['login_status'] === 'na')
                                        <span class="badge tone-neutral">
                                            <span class="status-dot"></span>
                                            N/A
                                        </span>
                                    @elseif($website['login_status'] === 'success')
                                        <span class="badge tone-ok">
                                            <span class="status-dot"></span>
                                            Login Sukses
                                        </span>
                                    @elseif($website['login_status'] === 'failed')
                                        <span class="badge tone-danger">
                                            <span class="status-dot"></span>
                                            Login Gagal
                                        </span>
                                    @else
                                        <span class="badge tone-neutral">
                                            <span class="status-dot"></span>
                                            Menunggu
                                        </span>
                                    @endif
                                </td>
                                <td class="mono">{{ MonitorFormat::responseTime($website['response_time_ms']) }}</td>
                                <td>
                                    <div class="table-actions" style="display: grid; grid-template-columns: repeat(3, max-content); gap: 6px; align-items: center; justify-content: start;" x-data="{ checkingRow: false }">
                                        @if(!auth()->check() || auth()->user()->isAdmin())
                                            <form
                                                method="POST"
                                                action="{{ route('websites.check', $website['id']) }}"
                                                @submit="checkingRow = true"
                                            >
                                                @csrf
                                                <button
                                                    type="submit"
                                                    class="icon-button"
                                                    title="Cek Sekarang"
                                                    aria-label="Cek Sekarang"
                                                    :disabled="checkingRow"
                                                >
                                                    <svg aria-hidden="true" class="icon" :class="checkingRow ? 'spin-icon' : ''" width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round">
                                                        <path d="M19.5 10A7.7 7.7 0 0 0 6 6.5L4 9m0 0V4m0 5h5m-4.5 5A7.7 7.7 0 0 0 18 17.5l2-2.5m0 0v5m0-5h-5"></path>
                                                    </svg>
                                                </button>
                                            </form>

                                            <form
                                                method="POST"
                                                action="{{ route('websites.maintenance', $website['id']) }}"
                                            >
                                                @csrf
                                                @method('PATCH')
                                                <button
                                                    type="submit"
                                                    class="icon-button"
                                                    style="{{ !empty($website['is_maintenance']) ? 'color: var(--warn); border-color: var(--warn);' : '' }}"
                                                    title="{{ !empty($website['is_maintenance']) ? 'Nonaktifkan Mode Maintenance' : 'Aktifkan Mode Maintenance (Bungkam Alert WA)' }}"
                                                    aria-label="Toggle Mode Maintenance"
                                                >
                                                    <svg aria-hidden="true" class="icon" width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round">
                                                        <path d="M14.7 6.3a1 1 0 0 0 0 1.4l1.6 1.6a1 1 0 0 0 1.4 0l3.77-3.77a6 6 0 0 1-7.94 7.94l-6.91 6.91a2.12 2.12 0 0 1-3-3l6.91-6.91a6 6 0 0 1 7.94-7.94l-3.76 3.76z"></path>
                                                    </svg>
                                                </button>
                                            </form>
                                        @endif

                                        <button
                                            type="button"
                                            class="icon-button"
                                            title="Scan Defacement & Konten Judi/Spam (AI)"
                                            aria-label="Scan Defacement AI"
                                            :disabled="scanningDefaceId === {{ $website['id'] }}"
                                            @click="scanDefacement({{ $website['id'] }}, '{{ route('websites.check-defacement', $website['id']) }}')"
                                        >
                                            <svg aria-hidden="true" class="icon" :class="scanningDefaceId === {{ $website['id'] }} ? 'spin-icon' : ''" width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round">
                                                <path d="M12 3l7 3v5c0 5-3.5 8.8-7 10-3.5-1.2-7-5-7-10V6l7-3z"></path>
                                                <path d="m9.5 12 1.8 1.8 3.5-3.8"></path>
                                            </svg>
                                        </button>

                                        @if($website['check_category'] === 'live_and_indexing' && !empty($website['has_gsc_credentials']))
                                            <form method="POST" action="{{ route('websites.test-gsc', $website['id']) }}">
                                                @csrf
                                                <button
                                                    type="submit"
                                                    class="icon-button"
                                                    title="Tes Koneksi GSC API"
                                                    aria-label="Tes Koneksi GSC API"
                                                >
                                                    <svg aria-hidden="true" class="icon" width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round">
                                                        <circle cx="11" cy="11" r="7"></circle>
                                                        <path d="m20 20-3.5-3.5"></path>
                                                        <path d="M8.5 11.2 10.2 13l3.3-3.6"></path>
                                                    </svg>
                                                </button>
                                            </form>
                                        @endif

                                        <button
                                            type="button"
                                            class="icon-button"
                                            title="{{ $website['check_category'] === 'live_and_indexing' ? 'Detail Audit SEO & Debug' : 'Detail Debug' }}"
                                            aria-label="Detail Debug"
                                            @click="openDebug(@js($debugPayloads[$website['id']]))"
                                        >
                                            <svg aria-hidden="true" class="icon" width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round">
                                                <polyline points="16 18 22 12 16 6"></polyline>
                                                <polyline points="8 6 2 12 8 18"></polyline>
                                            </svg>
                                        </button>

                                        @if(!auth()->check() || auth()->user()->isAdmin())
                                            <button
                                                type="button"
                                                class="icon-button"
                                                title="Edit"
                                                aria-label="Edit"
                                                @click="openEdit(@js($website))"
                                            >
                                                <svg aria-hidden="true" class="icon" width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round">
                                                    <path d="M16.5 3.5a2.1 2.1 0 0 1 3 3L7 19l-4 1 1-4Z"></path>
                                                </svg>
                                            </button>

                                            <button
                                                type="button"
                                                class="icon-button danger-hover"
                                                title="Hapus"
                                                aria-label="Hapus"
                                                @click="openDelete(@js($website))"
                                            >
                                                <svg aria-hidden="true" class="icon" width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round">
                                                    <path d="M3 6h18m-2 0v14a2 2 0 0 1-2 2H7a2 2 0 0 1-2-2V6m3 0V4a2 2 0 0 1 2-2h4a2 2 0 0 1 2 2v2m-6 5v6m4-6v6"></path>
                                                </svg>
                                            </button>
                                        @endif
                                    </div>
                                </td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="7" class="empty-state">
                                    <div class="empty-box">
                                        <span class="empty-icon">
                                            <svg aria-hidden="true" class="icon" width="19" height="19" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round">
                                                <circle cx="12" cy="12" r="8.5"></circle>
                                                <path d="M3.5 12h17M12 3.5a13 13 0 0 1 0 17 13 13 0 0 1 0-17Z"></path>
                                            </svg>
                                        </span>
                                        <strong>
                                            {{ $meta['total'] === 0 ? 'Belum ada website yang dipantau' : 'Tidak ada target website yang sesuai' }}
                                        </strong>
                                        <p>
                                            {{ $meta['total'] === 0
                                                ? 'Klik tombol + Tambah Website untuk mendaftarkan target pemantauan HTTP, anti-redirect, dan fungsi login.'
                                                : 'Ubah kata kunci pencarian atau opsi filter kategori dan status di atas.' }}
                                        </p>
                                        @if($meta['total'] === 0)
                                            <button
                                                type="button"
                                                class="button button-primary"
                                                style="margin-top: 4px;"
                                                @click="openCreate()"
                                            >
                                                <svg aria-hidden="true" class="icon" width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round">
                                                    <path d="M12 5v14M5 12h14"></path>
                                                </svg>
                                                Tambah Website Pertama
                                            </button>
                                        @endif
                                    </div>
                                </td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
                </div>

                <div class="table-footer" style="display: flex; align-items: center; justify-content: space-between; gap: 12px; flex-wrap: wrap;">
                    <span>
                        Menampilkan {{ $paginator->firstItem() ?? 0 }}–{{ $paginator->lastItem() ?? 0 }} dari {{ $paginator->total() }} target
                    </span>

                    @if($paginator->hasPages())
                        <div style="display: flex; align-items: center; gap: 6px;">
                            @if($paginator->onFirstPage())
                                <span class="button button-outline" style="opacity: 0.45; pointer-events: none; padding: 5px 10px; font-size: 12px;">&larr; Sebelumnya</span>
                            @else
                                <a href="{{ $paginator->previousPageUrl() }}" class="button button-outline" style="padding: 5px 10px; font-size: 12px;">&larr; Sebelumnya</a>
                            @endif

                            <span class="mono" style="font-size: 12px; color: var(--muted); padding: 0 6px;">
                                Hal {{ $paginator->currentPage() }} / {{ $paginator->lastPage() }}
                            </span>

                            @if($paginator->hasMorePages())
                                <a href="{{ $paginator->nextPageUrl() }}" class="button button-outline" style="padding: 5px 10px; font-size: 12px;">Berikutnya &rarr;</a>
                            @else
                                <span class="button button-outline" style="opacity: 0.45; pointer-events: none; padding: 5px 10px; font-size: 12px;">Berikutnya &rarr;</span>
                            @endif
                        </div>
                    @endif
                </div>
            </div>
        </div>

        {{-- Modal Tambah / Edit Website --}}
        <div
            class="modal-backdrop"
            x-show="openAddModal"
            x-cloak
            x-transition.opacity.duration.150ms
            @click.self="closeModal()"
        >
            <div
                role="dialog"
                aria-modal="true"
                aria-labelledby="website-modal-title"
                class="modal"
            >
                <form method="POST" :action="formAction" enctype="multipart/form-data" @submit="isSubmitting = true">
                    @csrf
                    <input type="hidden" name="_edit_website_id" :value="isEdit ? editId : ''" />
                    <input type="hidden" name="_has_dummy_password" :value="hasDummyPassword ? 1 : 0" />
                    <input type="hidden" name="_has_gsc_credentials" :value="hasGscCredentials ? 1 : 0" />
                    <input type="hidden" name="_gsc_client_email" :value="gscClientEmail" />
                    <template x-if="isEdit">
                        <input type="hidden" name="_method" value="PUT" />
                    </template>

                    <header class="modal-header">
                        <span class="feature-icon tone-accent">
                            <svg aria-hidden="true" class="icon" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round">
                                <circle cx="12" cy="12" r="8.5"></circle>
                                <path d="M3.5 12h17M12 3.5a13 13 0 0 1 0 17 13 13 0 0 1 0-17Z"></path>
                            </svg>
                        </span>
                        <div>
                            <h2 id="website-modal-title" x-text="isEdit ? 'Ubah Target Pemantauan' : 'Tambah Website Monitoring'">
                                Tambah Website Monitoring
                            </h2>
                            <p x-text="isEdit ? 'Perbarui konfigurasi target dan interval pengecekan' : 'Tambahkan target pemantauan baru tanpa mengubah kode sistem'">
                                Tambahkan target pemantauan baru tanpa mengubah kode sistem
                            </p>
                        </div>
                        <button
                            type="button"
                            class="icon-button"
                            aria-label="Tutup"
                            title="Tutup"
                            :disabled="isSubmitting"
                            @click="closeModal()"
                        >
                            <svg aria-hidden="true" class="icon" width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round">
                                <path d="m6 6 12 12M18 6 6 18"></path>
                            </svg>
                        </button>
                    </header>

                    <div class="modal-body">
                        @if($errors->any())
                            <div class="form-error">{{ $errors->first() }}</div>
                        @endif

                        <div class="form-grid">
                            <label class="field">
                                <span>Nama Website</span>
                                <input
                                    type="text"
                                    name="name"
                                    required
                                    maxlength="120"
                                    placeholder="Contoh: Sistem HRIS Internal"
                                    x-model="name"
                                />
                            </label>

                            <div class="field">
                                <span>Tech Stack</span>
                                <input type="hidden" name="tech_stack" :value="isEdit ? techStack : ''" />
                                <div
                                    style="display: flex; align-items: center; gap: 8px; min-height: 38px; padding: 8px 12px; border-radius: 8px; border: 1px dashed var(--line); background: var(--surface-subtle, rgba(0,0,0,0.02)); font-size: 12.5px; color: var(--muted);"
                                >
                                    <span class="badge tone-accent" style="flex-shrink: 0;">Auto-Detect AI</span>
                                    <span x-text="(isEdit && techStack) ? techStack : 'Terdeteksi otomatis oleh AI saat disimpan/dicek'"></span>
                                </div>
                            </div>
                        </div>

                        <label class="field">
                            <span>URL Target Website</span>
                            <input
                                type="text"
                                inputmode="url"
                                name="url"
                                class="mono"
                                required
                                placeholder="https://domain-target.co.id"
                                x-model="url"
                                @blur="if (url && !/^https?:\/\//i.test(url.trim())) url = 'https://' + url.trim()"
                            />
                        </label>

                        <fieldset>
                            <legend>Kategori Pengecekan</legend>
                            <div class="form-grid">
                                <label class="radio-card" :class="checkCategory === 'live_only' ? 'is-checked' : ''">
                                    <input
                                        type="radio"
                                        name="check_category"
                                        value="live_only"
                                        x-model="checkCategory"
                                    />
                                    <span class="radio-mark" aria-hidden="true">
                                        <svg x-show="checkCategory === 'live_only'" width="10" height="10" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.6" stroke-linecap="round" stroke-linejoin="round">
                                            <path d="m5 12 4.5 4.5L19 7"></path>
                                        </svg>
                                    </span>
                                    <span>
                                        <strong>Live Saja</strong>
                                        <small>
                                            Cek HTTP 200 OK, konten utuh, dan anti-redirect untuk website
                                            profil/WordPress.
                                        </small>
                                    </span>
                                </label>

                                <label class="radio-card" :class="checkCategory === 'live_and_system' ? 'is-checked' : ''">
                                    <input
                                        type="radio"
                                        name="check_category"
                                        value="live_and_system"
                                        x-model="checkCategory"
                                    />
                                    <span class="radio-mark" aria-hidden="true">
                                        <svg x-show="checkCategory === 'live_and_system'" width="10" height="10" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.6" stroke-linecap="round" stroke-linejoin="round">
                                            <path d="m5 12 4.5 4.5L19 7"></path>
                                        </svg>
                                    </span>
                                    <span>
                                        <strong>Live + Fungsi Sistem</strong>
                                        <small>
                                            Cek live, anti-redirect, serta simulasi login/register ke backend
                                            dan database.
                                        </small>
                                    </span>
                                </label>

                                <label class="radio-card" :class="checkCategory === 'live_and_indexing' ? 'is-checked' : ''">
                                    <input
                                        type="radio"
                                        name="check_category"
                                        value="live_and_indexing"
                                        x-model="checkCategory"
                                    />
                                    <span class="radio-mark" aria-hidden="true">
                                        <svg x-show="checkCategory === 'live_and_indexing'" width="10" height="10" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.6" stroke-linecap="round" stroke-linejoin="round">
                                            <path d="m5 12 4.5 4.5L19 7"></path>
                                        </svg>
                                    </span>
                                    <span>
                                        <strong>Live + Indexing</strong>
                                        <small>
                                            Cek live, anti-redirect, serta memastikan website dapat diindeks
                                            mesin pencari (meta robots, X-Robots-Tag, &amp; robots.txt).
                                        </small>
                                    </span>
                                </label>
                            </div>
                        </fieldset>

                        <section
                            class="recessed-system"
                            x-show="checkCategory === 'live_and_system'"
                            x-transition.opacity.duration.150ms
                            x-cloak
                        >
                            <h3>
                                <svg aria-hidden="true" class="icon" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.85" stroke-linecap="round" stroke-linejoin="round">
                                    <polyline points="16 18 22 12 16 6"></polyline>
                                    <polyline points="8 6 2 12 8 18"></polyline>
                                </svg>
                                Konfigurasi Uji Fungsi Sistem &amp; Akun Simulasi Login (Akun Dummy)
                            </h3>

                            <label class="field">
                                <span>URL Endpoint Login / Register</span>
                                <input
                                    type="text"
                                    inputmode="url"
                                    name="login_endpoint_url"
                                    class="mono"
                                    :required="checkCategory === 'live_and_system'"
                                    :disabled="checkCategory !== 'live_and_system'"
                                    placeholder="https://domain-target.co.id/api/v1/auth/login"
                                    x-model="loginEndpointUrl"
                                    @blur="if (loginEndpointUrl && !/^https?:\/\//i.test(loginEndpointUrl.trim())) loginEndpointUrl = 'https://' + loginEndpointUrl.trim()"
                                />
                            </label>

                            <div class="form-grid credentials-grid">
                                <label class="field">
                                    <span>Email / Username Dummy</span>
                                    <input
                                        type="text"
                                        name="dummy_email"
                                        class="mono"
                                        autocomplete="off"
                                        :required="checkCategory === 'live_and_system'"
                                        :disabled="checkCategory !== 'live_and_system'"
                                        placeholder="monitor.dummy@ardatamedia.co.id"
                                        x-model="dummyEmail"
                                    />
                                </label>

                                <div class="field">
                                    <label for="dummy-password">Password Dummy</label>
                                    <div class="input-actions">
                                        <input
                                            id="dummy-password"
                                            name="dummy_password"
                                            class="mono"
                                            :type="showPassword ? 'text' : 'password'"
                                            autocomplete="new-password"
                                            :required="checkCategory === 'live_and_system' && (!isEdit || !hasDummyPassword)"
                                            :disabled="checkCategory !== 'live_and_system'"
                                            :placeholder="(isEdit && hasDummyPassword) ? '•••••••• (Tersimpan)' : '••••••••••••'"
                                            x-model="dummyPassword"
                                        />
                                        <button
                                            type="button"
                                            class="icon-button"
                                            aria-label="Tampilkan kata sandi"
                                            title="Tampilkan kata sandi"
                                            @click="showPassword = !showPassword"
                                        >
                                            <svg x-show="!showPassword" aria-hidden="true" class="icon" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round">
                                                <path d="M2.5 12s3.4-6 9.5-6 9.5 6 9.5 6-3.4 6-9.5 6-9.5-6-9.5-6Z"></path>
                                                <circle cx="12" cy="12" r="2.5"></circle>
                                            </svg>
                                            <svg x-show="showPassword" x-cloak aria-hidden="true" class="icon" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round">
                                                <path d="M17.94 17.94A10.07 10.07 0 0 1 12 20c-6.1 0-9.5-8-9.5-8a18.45 18.45 0 0 1 5.06-5.94M9.9 4.24A9.12 9.12 0 0 1 12 4c6.1 0 9.5 8 9.5 8a18.5 18.5 0 0 1-2.16 3.19m-6.72-1.07a3 3 0 1 1-4.24-4.24"></path>
                                                <line x1="1" y1="1" x2="23" y2="23"></line>
                                            </svg>
                                        </button>
                                    </div>
                                </div>
                            </div>
                        </section>

                        <section
                            class="recessed-system"
                            x-show="checkCategory === 'live_and_indexing'"
                            x-transition.opacity.duration.150ms
                            x-cloak
                        >
                            <h3>
                                <svg aria-hidden="true" class="icon" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.85" stroke-linecap="round" stroke-linejoin="round">
                                    <circle cx="11" cy="11" r="7"></circle>
                                    <path d="m20 20-3.5-3.5"></path>
                                    <path d="M8.5 11.2 10.2 13l3.3-3.6"></path>
                                </svg>
                                Pengaturan Audit SEO &amp; Live Indexing
                            </h3>

                            <div class="seo-modal-intro">
                                <span class="badge tone-ok" style="font-size: 10px;">Otomatis Aktif</span>
                                <span>Deteksi Sitemap XML otomatis (mendukung &gt; 1 sitemap) • HTTP &amp; Redirect • Meta Noindex • Canonical • Robots.txt &amp; AI Crawlers • <code>llms.txt</code></span>
                            </div>

                            <label class="seo-cwv-toggle">
                                <span>
                                    <strong>Pantau Core Web Vitals (PageSpeed Mobile &amp; Desktop)</strong>
                                    <small>Ukur skor Performance, LCP, INP, CLS &amp; TTFB harian via Google PageSpeed API v5.</small>
                                </span>
                                <input type="hidden" name="monitor_cwv" value="0" :disabled="checkCategory !== 'live_and_indexing'" />
                                <input
                                    type="checkbox"
                                    name="monitor_cwv"
                                    value="1"
                                    :disabled="checkCategory !== 'live_and_indexing'"
                                    x-model="monitorCwv"
                                />
                            </label>

                            <button
                                type="button"
                                class="seo-accordion-btn"
                                @click="showGscAdvanced = !showGscAdvanced"
                                :aria-expanded="showGscAdvanced ? 'true' : 'false'"
                            >
                                <span>
                                    <span x-text="hasGscCredentials ? '✓ Google Search Console Terhubung' : '+ Hubungkan Google Search Console (Opsional)'"></span>
                                </span>
                                <span x-text="showGscAdvanced ? 'Tutup ▲' : 'Atur ▼'" style="font-size: 10.5px;"></span>
                            </button>

                            <div class="seo-accordion-body" x-show="showGscAdvanced" x-cloak>
                                <small style="color: var(--muted); font-size: 11px; line-height: 1.45;">
                                    Kunci Service Account Google (.json) otomatis memakai pengaturan global (<a href="{{ route('gsc-settings.index') }}" class="text-link">ubah di Integrasi GSC</a>). Pastikan email Service Account sudah menjadi <strong>Owner</strong> di properti GSC berikut.
                                </small>

                                <div class="form-grid">
                                    <label class="field">
                                        <span>Properti GSC (Site URL)</span>
                                        <input
                                            type="text"
                                            name="gsc_site_url"
                                            class="mono"
                                            :disabled="checkCategory !== 'live_and_indexing'"
                                            placeholder="sc-domain:domainanda.com"
                                            x-model="gscSiteUrl"
                                        />
                                    </label>

                                    <label class="field">
                                        <span>Metode Cek Index</span>
                                        <span class="select-wrap" style="width: 100%;">
                                            <select
                                                name="preferred_method"
                                                :disabled="checkCategory !== 'live_and_indexing'"
                                                x-model="preferredMethod"
                                            >
                                                <option value="auto">Otomatis (Audit Teknis + GSC API)</option>
                                                <option value="gsc_api">Hanya GSC Resmi</option>
                                            </select>
                                        </span>
                                    </label>
                                </div>
                            </div>

                            <div style="display: flex; flex-wrap: wrap; gap: 6px; align-items: center; font-size: 11px; color: var(--muted);">
                                <span class="badge tone-ok">
                                    Audit Teknis + GSC API
                                </span>
                                <span class="badge {{ !empty($serpConfig['pagespeed_configured']) ? 'tone-ok' : 'tone-neutral' }}">
                                    PageSpeed API: {{ !empty($serpConfig['pagespeed_configured']) ? 'Siap' : 'Isi PAGESPEED_API_KEY' }}
                                </span>
                            </div>
                        </section>

                        <fieldset>
                            <legend>Interval Pengecekan Otomatis</legend>
                            <div class="segmented interval-options">
                                <label :class="Number(interval) === 5 ? 'is-active' : ''">
                                    <input type="radio" name="check_interval_minutes" value="5" x-model.number="interval" />
                                    <span>5 Menit</span>
                                </label>
                                <label :class="Number(interval) === 15 ? 'is-active' : ''">
                                    <input type="radio" name="check_interval_minutes" value="15" x-model.number="interval" />
                                    <span>15 Menit</span>
                                </label>
                                <label :class="Number(interval) === 60 ? 'is-active' : ''">
                                    <input type="radio" name="check_interval_minutes" value="60" x-model.number="interval" />
                                    <span>1 Jam</span>
                                </label>
                            </div>
                        </fieldset>
                    </div>

                    <footer class="modal-footer">
                        <button
                            type="button"
                            class="button button-ghost"
                            :disabled="isSubmitting"
                            @click="closeModal()"
                        >
                            Batal
                        </button>
                        <button
                            type="submit"
                            class="button button-primary"
                            :disabled="isSubmitting"
                            :aria-busy="isSubmitting ? 'true' : 'false'"
                        >
                            <svg aria-hidden="true" class="icon" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round">
                                <path d="m5 12 4.5 4.5L19 7"></path>
                            </svg>
                            <span x-text="isSubmitting ? 'Menyimpan...' : 'Simpan Target'">Simpan Target</span>
                        </button>
                    </footer>
                </form>
            </div>
        </div>

        {{-- Modal Konfirmasi Hapus Website --}}
        <div
            class="modal-backdrop"
            x-show="deleteTarget !== null"
            x-cloak
            x-transition.opacity.duration.150ms
            @click.self="closeDelete()"
        >
            <div role="dialog" aria-modal="true" class="modal modal-compact">
                <form
                    method="POST"
                    :action="'{{ url('/websites') }}/' + (deleteTarget?.id || '')"
                    @submit="isDeleting = true"
                >
                    @csrf
                    @method('DELETE')
                    <header class="modal-header">
                        <span class="feature-icon tone-danger">
                            <svg aria-hidden="true" class="icon" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round">
                                <path d="M10.5 4.9 3.2 17.6A1.6 1.6 0 0 0 4.6 20h14.8a1.6 1.6 0 0 0 1.4-2.4L13.5 4.9a1.7 1.7 0 0 0-3 0Z"></path>
                                <path d="M12 9v4m0 3.5h.01"></path>
                            </svg>
                        </span>
                        <div>
                            <h2>Hapus Target Website</h2>
                            <p>Tindakan ini tidak dapat dibatalkan setelah dikonfirmasi.</p>
                        </div>
                        <button
                            type="button"
                            class="icon-button"
                            aria-label="Tutup"
                            title="Tutup"
                            :disabled="isDeleting"
                            @click="closeDelete()"
                        >
                            <svg aria-hidden="true" class="icon" width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round">
                                <path d="m6 6 12 12M18 6 6 18"></path>
                            </svg>
                        </button>
                    </header>

                    <div class="modal-body">
                        <p style="color: var(--body); font-size: 12.5px; line-height: 1.55;">
                            Apakah Anda yakin ingin menghapus target pemantauan
                            <strong x-text="'&quot;' + (deleteTarget?.name || '') + '&quot;'"></strong>
                            (<span class="mono" x-text="deleteTarget?.url || ''"></span>) dari daftar monitoring?
                        </p>
                    </div>

                    <footer class="modal-footer">
                        <button
                            type="button"
                            class="button button-ghost"
                            :disabled="isDeleting"
                            @click="closeDelete()"
                        >
                            Batal
                        </button>
                        <button
                            type="submit"
                            class="button button-danger"
                            :disabled="isDeleting"
                        >
                            <svg aria-hidden="true" class="icon" width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.85" stroke-linecap="round" stroke-linejoin="round">
                                <path d="M3 6h18m-2 0v14a2 2 0 0 1-2 2H7a2 2 0 0 1-2-2V6m3 0V4a2 2 0 0 1 2-2h4a2 2 0 0 1 2 2v2m-6 5v6m4-6v6"></path>
                            </svg>
                            <span x-text="isDeleting ? 'Menghapus...' : 'Hapus Website'">Hapus Website</span>
                        </button>
                    </footer>
                </form>
            </div>
        </div>

        {{-- Floating indicator saat cek index URL berjalan di belakang layar (popup ditutup) --}}
        <div
            x-show="urlPopupBatchChecking && urlPopupWebsite === null"
            x-cloak
            style="position: fixed; bottom: 20px; left: 24px; z-index: 60; display: flex; align-items: center; gap: 10px; padding: 10px 14px; border-radius: 12px; background: #ffffff; border: 1px solid #cce7e3; box-shadow: 0 10px 28px rgba(15, 23, 42, 0.14); font-size: 12.5px;"
        >
            <svg aria-hidden="true" class="icon spin-icon" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="var(--accent)" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                <path d="M19.5 10A7.7 7.7 0 0 0 6 6.5L4 9m0 0V4m0 5h5m-4.5 5A7.7 7.7 0 0 0 18 17.5l2-2.5m0 0v5m0-5h-5"></path>
            </svg>
            <div>
                <strong style="display: block; color: var(--ink);" x-text="'Cek Index Berjalan: ' + (urlBatchWebsite?.name || '')"></strong>
                <span class="mono" style="font-size: 11px; color: var(--muted);" x-text="urlPopupBatchDone + ' / ' + urlPopupBatchTotal + ' URL'"></span>
            </div>
            <button
                type="button"
                class="button button-outline seo-btn-sm"
                @click="urlBatchWebsite && openUrlPopup(urlBatchWebsite)"
            >
                Buka
            </button>
            <button
                type="button"
                class="button button-outline seo-btn-sm"
                style="border-color: var(--danger); color: var(--danger);"
                @click="stopBatchCheckSeoUrls()"
            >
                Stop
            </button>
        </div>

        {{-- Modal Popup Daftar URL & Status Indexing (Lazy-load AJAX) --}}
        <div
            class="modal-backdrop"
            x-show="urlPopupWebsite !== null"
            x-cloak
            x-transition.opacity.duration.150ms
            @click.self="closeUrlPopup()"
        >
            <div role="dialog" aria-modal="true" class="modal modal-wide seo-url-modal">
                <header class="modal-header">
                    <span class="feature-icon tone-accent">
                        <svg aria-hidden="true" class="icon" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round">
                            <circle cx="11" cy="11" r="7"></circle>
                            <path d="m20 20-3.5-3.5"></path>
                            <path d="M8.5 11.2 10.2 13l3.3-3.6"></path>
                        </svg>
                    </span>
                    <div>
                        <h2 x-text="'Daftar URL &amp; Status Indexing — ' + (urlPopupWebsite?.name || '')">Daftar URL &amp; Status Indexing</h2>
                        <p class="mono" style="font-size: 11px;" x-text="urlPopupWebsite?.url || ''"></p>
                    </div>
                    <button
                        type="button"
                        class="icon-button"
                        aria-label="Tutup popup URL"
                        title="Tutup"
                        @click="closeUrlPopup()"
                    >
                        <svg aria-hidden="true" class="icon" width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round">
                            <path d="m6 6 12 12M18 6 6 18"></path>
                        </svg>
                    </button>
                </header>

                <div class="modal-body seo-url-modal-body">
                    <div class="seo-url-summary-strip">
                        <button type="button" class="seo-sum-pill" :class="urlPopupFilterStatus === '' ? 'is-active' : ''" @click="setUrlPopupStatus('')">
                            Total Artikel/URL <strong class="mono" x-text="urlPopupSummary.total">0</strong>
                        </button>
                        <button type="button" class="seo-sum-pill tone-ok" :class="urlPopupFilterStatus === 'indexed' ? 'is-active' : ''" @click="setUrlPopupStatus('indexed')">
                            Terindeks GSC <strong class="mono" x-text="urlPopupSummary.indexed">0</strong>
                        </button>
                        <button type="button" class="seo-sum-pill tone-ok" :class="urlPopupFilterStatus === 'newly_indexed' ? 'is-active' : ''" @click="setUrlPopupStatus('newly_indexed')" title="URL yang sebelumnya belum terindeks dan kini sudah terindeks Google">
                            Baru Terindeks <strong class="mono" x-text="urlPopupSummary.newly_indexed || 0">0</strong>
                        </button>
                        <button type="button" class="seo-sum-pill tone-ok" :class="urlPopupFilterStatus === 'indexable' ? 'is-active' : ''" @click="setUrlPopupStatus('indexable')">
                            Indexable OK <strong class="mono" x-text="urlPopupSummary.indexable">0</strong>
                        </button>
                        <button type="button" class="seo-sum-pill tone-warn" :class="urlPopupFilterStatus === 'not_indexed_yet' ? 'is-active' : ''" @click="setUrlPopupStatus('not_indexed_yet')">
                            Belum Terindeks <strong class="mono" x-text="urlPopupSummary.not_indexed_yet">0</strong>
                        </button>
                        <button type="button" class="seo-sum-pill tone-danger" :class="urlPopupFilterStatus === 'blocked_technical' ? 'is-active' : ''" @click="setUrlPopupStatus('blocked_technical')">
                            Diblokir / Pribadi <strong class="mono" x-text="urlPopupSummary.blocked_technical">0</strong>
                        </button>
                        <button type="button" class="seo-sum-pill tone-danger" :class="urlPopupFilterStatus === 'deindexed' ? 'is-active' : ''" @click="setUrlPopupStatus('deindexed')">
                            De-indexed <strong class="mono" x-text="urlPopupSummary.deindexed">0</strong>
                        </button>
                        <button type="button" class="seo-sum-pill" :class="urlPopupFilterStatus === 'pending' ? 'is-active' : ''" @click="setUrlPopupStatus('pending')">
                            Menunggu Cek <strong class="mono" x-text="urlPopupSummary.pending">0</strong>
                        </button>
                    </div>

                    <div class="seo-url-toolbar">
                        <label class="search seo-url-search">
                            <svg aria-hidden="true" class="icon" width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round">
                                <circle cx="10.5" cy="10.5" r="5.8"></circle>
                                <path d="m15 15 4.5 4.5"></path>
                            </svg>
                            <input
                                type="search"
                                x-model="urlPopupSearch"
                                @search="fetchUrlPopupList(true)"
                                @keydown.enter.prevent="fetchUrlPopupList(true)"
                                placeholder="Cari path URL (misal: /layanan, /artikel)..."
                                aria-label="Cari path URL"
                            />
                        </label>

                        <span class="select-wrap">
                            <select
                                x-model="urlPopupFilterStatus"
                                @change="fetchUrlPopupList()"
                                aria-label="Filter status indexing URL"
                            >
                                <option value="">Semua Status</option>
                                <option value="indexed">Terindeks GSC</option>
                                <option value="newly_indexed">Baru Terindeks (Tadinya Belum)</option>
                                <option value="indexable">Indexable (Teknis OK)</option>
                                <option value="not_indexed_yet">Belum Terindeks</option>
                                <option value="blocked_technical">Diblokir Teknis / Web Pribadi</option>
                                <option value="deindexed">De-indexed</option>
                                <option value="pending">Menunggu Cek</option>
                            </select>
                            <svg aria-hidden="true" class="icon" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round">
                                <path d="m6.5 9 5.5 5.5L17.5 9"></path>
                            </svg>
                        </span>

                        <label
                            style="display: inline-flex; align-items: center; gap: 6px; padding: 0 10px; height: 36px; border: 1px solid var(--line); border-radius: 10px; background: #ffffff; font-size: 12px; color: var(--muted);"
                            title="Atur nomor urut awal di sebelah kiri Path / URL agar sesuai dengan baris Google Sheets"
                        >
                            <span>Mulai No.</span>
                            <input
                                type="number"
                                min="1"
                                step="1"
                                x-model.number="urlPopupStartNumber"
                                aria-label="Mulai nomor urut URL"
                                class="mono"
                                style="width: 56px; border: 0; outline: 0; padding: 0; font-size: 12.5px; font-weight: 600; color: var(--ink); background: transparent;"
                            />
                        </label>

                        @if(!auth()->check() || auth()->user()->isAdmin())
                            <button
                                type="button"
                                class="button button-outline"
                                x-show="!isCurrentPopupBatchChecking"
                                :disabled="urlPopupDiscovering || urlPopupLoading || Number(urlPopupSummary.total || 0) === 0"
                                @click="requestBatchCheckSeoUrls(Number(urlPopupSummary.pending || 0) === 0)"
                            >
                                <svg aria-hidden="true" class="icon" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.85" stroke-linecap="round" stroke-linejoin="round">
                                    <path d="m9 12 2 2 4-4"></path>
                                    <circle cx="12" cy="12" r="9"></circle>
                                </svg>
                                <span x-text="Number(urlPopupSummary.pending || 0) > 0
                                    ? ('Lanjutkan Cek (' + urlPopupSummary.pending + ' tersisa)')
                                    : ('Cek Ulang Semua (' + Number(urlPopupSummary.total || 0) + ')')">Cek Index</span>
                            </button>

                            <button
                                type="button"
                                class="button button-outline"
                                x-show="!isCurrentPopupBatchChecking && Number(urlPopupSummary.pending || 0) > 0 && Number(urlPopupSummary.total || 0) > Number(urlPopupSummary.pending || 0)"
                                x-cloak
                                :disabled="urlPopupDiscovering || urlPopupLoading"
                                @click="requestBatchCheckSeoUrls(true)"
                                title="Reset dan cek ulang seluruh URL dari awal (No. 1)"
                                style="font-size: 12px;"
                            >
                                <span>Reset &amp; Cek dari Awal</span>
                            </button>

                            <button
                                type="button"
                                class="button button-outline"
                                x-show="isCurrentPopupBatchChecking"
                                x-cloak
                                style="border-color: var(--danger); color: var(--danger);"
                                @click="stopBatchCheckSeoUrls()"
                            >
                                <svg aria-hidden="true" class="icon spin-icon" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.85" stroke-linecap="round" stroke-linejoin="round">
                                    <path d="M19.5 10A7.7 7.7 0 0 0 6 6.5L4 9m0 0V4m0 5h5m-4.5 5A7.7 7.7 0 0 0 18 17.5l2-2.5m0 0v5m0-5h-5"></path>
                                </svg>
                                <span x-text="'Cek (' + urlPopupBatchDone + '/' + urlPopupBatchTotal + ') • Stop'"></span>
                            </button>

                            <button
                                type="button"
                                class="button button-primary"
                                :disabled="urlPopupDiscovering || urlPopupLoading || isCurrentPopupBatchChecking"
                                @click="discoverPopupUrls()"
                                title="Reload sitemap tersimpan & cek apakah ada ketambahan URL baru"
                            >
                                <svg aria-hidden="true" class="icon" :class="urlPopupDiscovering ? 'spin-icon' : ''" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.85" stroke-linecap="round" stroke-linejoin="round">
                                    <path d="M19.5 10A7.7 7.7 0 0 0 6 6.5L4 9m0 0V4m0 5h5m-4.5 5A7.7 7.7 0 0 0 18 17.5l2-2.5m0 0v5m0-5h-5"></path>
                                </svg>
                                <span x-text="urlPopupDiscovering ? 'Mengecek URL baru...' : 'Reload & Cek URL Baru'">Reload &amp; Cek URL Baru</span>
                            </button>

                            <button
                                type="button"
                                class="button button-outline"
                                @click="urlPopupShowImport = !urlPopupShowImport"
                                title="Import daftar URL manual atau paste isi XML post-sitemap bila server terblokir Cloudflare/403"
                            >
                                <svg aria-hidden="true" class="icon" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.85" stroke-linecap="round" stroke-linejoin="round">
                                    <path d="M12 3v12"></path>
                                    <path d="m8 11 4 4 4-4"></path>
                                    <path d="M8 5H4a2 2 0 0 0-2 2v10a2 2 0 0 0 2 2h16a2 2 0 0 0 2-2V7a2 2 0 0 0-2-2h-4"></path>
                                </svg>
                                <span>Import XML / URL</span>
                            </button>
                        @endif

                        @if(!auth()->check() || auth()->user()->isAdmin())
                            <button
                                type="button"
                                class="button button-outline"
                                x-show="!isCurrentPopupBatchChecking && Number(urlPopupSummary.not_indexed_yet || 0) > 0"
                                x-cloak
                                :disabled="urlPopupDiscovering || urlPopupLoading"
                                @click="requestBatchCheckSeoUrls(false, 'not_indexed_yet')"
                                title="Cek ulang hanya URL yang berstatus Belum Terindeks (hemat kuota GSC)"
                            >
                                <svg aria-hidden="true" class="icon" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.85" stroke-linecap="round" stroke-linejoin="round">
                                    <path d="M19.5 10A7.7 7.7 0 0 0 6 6.5L4 9m0 0V4m0 5h5m-4.5 5A7.7 7.7 0 0 0 18 17.5l2-2.5m0 0v5m0-5h-5"></path>
                                </svg>
                                <span x-text="'Cek Belum Terindeks (' + Number(urlPopupSummary.not_indexed_yet || 0) + ')'">Cek Belum Terindeks</span>
                            </button>
                        @endif

                        <button
                            type="button"
                            class="button button-outline"
                            x-show="Number(urlPopupSummary.newly_indexed || 0) > 0"
                            x-cloak
                            :disabled="urlPopupLoading"
                            @click="copyNewlyIndexedUrls()"
                            title="Salin semua URL yang baru berubah menjadi Terindeks untuk update laporan"
                        >
                            <svg aria-hidden="true" class="icon" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.85" stroke-linecap="round" stroke-linejoin="round">
                                <rect width="14" height="14" x="8" y="8" rx="2" ry="2"></rect>
                                <path d="M4 16c-1.1 0-2-.9-2-2V4c0-1.1.9-2 2-2h10c1.1 0 2 .9 2 2"></path>
                            </svg>
                            <span x-text="'Copy Baru Terindeks (' + Number(urlPopupSummary.newly_indexed || 0) + ')'">Copy Baru Terindeks</span>
                        </button>

                        <button
                            type="button"
                            class="button button-outline"
                            x-show="Number(urlPopupSummary.not_indexed_yet || 0) > 0"
                            x-cloak
                            :disabled="urlPopupLoading"
                            @click="copyNotIndexedUrls()"
                            title="Salin semua URL yang berstatus Belum Terindeks ke clipboard"
                        >
                            <svg aria-hidden="true" class="icon" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.85" stroke-linecap="round" stroke-linejoin="round">
                                <rect width="14" height="14" x="8" y="8" rx="2" ry="2"></rect>
                                <path d="M4 16c-1.1 0-2-.9-2-2V4c0-1.1.9-2 2-2h10c1.1 0 2 .9 2 2"></path>
                            </svg>
                            <span x-text="'Copy Belum Terindeks (' + Number(urlPopupSummary.not_indexed_yet || 0) + ')'">Copy Belum Terindeks</span>
                        </button>
                    </div>

                    <div
                        x-show="urlPopupDiscoverError"
                        x-cloak
                        style="padding: 9px 12px; border-radius: 8px; background: #fff5f5; border: 1px solid #fecaca; color: #b91c1c; font-size: 12px; line-height: 1.5;"
                        x-text="urlPopupDiscoverError"
                    ></div>

                    <div
                        x-show="urlPopupShowImport"
                        x-cloak
                        style="padding: 12px; border-radius: 10px; background: #f8fafc; border: 1px solid var(--border); display: flex; flex-direction: column; gap: 8px;"
                    >
                        <div style="display: flex; align-items: center; justify-content: space-between; gap: 8px; flex-wrap: wrap;">
                            <div style="font-size: 12px; color: var(--ink); font-weight: 600;">
                                Import Manual dari Sitemap XML atau Daftar URL (berguna saat Cloudflare / HTTP 403 memblokir auto-scan):
                            </div>
                            <template x-if="urlPopupWebsite?.url">
                                <a
                                    :href="urlPopupWebsite.url.replace(/\/+$/, '') + '/post-sitemap.xml'"
                                    target="_blank"
                                    rel="noopener noreferrer"
                                    class="button button-outline"
                                    style="font-size: 11px; padding: 4px 10px;"
                                >
                                    Buka /post-sitemap.xml ↗
                                </a>
                            </template>
                        </div>
                        <textarea
                            x-model="urlPopupImportText"
                            rows="4"
                            placeholder="Paste isi XML post-sitemap.xml (Ctrl+A lalu Ctrl+C dari browser) atau daftar URL per baris..."
                            class="mono"
                            style="width: 100%; font-size: 11.5px; padding: 8px 10px; border-radius: 8px; border: 1px solid var(--border); background: #fff; resize: vertical;"
                        ></textarea>
                        <div style="display: flex; align-items: center; justify-content: flex-end; gap: 8px;">
                            <button
                                type="button"
                                class="button button-outline"
                                style="font-size: 12px;"
                                @click="urlPopupShowImport = false"
                            >
                                Tutup
                            </button>
                            <button
                                type="button"
                                class="button button-primary"
                                style="font-size: 12px;"
                                :disabled="urlPopupImporting || !urlPopupImportText.trim()"
                                @click="importPopupUrls()"
                            >
                                <span x-text="urlPopupImporting ? 'Mengimpor...' : 'Import Sekarang'">Import Sekarang</span>
                            </button>
                        </div>
                    </div>

                    <div
                        x-show="urlPopupSitemaps.length > 0"
                        x-cloak
                        style="display: flex; align-items: center; gap: 6px; flex-wrap: wrap; padding: 6px 10px; border-radius: 8px; background: #f3faf9; border: 1px solid #d9ece9; font-size: 11px; color: var(--muted);"
                    >
                        <strong style="color: var(--ink);" x-text="urlPopupSitemaps.length + ' Sitemap Tersimpan:'"></strong>
                        <template x-for="sm in urlPopupSitemaps" :key="sm">
                            <span class="badge tone-neutral mono" style="font-size: 10.5px;" x-text="sm"></span>
                        </template>
                    </div>

                    <div class="seo-url-table-wrap">
                        <template x-if="urlPopupLoading && urlPopupItems.length === 0">
                            <div class="seo-url-empty">
                                <p>Memuat daftar URL &amp; status indexing...</p>
                            </div>
                        </template>

                        <template x-if="!urlPopupLoading && !urlPopupDiscovering && filteredUrlPopupItems.length === 0">
                            <div class="seo-url-empty">
                                <strong>Belum ada URL pada filter ini</strong>
                                <p x-text="urlPopupSearch.trim() ? 'Tidak ada URL yang cocok dengan kata kunci pencarian tersebut.' : 'Klik tombol Reload & Cek URL Baru di atas untuk mengekstrak URL dari sitemap website.'"></p>
                            </div>
                        </template>

                        <template x-if="filteredUrlPopupItems.length > 0">
                            <table class="seo-url-table">
                                <thead>
                                    <tr>
                                        <th style="width: 56px; text-align: center;">No</th>
                                        <th>Path / URL</th>
                                        <th>Status Indexing</th>
                                        <th>Terakhir Cek</th>
                                        <th style="width: 112px; text-align: right;">Aksi</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <template x-for="(item, idx) in filteredUrlPopupItems" :key="item.id">
                                        <tr>
                                            <td class="mono" style="text-align: center; font-size: 12px; font-weight: 600; color: var(--muted); white-space: nowrap;" x-text="normalizedUrlStartNumber + idx"></td>
                                            <td>
                                                <button
                                                    type="button"
                                                    class="seo-url-path mono"
                                                    style="background: none; border: 0; padding: 0; text-align: left; cursor: pointer;"
                                                    :title="'Klik untuk copy: ' + item.url"
                                                    @click="copySingleSeoUrl(item)"
                                                    x-text="item.path"
                                                ></button>
                                                <div class="seo-url-meta">
                                                    <span class="badge tone-neutral" x-text="item.source_label"></span>
                                                    <span class="mono" x-show="item.http_status" x-text="'HTTP ' + item.http_status"></span>
                                                </div>
                                            </td>
                                            <td>
                                                <span class="badge" :class="item.status_tone">
                                                    <span class="status-dot"></span>
                                                    <span x-text="item.status_label"></span>
                                                </span>
                                                <span class="badge tone-ok" x-show="item.is_newly_indexed" style="margin-left: 4px; font-size: 10px;">Baru Terindeks</span>
                                                <span class="cell-sub" x-show="item.detail_hint" x-text="item.detail_hint"></span>
                                            </td>
                                            <td class="mono" style="font-size: 11px; white-space: nowrap;" x-text="item.formatted_last_checked"></td>
                                            <td style="text-align: right;">
                                                <button
                                                    type="button"
                                                    class="button button-outline seo-btn-sm"
                                                    :disabled="checkingSeoUrlId === item.id || urlPopupDiscovering"
                                                    @click="checkSingleSeoUrl(item)"
                                                >
                                                    <span x-text="checkingSeoUrlId === item.id ? 'Mengecek...' : 'Cek Index'">Cek Index</span>
                                                </button>
                                            </td>
                                        </tr>
                                    </template>
                                </tbody>
                            </table>
                        </template>
                    </div>
                </div>
            </div>
        </div>

        {{-- Modal Popup Konfirmasi Reset & Cek Ulang dari Awal --}}
        <div
            x-show="confirmResetBatchModal"
            x-cloak
            x-transition.opacity.duration.150ms
            role="alertdialog"
            aria-modal="true"
            aria-labelledby="reset-batch-modal-title"
            @keydown.escape.window="if (confirmResetBatchModal) confirmResetBatchModal = false"
            style="position: fixed; inset: 0; z-index: 95; background: rgba(15, 23, 42, 0.55); backdrop-filter: blur(2px);"
        >
            <div
                @click.self="confirmResetBatchModal = false"
                style="width: 100%; height: 100%; display: flex; align-items: center; justify-content: center; padding: 16px;"
            >
                <div style="width: 100%; max-width: 440px; background: #ffffff; border-radius: 14px; border: 1px solid var(--line); box-shadow: 0 24px 60px rgba(15, 23, 42, 0.28); overflow: hidden;">
                    <header style="display: flex; align-items: flex-start; justify-content: space-between; gap: 12px; padding: 18px 20px 14px; border-bottom: 1px solid var(--line);">
                        <div>
                            <h2 id="reset-batch-modal-title" style="margin: 0; font-size: 16px; font-weight: 700; color: #9a3412;">Konfirmasi Reset Cek URL</h2>
                            <p style="margin: 4px 0 0; font-size: 12.5px; color: var(--ink-muted);">Ngulang pengecekan dari No. 1 (Awal)?</p>
                        </div>
                        <button
                            type="button"
                            class="icon-button"
                            aria-label="Tutup konfirmasi"
                            @click="confirmResetBatchModal = false"
                        >
                            <svg aria-hidden="true" class="icon" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round">
                                <path d="m6 6 12 12M18 6 6 18"></path>
                            </svg>
                        </button>
                    </header>

                    <div style="padding: 16px 20px;">
                        <p style="margin: 0; font-size: 13.5px; color: var(--ink-muted); line-height: 1.55;">
                            Semua <strong style="color: var(--ink);" x-text="Number(urlPopupSummary.total || 0)"></strong> URL akan dicek ulang dari awal (nomor 1). Progres pengecekan sebelumnya akan di-reset.
                        </p>
                    </div>

                    <footer style="display: flex; justify-content: flex-end; gap: 8px; padding: 12px 20px 16px; background: #f8fafc; border-top: 1px solid var(--line);">
                        <button
                            type="button"
                            class="button button-ghost"
                            @click="confirmResetBatchModal = false"
                        >
                            Batal
                        </button>
                        <button
                            type="button"
                            class="button button-primary"
                            @click="confirmResetAndStartBatch()"
                        >
                            Ya, Reset &amp; Mulai dari Awal
                        </button>
                    </footer>
                </div>
            </div>
        </div>

        {{-- Slide-Over Drawer Detail Debugging Teknis --}}
        <div
            class="debug-drawer-overlay"
            :class="debugLog?.seo_detail ? 'seo-drawer-wide' : ''"
            x-show="debugLog !== null"
            x-cloak
            x-transition.opacity.duration.150ms
            @click.self="closeDebug()"
        >
            @include('partials.debug-drawer', ['logVar' => 'debugLog', 'closeCall' => 'closeDebug()'])
        </div>
    </div>
@endsection
