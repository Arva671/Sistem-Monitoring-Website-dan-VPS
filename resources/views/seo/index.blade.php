@extends('layouts.app')

@section('title', 'Live Indexing SEO')

@php
    $seoConfig = [
        'properties' => $properties,
        'selectedPropertyId' => $filters['property'] !== 'all' ? (int) $filters['property'] : ($properties[0]['id'] ?? ''),
        'serpConfigured' => $serpConfig['configured'],
        'reopenPropertyModal' => $errors->has('name') || $errors->has('base_url') || $errors->has('gsc_site_url') || $errors->has('sitemap_url') || $errors->has('gsc_service_account_json'),
        'reopenUrlModal' => $errors->has('urls_text') || $errors->has('urls_file') || $errors->has('seo_property_id'),
    ];
@endphp

@section('content')
    <div
        x-data="seoPage(@js($seoConfig))"
        @keydown.escape.window="closeModals(); closeDetail();"
        style="display: contents;"
    >
        <header class="page-header">
            <div>
                <h1>Live Indexing &amp; Technical SEO</h1>
                <p>Audit teknis HTTP/robots/canonical &amp; verifikasi status indeks resmi Google Search Console atau SERP API</p>
            </div>
            <div class="header-actions" x-data="{ checkingAll: false }">
                <x-auto-refresh-toggle />

                <a
                    href="{{ route('seo.export', array_filter($filters)) }}"
                    class="button button-outline"
                >
                    <svg aria-hidden="true" class="icon" width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round">
                        <path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"></path>
                        <polyline points="7 10 12 15 17 10"></polyline>
                        <line x1="12" y1="15" x2="12" y2="3"></line>
                    </svg>
                    Ekspor Laporan CSV
                </a>

                @if(!auth()->check() || auth()->user()->isAdmin())
                    <button type="button" class="button button-outline" @click="openSerpModal = true">
                        <svg aria-hidden="true" class="icon" width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round">
                            <circle cx="11" cy="11" r="7"></circle>
                            <path d="m20 20-3.5-3.5"></path>
                        </svg>
                        Uji SERP API
                    </button>

                    @if(count($properties) > 0)
                        <button type="button" class="button button-outline" @click="openUrlModal = true">
                            <svg aria-hidden="true" class="icon" width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round">
                                <path d="M12 5v14M5 12h14"></path>
                            </svg>
                            Impor / Tambah URL
                        </button>

                        <form method="POST" action="{{ route('seo.check-all') }}" @submit="checkingAll = true">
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

                    <button type="button" class="button button-primary" @click="openCreateProperty()">
                        <svg aria-hidden="true" class="icon" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round">
                            <path d="M12 5v14M5 12h14"></path>
                        </svg>
                        Properti SEO
                    </button>
                @endif
            </div>
        </header>

        <div class="workspace-content seo-content">
            @if($errors->any())
                <div class="form-error">{{ $errors->first() }}</div>
            @endif

            {{-- 5 KPI Cards --}}
            <section class="kpi-grid-5" aria-label="Ringkasan Live Indexing SEO">
                <a href="{{ route('seo.index', ['property' => $filters['property'], 'status' => 'all']) }}" class="panel kpi-card kpi-card-link">
                    <span class="kpi-label">Total URL Dipantau</span>
                    <strong class="mono kpi-value">{{ $kpi['total'] }}</strong>
                    <small class="kpi-sub">{{ count($properties) }} properti domain aktif</small>
                </a>

                <a href="{{ route('seo.index', ['property' => $filters['property'], 'status' => 'indexed']) }}" class="panel kpi-card kpi-card-link tone-ok">
                    <span class="kpi-label">Terindeks</span>
                    <strong class="mono kpi-value" style="color: var(--ok);">{{ $kpi['indexed'] }}</strong>
                    <small class="kpi-sub">HTTP 200 • Terkonfirmasi indeks</small>
                </a>

                <a href="{{ route('seo.index', ['property' => $filters['property'], 'status' => 'not_indexed_yet']) }}" class="panel kpi-card kpi-card-link">
                    <span class="kpi-label">Belum Terindeks</span>
                    <strong class="mono kpi-value">{{ $kpi['not_indexed_yet'] }}</strong>
                    <small class="kpi-sub">Teknis valid, menunggu indeks Google</small>
                </a>

                <a href="{{ route('seo.index', ['property' => $filters['property'], 'status' => 'blocked_technical']) }}" class="panel kpi-card kpi-card-link tone-warn">
                    <span class="kpi-label">Diblokir Teknis</span>
                    <strong class="mono kpi-value" style="color: var(--gold);">{{ $kpi['blocked_technical'] }}</strong>
                    <small class="kpi-sub">Noindex, robots.txt, non-200, canonical</small>
                </a>

                <a href="{{ route('seo.index', ['property' => $filters['property'], 'status' => 'deindexed']) }}" class="panel kpi-card kpi-card-link tone-danger">
                    <span class="kpi-label">Baru De-indexed</span>
                    <strong class="mono kpi-value" style="color: var(--vermilion);">{{ $kpi['deindexed'] }}</strong>
                    <small class="kpi-sub">Hilang dari indeks • Alert Fonnte aktif</small>
                </a>
            </section>

            {{-- Konfigurasi Properti & Sumber Data Resmi --}}
            <section>
                <header class="section-header">
                    <div>
                        <h2>Properti Domain &amp; Koneksi Resmi</h2>
                        <p>
                            Gunakan <strong>Google Search Console URL Inspection API</strong> (Service Account OAuth 2.0, kuota 2.000/hari) atau
                            <strong>SERP API Indikatif</strong> (<code>Serper.dev</code> / <code>SerpApi</code>) tanpa scraping langsung.
                        </p>
                    </div>
                    <div>
                        @if($serpConfig['configured'])
                            <span class="badge tone-ok">SERP API Aktif ({{ strtoupper((string) $serpConfig['provider']) }})</span>
                        @else
                            <span class="badge tone-neutral" title="Tambahkan SERPER_API_KEY atau SERPAPI_KEY di .env">SERP API Belum Diisi di .env</span>
                        @endif
                    </div>
                </header>

                @if(count($properties) > 0)
                    <div class="seo-properties-grid">
                        @foreach($properties as $prop)
                            <article class="panel seo-property-card">
                                <div class="seo-property-head">
                                    <div>
                                        <h3>{{ $prop['name'] }}</h3>
                                        <span class="cell-sub mono">{{ $prop['base_url'] }}</span>
                                    </div>
                                    <span class="badge {{ $prop['has_gsc_credentials'] ? 'tone-ok' : 'tone-neutral' }}">
                                        {{ $prop['has_gsc_credentials'] ? 'GSC Terpasang' : 'Tanpa GSC' }}
                                    </span>
                                </div>

                                <div class="seo-property-meta">
                                    <div>
                                        <span>Metode</span>
                                        <strong class="mono">{{ strtoupper($prop['preferred_method']) }}</strong>
                                    </div>
                                    <div>
                                        <span>Total URL</span>
                                        <strong class="mono">{{ $prop['urls_count'] }}</strong>
                                    </div>
                                    <div>
                                        <span>Sisa Kuota GSC</span>
                                        <strong class="mono">{{ $prop['remaining_gsc_quota'] }}/2000</strong>
                                    </div>
                                    <div>
                                        <span>Interval</span>
                                        <strong class="mono">{{ $prop['check_interval_minutes'] }} mnt</strong>
                                    </div>
                                </div>

                                @if($prop['gsc_site_url'])
                                    <div class="seo-property-gsc mono" title="GSC Property URL">
                                        GSC: {{ $prop['gsc_site_url'] }}
                                        @if($prop['gsc_client_email'])
                                            <br />Owner Email: {{ $prop['gsc_client_email'] }}
                                        @endif
                                    </div>
                                @endif

                                @if(!auth()->check() || auth()->user()->isAdmin())
                                    <div class="seo-property-actions">
                                        <form method="POST" action="{{ route('seo.properties.check', $prop['id']) }}">
                                            @csrf
                                            <button type="submit" class="button button-outline seo-btn-sm">Cek Properti</button>
                                        </form>

                                        <form method="POST" action="{{ route('seo.properties.sync-sitemap', $prop['id']) }}">
                                            @csrf
                                            <button type="submit" class="button button-outline seo-btn-sm">Sync Sitemap</button>
                                        </form>

                                        @if($prop['has_gsc_credentials'])
                                            <button
                                                type="button"
                                                class="button button-outline seo-btn-sm"
                                                :disabled="testingGscId === {{ $prop['id'] }}"
                                                @click="testGscConnection({{ $prop['id'] }})"
                                                x-text="testingGscId === {{ $prop['id'] }} ? 'Menguji...' : 'Tes GSC'"
                                            ></button>
                                        @endif

                                        <button type="button" class="button button-outline seo-btn-sm" @click="openEditProperty(@js($prop))">Edit</button>
                                        <button type="button" class="icon-button danger-hover" title="Hapus properti" @click="deletePropertyTarget = @js($prop)">
                                            <svg aria-hidden="true" class="icon" width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round">
                                                <path d="M3 6h18m-2 0v14a2 2 0 0 1-2 2H7a2 2 0 0 1-2-2V6m3 0V4a2 2 0 0 1 2-2h4a2 2 0 0 1 2 2v2"></path>
                                            </svg>
                                        </button>
                                    </div>
                                @endif
                            </article>
                        @endforeach
                    </div>
                @else
                    <div class="panel empty-box" style="padding: 22px;">
                        <strong>Belum ada Properti SEO terdaftar</strong>
                        <p>Tambahkan Properti Domain pertama (sertakan opsional <code>sitemap.xml</code> &amp; Service Account JSON GSC) untuk mulai memantau URL secara batch.</p>
                        @if(!auth()->check() || auth()->user()->isAdmin())
                            <button type="button" class="button button-primary" @click="openCreateProperty()">Tambah Properti SEO</button>
                        @endif
                    </div>
                @endif
            </section>

            {{-- Tabel Daftar URL --}}
            <section>
                <header class="section-header">
                    <div>
                        <h2>Daftar URL Dipantau ({{ $paginator->total() }})</h2>
                        <p>Klik baris atau tombol Detail untuk membuka inspeksi HTTP, <code>noindex</code>, <code>robots.txt</code>, perbandingan Canonical, dan langkah perbaikan.</p>
                    </div>
                </header>

                <form method="GET" action="{{ route('seo.index') }}" class="filter-bar">
                    <label class="search">
                        <svg aria-hidden="true" class="icon" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round">
                            <circle cx="10.5" cy="10.5" r="5.8"></circle>
                            <path d="m15 15 4.5 4.5"></path>
                        </svg>
                        <input
                            type="search"
                            name="search"
                            value="{{ $filters['search'] }}"
                            aria-label="Cari URL, coverage state, atau alasan blokir..."
                            placeholder="Cari URL, coverage state, atau alasan blokir..."
                        />
                    </label>

                    <span class="select-wrap">
                        <select name="property" aria-label="Filter properti SEO" onchange="this.form.submit()">
                            <option value="all" @selected($filters['property'] === 'all')>Semua Properti</option>
                            @foreach($properties as $prop)
                                <option value="{{ $prop['id'] }}" @selected($filters['property'] === (string) $prop['id'])>
                                    {{ $prop['name'] }} ({{ $prop['urls_count'] }})
                                </option>
                            @endforeach
                        </select>
                        <svg aria-hidden="true" class="icon" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round">
                            <path d="m6.5 9 5.5 5.5L17.5 9"></path>
                        </svg>
                    </span>

                    <span class="select-wrap">
                        <select name="status" aria-label="Filter status indeks" onchange="this.form.submit()">
                            <option value="all" @selected($filters['status'] === 'all')>Semua Status Index</option>
                            <option value="indexed" @selected($filters['status'] === 'indexed')>Terindeks</option>
                            <option value="not_indexed_yet" @selected($filters['status'] === 'not_indexed_yet')>Belum Terindeks</option>
                            <option value="blocked_technical" @selected($filters['status'] === 'blocked_technical')>Diblokir Teknis</option>
                            <option value="deindexed" @selected($filters['status'] === 'deindexed')>Baru De-indexed</option>
                            <option value="pending" @selected($filters['status'] === 'pending')>Menunggu Cek</option>
                        </select>
                        <svg aria-hidden="true" class="icon" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round">
                            <path d="m6.5 9 5.5 5.5L17.5 9"></path>
                        </svg>
                    </span>
                </form>

                <div class="panel table-panel">
                    <div class="table-scroll">
                        <table class="website-table seo-table">
                            <thead>
                                <tr>
                                    <th>URL Halaman &amp; Properti</th>
                                    <th>Status &amp; Metode</th>
                                    <th>Pra-Audit Teknis</th>
                                    <th>Coverage / Alasan</th>
                                    <th>Terakhir Dicek</th>
                                    <th>Aksi</th>
                                </tr>
                            </thead>
                            <tbody>
                                @forelse($urlItems as $item)
                                    <tr
                                        @click="openDetail(@js($item))"
                                        :class="detailUrl && detailUrl.id === {{ $item['id'] }} ? 'selected' : ''"
                                        style="cursor: pointer;"
                                    >
                                        <td>
                                            <div style="display: flex; align-items: center; gap: 6px; flex-wrap: wrap;">
                                                <strong class="mono" style="font-size: 11.5px; overflow-wrap: anywhere;">{{ $item['short_path'] }}</strong>
                                                @if($item['in_sitemap'])
                                                    <span class="badge tone-accent" title="Terdaftar di sitemap.xml">Sitemap</span>
                                                @endif
                                            </div>
                                            <span class="cell-sub">{{ $item['property_name'] ?? '-' }} • Sumber: {{ $item['source'] }}</span>
                                        </td>
                                        <td>
                                            <span class="badge {{ $item['status_tone'] }}">
                                                <span class="status-dot"></span>
                                                {{ $item['status_label'] }}
                                            </span>
                                            <span class="cell-sub">{{ $item['method_label'] }}</span>
                                        </td>
                                        <td>
                                            <div style="display: flex; flex-wrap: wrap; gap: 4px;">
                                                @if($item['http_status'] !== null)
                                                    <span class="badge {{ $item['http_status'] === 200 ? 'tone-ok' : 'tone-danger' }}">
                                                        HTTP {{ $item['http_status'] }}
                                                    </span>
                                                @else
                                                    <span class="badge tone-neutral">HTTP -</span>
                                                @endif

                                                @if($item['has_noindex'])
                                                    <span class="badge tone-danger">Noindex</span>
                                                @endif

                                                @if(!$item['robots_allowed'])
                                                    <span class="badge tone-danger">Robots Disallow</span>
                                                @endif

                                                @if(!$item['canonical_matches'])
                                                    <span class="badge tone-warn">Canonical Mismatch</span>
                                                @endif
                                            </div>
                                        </td>
                                        <td>
                                            <div style="font-size: 11.5px; color: var(--body); line-height: 1.45;">
                                                {{ \Illuminate\Support\Str::limit($item['blocking_reason'] ?: ($item['coverage_state'] ?: 'Menunggu pengecekan'), 90) }}
                                            </div>
                                        </td>
                                        <td class="mono" style="white-space: nowrap;">
                                            {{ $item['formatted_last_checked_short'] }}
                                            @if($item['formatted_last_crawl'] !== '-')
                                                <span class="cell-sub">Crawl: {{ $item['formatted_last_crawl'] }}</span>
                                            @endif
                                        </td>
                                        <td @click.stop>
                                            <div class="row-actions">
                                                @if(!auth()->check() || auth()->user()->isAdmin())
                                                    <form method="POST" action="{{ route('seo.urls.check', $item['id']) }}">
                                                        @csrf
                                                        <button type="submit" class="button button-outline seo-btn-sm">
                                                            Cek Sekarang
                                                        </button>
                                                    </form>
                                                @endif

                                                <button type="button" class="button button-outline seo-btn-sm" @click="openDetail(@js($item))">
                                                    Detail
                                                </button>

                                                @if(!auth()->check() || auth()->user()->isAdmin())
                                                    <form method="POST" action="{{ route('seo.urls.destroy', $item['id']) }}" onsubmit="return confirm('Hapus URL ini dari pemantauan SEO?');">
                                                        @csrf
                                                        @method('DELETE')
                                                        <button type="submit" class="icon-button danger-hover" title="Hapus URL">
                                                            <svg aria-hidden="true" class="icon" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round">
                                                                <path d="M3 6h18m-2 0v14a2 2 0 0 1-2 2H7a2 2 0 0 1-2-2V6m3 0V4a2 2 0 0 1 2-2h4a2 2 0 0 1 2 2v2"></path>
                                                            </svg>
                                                        </button>
                                                    </form>
                                                @endif
                                            </div>
                                        </td>
                                    </tr>
                                @empty
                                    <tr>
                                        <td colspan="6" class="empty-state">
                                            <div class="empty-box">
                                                <strong>Belum ada URL pada filter ini</strong>
                                                <p>Tambahkan URL via Impor Massal / CSV atau klik "Sync Sitemap" pada Properti SEO di atas.</p>
                                            </div>
                                        </td>
                                    </tr>
                                @endforelse
                            </tbody>
                        </table>
                    </div>

                    @if($paginator->hasPages())
                        <div class="table-footer">
                            <span>Menampilkan {{ $paginator->firstItem() }}–{{ $paginator->lastItem() }} dari {{ $paginator->total() }} URL</span>
                            <div>{{ $paginator->links() }}</div>
                        </div>
                    @endif
                </div>
            </section>
        </div>

        {{-- Detail Drawer --}}
        @include('seo.partials.detail-drawer')

        {{-- Modal Tambah / Edit Properti SEO & Kredensial GSC --}}
        <div
            class="modal-backdrop"
            x-show="openPropertyModal"
            x-cloak
            x-transition.opacity.duration.150ms
            @click.self="closeModals()"
        >
            <div role="dialog" aria-modal="true" class="modal">
                <form
                    method="POST"
                    :action="isEditProperty && editPropertyId ? '/seo-indexing/properties/' + editPropertyId : '{{ route('seo.properties.store') }}'"
                    enctype="multipart/form-data"
                    @submit="isSubmitting = true"
                >
                    @csrf
                    <template x-if="isEditProperty">
                        <input type="hidden" name="_method" value="PUT" />
                    </template>

                    <header class="modal-header">
                        <span class="feature-icon tone-accent">
                            <svg aria-hidden="true" class="icon" width="19" height="19" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round">
                                <circle cx="11" cy="11" r="7"></circle>
                                <path d="m20 20-3.5-3.5"></path>
                            </svg>
                        </span>
                        <div>
                            <h2 x-text="isEditProperty ? 'Ubah Properti SEO & GSC' : 'Tambah Properti SEO'"></h2>
                            <p>Hubungkan domain dengan Google Search Console API atau mode SERP</p>
                        </div>
                        <button type="button" class="icon-button" aria-label="Tutup" @click="closeModals()">
                            <svg aria-hidden="true" class="icon" width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round">
                                <path d="m6 6 12 12M18 6 6 18"></path>
                            </svg>
                        </button>
                    </header>

                    <div class="modal-body">
                        <div class="form-grid">
                            <label class="field">
                                <span>Nama Properti</span>
                                <input type="text" name="name" required maxlength="120" placeholder="Contoh: Ardata Media Utama" x-model="propForm.name" />
                            </label>

                            <label class="field">
                                <span>Tautkan ke Website Monitor (Opsional)</span>
                                <span class="select-wrap">
                                    <select name="website_id" x-model="propForm.website_id">
                                        <option value="">-- Tidak ditautkan --</option>
                                        @foreach($websites as $web)
                                            <option value="{{ $web->id }}">{{ $web->name }} ({{ $web->url }})</option>
                                        @endforeach
                                    </select>
                                    <svg aria-hidden="true" class="icon" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round">
                                        <path d="m6.5 9 5.5 5.5L17.5 9"></path>
                                    </svg>
                                </span>
                            </label>
                        </div>

                        <label class="field">
                            <span>Base URL Website</span>
                            <input type="url" name="base_url" class="mono" required placeholder="https://domainanda.com" x-model="propForm.base_url" />
                        </label>

                        <div class="form-grid">
                            <label class="field">
                                <span>GSC Site URL (Opsional untuk API Resmi)</span>
                                <input type="text" name="gsc_site_url" class="mono" placeholder="sc-domain:domainanda.com atau https://domainanda.com/" x-model="propForm.gsc_site_url" />
                            </label>

                            <label class="field">
                                <span>URL Sitemap XML (Opsional)</span>
                                <input type="url" name="sitemap_url" class="mono" placeholder="https://domainanda.com/sitemap.xml" x-model="propForm.sitemap_url" />
                            </label>
                        </div>

                        <div class="form-grid">
                            <label class="field">
                                <span>Metode Pengecekan Utama</span>
                                <span class="select-wrap">
                                    <select name="preferred_method" x-model="propForm.preferred_method">
                                        <option value="auto">Otomatis (Prioritas GSC API -> SERP API)</option>
                                        <option value="gsc_api">Hanya Google Search Console API</option>
                                        <option value="serper">Hanya Indikatif SERP API (site:)</option>
                                    </select>
                                    <svg aria-hidden="true" class="icon" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round">
                                        <path d="m6.5 9 5.5 5.5L17.5 9"></path>
                                    </svg>
                                </span>
                            </label>

                            <label class="field">
                                <span>Interval Jadwal (Menit)</span>
                                <input type="number" name="check_interval_minutes" class="mono" min="5" max="10080" required x-model="propForm.check_interval_minutes" />
                                <small>Default 1440 menit = 1 kali sehari (hemat kuota 2.000/hari GSC).</small>
                            </label>
                        </div>

                        <label class="field">
                            <span>Upload File Service Account JSON Google (Opsional)</span>
                            <input type="file" name="gsc_service_account_file" accept=".json,application/json" />
                            <small>Disimpan terenkripsi di database dan tidak pernah di-commit ke Git.</small>
                        </label>

                        <label class="field">
                            <span>Atau Tempel Isi Service Account JSON</span>
                            <textarea name="gsc_service_account_json" class="mono seo-textarea" rows="4" placeholder='{"type": "service_account", "client_email": "...", "private_key": "-----BEGIN PRIVATE KEY-----..."}'></textarea>
                        </label>

                        <template x-if="isEditProperty && propForm.has_gsc_credentials">
                            <label class="checkbox-row">
                                <input type="checkbox" name="clear_gsc_json" value="1" />
                                <span>Hapus kredensial Service Account JSON tersimpan pada properti ini</span>
                            </label>
                        </template>

                        <label class="checkbox-row">
                            <input type="checkbox" name="is_active" value="1" x-model="propForm.is_active" />
                            <span>Aktifkan pemantauan otomatis terjadwal untuk properti ini</span>
                        </label>
                    </div>

                    <footer class="modal-footer">
                        <button type="button" class="button button-outline" @click="closeModals()">Batal</button>
                        <button type="submit" class="button button-primary" :disabled="isSubmitting">
                            <span x-text="isSubmitting ? 'Menyimpan...' : 'Simpan Properti'"></span>
                        </button>
                    </footer>
                </form>
            </div>
        </div>

        {{-- Modal Impor / Tambah URL Massal --}}
        <div
            class="modal-backdrop"
            x-show="openUrlModal"
            x-cloak
            x-transition.opacity.duration.150ms
            @click.self="closeModals()"
        >
            <div role="dialog" aria-modal="true" class="modal">
                <form method="POST" action="{{ route('seo.urls.store') }}" enctype="multipart/form-data" @submit="isSubmitting = true">
                    @csrf
                    <header class="modal-header">
                        <span class="feature-icon tone-accent">
                            <svg aria-hidden="true" class="icon" width="19" height="19" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round">
                                <path d="M12 5v14M5 12h14"></path>
                            </svg>
                        </span>
                        <div>
                            <h2>Tambah / Impor URL Massal</h2>
                            <p>Tempel satu atau banyak URL, atau unggah file CSV/TXT</p>
                        </div>
                        <button type="button" class="icon-button" aria-label="Tutup" @click="closeModals()">
                            <svg aria-hidden="true" class="icon" width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round">
                                <path d="m6 6 12 12M18 6 6 18"></path>
                            </svg>
                        </button>
                    </header>

                    <div class="modal-body">
                        <label class="field">
                            <span>Properti Target</span>
                            <span class="select-wrap">
                                <select name="seo_property_id" required x-model="selectedPropertyId">
                                    @foreach($properties as $prop)
                                        <option value="{{ $prop['id'] }}">{{ $prop['name'] }} ({{ $prop['base_url'] }})</option>
                                    @endforeach
                                </select>
                                <svg aria-hidden="true" class="icon" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round">
                                    <path d="m6.5 9 5.5 5.5L17.5 9"></path>
                                </svg>
                            </span>
                        </label>

                        <label class="field">
                            <span>Daftar URL (Satu per baris)</span>
                            <textarea name="urls_text" class="mono seo-textarea" rows="6" placeholder="https://domainanda.com/&#10;https://domainanda.com/layanan&#10;https://domainanda.com/artikel-seo"></textarea>
                        </label>

                        <label class="field">
                            <span>Atau Unggah File CSV / TXT</span>
                            <input type="file" name="urls_file" accept=".csv,.txt,text/csv,text/plain" />
                            <small>Duplikat otomatis dicegah memakai hash URL unik per properti.</small>
                        </label>
                    </div>

                    <footer class="modal-footer">
                        <button type="button" class="button button-outline" @click="closeModals()">Batal</button>
                        <button type="submit" class="button button-primary" :disabled="isSubmitting">
                            <span x-text="isSubmitting ? 'Mengimpor...' : 'Simpan URL'"></span>
                        </button>
                    </footer>
                </form>
            </div>
        </div>

        {{-- Modal Uji SERP API --}}
        <div
            class="modal-backdrop"
            x-show="openSerpModal"
            x-cloak
            x-transition.opacity.duration.150ms
            @click.self="closeModals()"
        >
            <div role="dialog" aria-modal="true" class="modal" style="max-width: 500px;">
                <header class="modal-header">
                    <span class="feature-icon tone-accent">
                        <svg aria-hidden="true" class="icon" width="19" height="19" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round">
                            <circle cx="11" cy="11" r="7"></circle>
                            <path d="m20 20-3.5-3.5"></path>
                        </svg>
                    </span>
                    <div>
                        <h2>Uji SERP API (Indikatif site:)</h2>
                        <p>Pengganti legal pencarian manual site: via Serper.dev / SerpApi</p>
                    </div>
                    <button type="button" class="icon-button" aria-label="Tutup" @click="closeModals()">
                        <svg aria-hidden="true" class="icon" width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round">
                            <path d="m6 6 12 12M18 6 6 18"></path>
                        </svg>
                    </button>
                </header>

                <form method="POST" action="{{ route('seo.test-serp') }}">
                    @csrf
                    <div class="modal-body">
                        <label class="field">
                            <span>URL Target yang Ingin Diuji</span>
                            <input type="url" name="url" class="mono" required placeholder="https://domainanda.com/halaman" x-model="serpTestUrl" />
                            <small>Catatan: Metode ini menghasilkan indikator <strong>Indikatif SERP (site:)</strong>, bukan verifikasi resmi dari Google Search Console.</small>
                        </label>
                    </div>
                    <footer class="modal-footer">
                        <button type="button" class="button button-outline" @click="closeModals()">Tutup</button>
                        <button type="submit" class="button button-primary">Jalankan Uji SERP</button>
                    </footer>
                </form>
            </div>
        </div>

        {{-- Modal Konfirmasi Hapus Properti --}}
        <div
            class="modal-backdrop"
            x-show="deletePropertyTarget !== null"
            x-cloak
            x-transition.opacity.duration.150ms
            @click.self="closeModals()"
        >
            <div role="dialog" aria-modal="true" class="modal" style="max-width: 440px;">
                <form method="POST" :action="deletePropertyTarget ? '/seo-indexing/properties/' + deletePropertyTarget.id : '#'">
                    @csrf
                    @method('DELETE')
                    <header class="modal-header">
                        <span class="feature-icon tone-danger">
                            <svg aria-hidden="true" class="icon" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round">
                                <path d="M12 9v4m0 4h.01M10.3 3.9 2.4 17.5A2 2 0 0 0 4.1 20.5h15.8a2 2 0 0 0 1.7-3L13.7 3.9a2 2 0 0 0-3.4 0Z"></path>
                            </svg>
                        </span>
                        <div>
                            <h2>Hapus Properti SEO</h2>
                            <p>Semua URL dan riwayat audit di bawah properti ini ikut dihapus.</p>
                        </div>
                    </header>
                    <div class="modal-body">
                        <p style="font-size: 12.5px; color: var(--body);">
                            Yakin ingin menghapus properti <strong x-text="deletePropertyTarget?.name || ''"></strong>?
                        </p>
                    </div>
                    <footer class="modal-footer">
                        <button type="button" class="button button-outline" @click="closeModals()">Batal</button>
                        <button type="submit" class="button button-danger">Ya, Hapus Properti</button>
                    </footer>
                </form>
            </div>
        </div>
    </div>
@endsection
