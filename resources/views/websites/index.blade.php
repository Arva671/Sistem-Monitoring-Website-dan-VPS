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
        ],
    ];
@endphp

@section('content')
    <div
        x-data="websitePage(@js($alpineConfig))"
        @keydown.escape.window="closeModal(); closeDelete(); closeDebug();"
        style="display: contents;"
    >
        <header class="page-header">
            <div>
                <h1>Manajemen Website</h1>
                <p>Kelola target monitoring website dan pengecekan fungsi sistem secara dinamis</p>
            </div>
            <div class="header-actions" x-data="{ checkingAll: false }">
                <x-auto-refresh-toggle />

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
            </form>

            <div class="panel table-panel">
                <div class="table-scroll">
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
                            <tr>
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
                                    @else
                                        <span class="badge tone-neutral">Auto-Detect</span>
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
                                        @if($website['login_status'] === 'success')
                                            <span class="badge tone-ok">
                                                <span class="status-dot"></span>
                                                Indexable
                                            </span>
                                        @elseif($website['login_status'] === 'failed')
                                            @php
                                                $metaStr = strtolower((string) ($website['meta_robots'] ?? ''));
                                                $hasMetaNoindex = str_contains($metaStr, 'noindex') || preg_match('/\bnone\b/', $metaStr) === 1;
                                                $robotsBlocked = ($website['robots_txt_allowed'] ?? true) === false;
                                                $indexFailLabel = match (true) {
                                                    $hasMetaNoindex && $robotsBlocked => 'Noindex & Disallow: /',
                                                    $robotsBlocked => 'Robots Disallow: /',
                                                    $hasMetaNoindex => 'Meta Noindex',
                                                    ($website['google_index_status'] ?? null) === 'deindexed' => 'De-Index Google',
                                                    default => 'Indexing Diblokir',
                                                };
                                            @endphp
                                            <span class="badge tone-danger">
                                                <span class="status-dot"></span>
                                                {{ $indexFailLabel }}
                                            </span>
                                        @else
                                            <span class="badge tone-neutral">
                                                <span class="status-dot"></span>
                                                Menunggu
                                            </span>
                                        @endif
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
                                    <div class="table-actions" x-data="{ checkingRow: false }">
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

                                        <button
                                            type="button"
                                            class="icon-button"
                                            title="Detail Debug"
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

                <div class="table-footer">
                    <span>Menampilkan {{ count($websites) }} target</span>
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
                <form method="POST" :action="formAction" @submit="isSubmitting = true">
                    @csrf
                    <input type="hidden" name="_edit_website_id" :value="isEdit ? editId : ''" />
                    <input type="hidden" name="_has_dummy_password" :value="hasDummyPassword ? 1 : 0" />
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
                                type="url"
                                name="url"
                                class="mono"
                                required
                                placeholder="https://domain-target.co.id"
                                x-model="url"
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
                                    type="url"
                                    name="login_endpoint_url"
                                    class="mono"
                                    :required="checkCategory === 'live_and_system'"
                                    :disabled="checkCategory !== 'live_and_system'"
                                    placeholder="https://domain-target.co.id/api/v1/auth/login"
                                    x-model="loginEndpointUrl"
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

        {{-- Slide-Over Drawer Detail Debugging Teknis --}}
        <div
            class="debug-drawer-overlay"
            x-show="debugLog !== null"
            x-cloak
            x-transition.opacity.duration.150ms
            @click.self="closeDebug()"
        >
            @include('partials.debug-drawer', ['logVar' => 'debugLog', 'closeCall' => 'closeDebug()'])
        </div>
    </div>
@endsection
