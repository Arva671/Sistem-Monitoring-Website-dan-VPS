@extends('layouts.app')

@section('title', 'SEO & Live Indexing Check')

@php
    use App\Support\MonitorFormat;
@endphp

@section('content')
    <header class="page-header">
        <div>
            <h1>SEO &amp; Live Indexing Check</h1>
            <p>Audit teknis URL (200 OK, noindex, robots.txt, canonical) &amp; pemantauan status indeks Google secara otomatis.</p>
        </div>
        <div class="header-actions" x-data="{ checkingAll: false }">
            <x-auto-refresh-toggle />

            @if((auth()->guest() || auth()->user()?->isAdmin()) && $meta['total'] > 0)
                <form method="POST" action="{{ route('seo.check-all') }}" @submit="checkingAll = true">
                    @csrf
                    <button
                        type="submit"
                        class="button button-primary"
                        :disabled="checkingAll"
                        :aria-busy="checkingAll ? 'true' : 'false'"
                    >
                        <svg aria-hidden="true" class="icon" :class="checkingAll ? 'spin-icon' : ''" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.85" stroke-linecap="round" stroke-linejoin="round">
                            <path d="M19.5 10A7.7 7.7 0 0 0 6 6.5L4 9m0 0V4m0 5h5m-4.5 5A7.7 7.7 0 0 0 18 17.5l2-2.5m0 0v5m0-5h-5"></path>
                        </svg>
                        <span x-text="checkingAll ? 'Menjadwalkan...' : 'Audit Semua Website'">Audit Semua Website</span>
                    </button>
                </form>
            @endif
        </div>
    </header>

    <div class="workspace-content servers-content">
        <section class="panel server-summary" aria-label="Ringkasan SEO dan Live Indexing">
            <div class="tone-accent">
                <span>
                    <span class="status-dot"></span>
                    Total Website
                </span>
                <strong class="mono">{{ $meta['total'] }}</strong>
            </div>

            <div class="tone-ok">
                <span>
                    <span class="status-dot"></span>
                    SEO &amp; Index Aman
                </span>
                <strong class="mono">{{ $meta['healthy'] }}</strong>
            </div>

            <div class="tone-warn">
                <span>
                    <span class="status-dot"></span>
                    Noindex / Robots / Canonical
                </span>
                <strong class="mono">{{ $meta['blocked'] }}</strong>
            </div>

            <div class="tone-danger">
                <span>
                    <span class="status-dot"></span>
                    De-Index Google
                </span>
                <strong class="mono">{{ $meta['deindexed'] }}</strong>
            </div>
        </section>

        @if(!$meta['google_api_configured'])
            <div class="panel" style="padding: 12px 16px; display: flex; align-items: center; justify-content: space-between; gap: 12px; flex-wrap: wrap; background: #fafcfc;">
                <div style="font-size: 12.5px; color: var(--body); line-height: 1.5;">
                    <strong>Engine Audit AI DeepSeek Aktif:</strong>
                    Pengecekan teknis &amp; analisa SEO (HTTP 200, <code>noindex</code>, <code>robots.txt</code>, <code>canonical</code>) dijalankan menggunakan <strong>AI DeepSeek</strong>.
                    Untuk menambahkan pengecekan <strong>Live Indexing Google</strong>, pastikan <code>GOOGLE_CSE_API_KEY</code> dan <code>GOOGLE_CSE_CX</code> terisi di environment.
                </div>
                <span class="badge tone-accent">AI DeepSeek Aktif</span>
            </div>
        @endif

        <section>
            <header class="section-header">
                <div>
                    <h2>Status Audit SEO &amp; Indexing per Website</h2>
                    <p>Jika URL tiba-tiba terblokir <code>noindex</code> atau <strong>de-index</strong> dari Google, sistem otomatis mencatat insiden dan mengirim alert WhatsApp Fonnte.</p>
                </div>
            </header>

            <div class="panel table-panel">
                <div class="table-scroll">
                    <table class="website-table">
                        <thead>
                            <tr>
                                <th>Website &amp; URL</th>
                                <th>HTTP &amp; Meta Robots</th>
                                <th>robots.txt</th>
                                <th>Canonical Tag</th>
                                <th>Live Google Index</th>
                                <th>Terakhir Diaudit</th>
                                <th>Aksi</th>
                            </tr>
                        </thead>
                        <tbody>
                            @forelse($websites as $website)
                                @php
                                    $host = parse_url($website->url, PHP_URL_HOST) ?: $website->url;
                                    $metaLower = strtolower((string) $website->meta_robots);
                                    $isNoindex = str_contains($metaLower, 'noindex') || preg_match('/\bnone\b/', $metaLower) === 1;
                                    $issues = is_array($website->seo_issues) ? $website->seo_issues : [];
                                @endphp
                                <tr>
                                    <td>
                                        <strong>{{ $website->name }}</strong>
                                        <span class="cell-sub mono">{{ $host }}</span>
                                        @if(count($issues) > 0)
                                            <div style="margin-top: 4px; font-size: 11px; color: var(--danger); line-height: 1.4;">
                                                {{ $issues[0] }}
                                            </div>
                                        @endif
                                    </td>
                                    <td>
                                        @if($website->seo_checked_at === null)
                                            <span class="badge tone-neutral">Belum Diaudit</span>
                                        @elseif($isNoindex)
                                            <span class="badge tone-danger">
                                                <span class="status-dot"></span>
                                                Noindex / Diblokir
                                            </span>
                                            <span class="cell-sub mono">{{ $website->meta_robots }}</span>
                                        @else
                                            <span class="badge tone-ok">
                                                <span class="status-dot"></span>
                                                {{ $website->http_status ? 'HTTP ' . $website->http_status : '200 OK' }} • Indexable
                                            </span>
                                        @endif
                                    </td>
                                    <td>
                                        @if($website->robots_txt_allowed === null)
                                            <span class="badge tone-neutral">Menunggu</span>
                                        @elseif($website->robots_txt_allowed)
                                            <span class="badge tone-ok">
                                                <span class="status-dot"></span>
                                                Diizinkan
                                            </span>
                                        @else
                                            <span class="badge tone-danger">
                                                <span class="status-dot"></span>
                                                Disallow: /
                                            </span>
                                        @endif
                                    </td>
                                    <td>
                                        @if($website->canonical_status === 'valid')
                                            <span class="badge tone-ok">
                                                <span class="status-dot"></span>
                                                Valid
                                            </span>
                                            @if($website->canonical_url)
                                                <span class="cell-sub mono" title="{{ $website->canonical_url }}">{{ \Illuminate\Support\Str::limit($website->canonical_url, 32) }}</span>
                                            @endif
                                        @elseif($website->canonical_status === 'mismatch')
                                            <span class="badge tone-warn">
                                                <span class="status-dot"></span>
                                                Mismatch
                                            </span>
                                            @if($website->canonical_url)
                                                <span class="cell-sub mono" title="{{ $website->canonical_url }}">{{ \Illuminate\Support\Str::limit($website->canonical_url, 32) }}</span>
                                            @endif
                                        @elseif($website->canonical_status === 'missing')
                                            <span class="badge tone-neutral">Tidak Ada Tag</span>
                                        @else
                                            <span class="badge tone-neutral">Menunggu</span>
                                        @endif
                                    </td>
                                    <td>
                                        @if($website->google_index_status === 'indexed')
                                            <span class="badge tone-ok">
                                                <span class="status-dot"></span>
                                                Terindeks Google
                                            </span>
                                        @elseif($website->google_index_status === 'deindexed')
                                            <span class="badge tone-danger">
                                                <span class="status-dot"></span>
                                                De-Index!
                                            </span>
                                        @elseif($website->google_index_status === 'unconfigured')
                                            <span class="badge tone-neutral" title="Tambahkan GOOGLE_CSE_API_KEY & GOOGLE_CSE_CX di .env">Siap Integrasi API</span>
                                        @elseif($website->google_index_status === 'error')
                                            <span class="badge tone-warn">Gagal Cek API</span>
                                        @else
                                            <span class="badge tone-neutral">Menunggu</span>
                                        @endif
                                    </td>
                                    <td class="mono" style="white-space: nowrap;">
                                        {{ $website->seo_checked_at ? MonitorFormat::logTimestamp($website->seo_checked_at) : 'Belum pernah' }}
                                    </td>
                                    <td>
                                        @if(auth()->guest() || auth()->user()?->isAdmin())
                                            <form method="POST" action="{{ route('seo.check', $website->id) }}" x-data="{ checking: false }" @submit="checking = true">
                                                @csrf
                                                <button type="submit" class="button button-outline" style="padding: 6px 10px; font-size: 12px;" :disabled="checking">
                                                    <svg aria-hidden="true" class="icon" :class="checking ? 'spin-icon' : ''" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round">
                                                        <path d="M19.5 10A7.7 7.7 0 0 0 6 6.5L4 9m0 0V4m0 5h5m-4.5 5A7.7 7.7 0 0 0 18 17.5l2-2.5m0 0v5m0-5h-5"></path>
                                                    </svg>
                                                    <span x-text="checking ? 'Cek...' : 'Audit SEO'">Audit SEO</span>
                                                </button>
                                            </form>
                                        @else
                                            <span class="badge tone-neutral">Read-Only</span>
                                        @endif
                                    </td>
                                </tr>
                            @empty
                                <tr>
                                    <td colspan="7" style="text-align: center; padding: 28px; color: var(--muted);">
                                        Belum ada website terdaftar. Tambahkan website di menu <a href="{{ route('websites.index') }}" class="text-link">Manajemen Website</a> terlebih dahulu.
                                    </td>
                                </tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
            </div>
        </section>
    </div>
@endsection
