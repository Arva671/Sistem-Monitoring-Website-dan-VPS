@extends('layouts.app')

@section('title', 'Artikel Terbaru')

@section('content')
    <div
        x-data="{
            checkEndpoint: @js(route('articles.check-index')),
            csrfToken: document.querySelector('meta[name=csrf-token]')?.getAttribute('content') || '',
            states: @js(collect($articles)->mapWithKeys(fn ($a, $i) => [$i => ['status' => $a['index_status'] ?? null, 'reason' => $a['index_reason'] ?? null, 'checking' => false, 'url' => $a['result_url'] ?? '']])->all()),
            batchChecking: false,
            batchStop: false,
            batchDone: 0,
            batchTotal: 0,
            async checkOne(idx) {
                const row = this.states[idx];
                if (!row || !row.url || row.checking) return;
                row.checking = true;
                try {
                    const res = await fetch(this.checkEndpoint, {
                        method: 'POST',
                        headers: {
                            Accept: 'application/json',
                            'Content-Type': 'application/json',
                            ...(this.csrfToken ? { 'X-CSRF-TOKEN': this.csrfToken } : {}),
                        },
                        body: JSON.stringify({ url: row.url }),
                    });
                    const data = await res.json().catch(() => ({}));
                    if (res.ok && data.ok) {
                        row.status = data.status;
                        row.reason = data.reason;
                    } else {
                        row.reason = data.message || 'Gagal mengecek status index.';
                    }
                } catch {
                    row.reason = 'Gagal menghubungi server.';
                } finally {
                    row.checking = false;
                }
            },
            async checkAll() {
                if (this.batchChecking) return;
                const keys = Object.keys(this.states).filter((k) => Boolean(this.states[k]?.url));
                if (keys.length === 0) return;
                this.batchChecking = true;
                this.batchStop = false;
                this.batchDone = 0;
                this.batchTotal = keys.length;
                try {
                    for (const k of keys) {
                        if (this.batchStop) break;
                        await this.checkOne(k);
                        this.batchDone++;
                    }
                } finally {
                    this.batchChecking = false;
                    this.batchStop = false;
                }
            },
            statusLabel(s) {
                if (s === 'indexed') return 'Terindeks GSC';
                if (s === 'indexable') return 'Indexable OK';
                if (s === 'not_indexed_yet') return 'Belum Terindeks';
                if (s === 'blocked_technical') return 'Diblokir Teknis';
                if (s === 'deindexed') return 'De-indexed';
                if (s === 'pending') return 'Menunggu Cek';
                return 'Belum Dicek';
            },
            statusTone(s) {
                if (s === 'indexed' || s === 'indexable') return 'tone-ok';
                if (s === 'not_indexed_yet') return 'tone-warn';
                if (s === 'blocked_technical' || s === 'deindexed') return 'tone-danger';
                return 'tone-neutral';
            }
        }"
        style="display: contents;"
    >
    <header class="page-header">
        <div>
            <h1>Monitoring Artikel Terbaru</h1>
            <p>Daftar artikel terbit &amp; antrean dari <span class="mono">internal.ardata.co.id/publish-artikel</span> • Rekap WA otomatis tiap pukul <strong>21:00 WIB</strong></p>
        </div>
        <div class="header-actions" style="display: flex; gap: 8px; flex-wrap: wrap;">
            <button
                type="button"
                class="button button-outline"
                x-show="!batchChecking"
                @click="checkAll()"
            >
                <svg aria-hidden="true" class="icon" width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.85" stroke-linecap="round" stroke-linejoin="round">
                    <path d="m9 12 2 2 4-4"></path>
                    <circle cx="12" cy="12" r="9"></circle>
                </svg>
                <span>Cek Index Semua</span>
            </button>

            <button
                type="button"
                class="button button-outline"
                x-show="batchChecking"
                x-cloak
                style="border-color: var(--danger); color: var(--danger);"
                @click="batchStop = true"
            >
                <svg aria-hidden="true" class="icon spin-icon" width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.85" stroke-linecap="round" stroke-linejoin="round">
                    <path d="M19.5 10A7.7 7.7 0 0 0 6 6.5L4 9m0 0V4m0 5h5m-4.5 5A7.7 7.7 0 0 0 18 17.5l2-2.5m0 0v5m0-5h-5"></path>
                </svg>
                <span x-text="'Mengecek (' + batchDone + '/' + batchTotal + ') • Stop'"></span>
            </button>

            <form method="POST" action="{{ route('articles.recap') }}">
                @csrf
                <input type="hidden" name="date" value="{{ $filters['date'] ?: $today }}" />
                <button type="submit" class="button button-primary">
                    <x-whatsapp-icon :size="15" />
                    <span>Kirim Rekap WA Sekarang</span>
                </button>
            </form>
        </div>
    </header>

    <div class="workspace-content">
        @if($fetchError)
            <div class="form-error" style="margin-bottom: 14px;">{{ $fetchError }}</div>
        @endif

        <section class="panel" style="margin-bottom: 16px;">
            <div class="panel-body" style="display: flex; align-items: center; justify-content: space-between; gap: 12px; flex-wrap: wrap; padding: 14px 18px;">
                <div style="display: flex; gap: 8px; flex-wrap: wrap; align-items: center;">
                    <span class="badge tone-neutral">Total: <strong class="mono">{{ $summary['total'] }}</strong></span>
                    <span class="badge tone-ok"><span class="status-dot"></span>Selesai / Terbit: <strong class="mono">{{ $summary['selesai'] }}</strong></span>
                    <span class="badge tone-warn"><span class="status-dot"></span>Pending: <strong class="mono">{{ $summary['pending'] }}</strong></span>
                    <a
                        href="{{ route('articles.index', ['due_index' => 1]) }}"
                        class="button {{ !empty($filters['due_index']) ? 'button-primary' : 'button-outline' }}"
                        style="padding: 4px 11px; font-size: 12px; height: auto;"
                        title="Tampilkan semua artikel terbit yang sudah lewat ≥ 2 hari (14 hari terakhir) dan belum terindeks"
                    >
                        <span>Perlu Cek Index (≥ 2 Hari)</span>
                    </a>
                </div>

                <form method="GET" action="{{ route('articles.index') }}" style="display: flex; gap: 8px; flex-wrap: wrap; align-items: center;">
                    <input
                        type="date"
                        name="date"
                        value="{{ $filters['date'] }}"
                        aria-label="Filter tanggal artikel"
                        style="height: 36px; padding: 0 10px; border: 1px solid var(--border); border-radius: 8px; font-size: 13px;"
                    />

                    <span class="select-wrap">
                        <select name="status" aria-label="Filter status artikel">
                            <option value="">Semua Status</option>
                            <option value="SELESAI" @selected($filters['status'] === 'SELESAI')>Selesai / Terbit</option>
                            <option value="PENDING" @selected($filters['status'] === 'PENDING')>Pending</option>
                        </select>
                        <svg aria-hidden="true" class="icon" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round">
                            <path d="m6.5 9 5.5 5.5L17.5 9"></path>
                        </svg>
                    </span>

                    <input
                        type="search"
                        name="search"
                        value="{{ $filters['search'] }}"
                        placeholder="Cari topik, domain, PIC..."
                        aria-label="Cari artikel"
                        style="height: 36px; min-width: 210px; padding: 0 12px; border: 1px solid var(--border); border-radius: 8px; font-size: 13px;"
                    />

                    <button type="submit" class="button button-outline">Filter</button>
                    @if($filters['date'] !== $today || $filters['status'] !== '' || $filters['search'] !== '' || !empty($filters['due_index']))
                        <a href="{{ route('articles.index') }}" class="button button-ghost">Hari Ini</a>
                    @endif
                </form>
            </div>
        </section>

        <section class="panel">
            <div class="table-wrap">
                <table>
                    <thead>
                        <tr>
                            <th>Tanggal</th>
                            <th>Website &amp; Topik Artikel</th>
                            <th>PIC</th>
                            <th>Status Publish</th>
                            <th>Status Index (Monitor)</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse($articles as $idx => $item)
                            <tr>
                                <td class="mono" style="white-space: nowrap; font-size: 12px;">
                                    <div>{{ $item['article_date'] ?: '-' }}</div>
                                    @if(!empty($item['is_due_index']))
                                        <span class="badge tone-warn" style="margin-top: 4px; font-size: 10.5px;">≥ 2 Hari • Perlu Cek</span>
                                    @endif
                                </td>
                                <td>
                                    <strong style="display: block; color: var(--ink); font-size: 13px;">{{ $item['topic'] }}</strong>
                                    <span class="mono" style="font-size: 11.5px; color: var(--muted);">{{ $item['post_at'] }}</span>
                                    @if(!empty($item['result_url']))
                                        <div style="margin-top: 3px;">
                                            <a href="{{ $item['result_url'] }}" target="_blank" rel="noopener noreferrer" class="text-link mono" style="font-size: 11.5px; word-break: break-all;">
                                                {{ $item['result_url'] }}
                                            </a>
                                        </div>
                                    @endif
                                </td>
                                <td style="white-space: nowrap;">{{ $item['pic_name'] }}</td>
                                <td style="white-space: nowrap;">
                                    @if($item['result_status'] === 'SELESAI')
                                        <span class="badge tone-ok"><span class="status-dot"></span>SELESAI</span>
                                    @else
                                        <span class="badge tone-warn"><span class="status-dot"></span>{{ $item['result_status'] }}</span>
                                    @endif
                                </td>
                                <td>
                                    <div style="display: flex; align-items: center; gap: 8px; flex-wrap: wrap;">
                                        <span class="badge" :class="statusTone(states[{{ $idx }}]?.status)">
                                            <span class="status-dot" x-show="states[{{ $idx }}]?.status && states[{{ $idx }}]?.status !== 'pending'"></span>
                                            <span x-text="statusLabel(states[{{ $idx }}]?.status)"></span>
                                        </span>

                                        @if(!empty($item['result_url']))
                                            <button
                                                type="button"
                                                class="button button-outline"
                                                style="padding: 3px 9px; font-size: 11.5px; height: auto;"
                                                :disabled="states[{{ $idx }}]?.checking || batchChecking"
                                                @click="checkOne({{ $idx }})"
                                            >
                                                <span x-text="states[{{ $idx }}]?.checking ? 'Mengecek...' : 'Cek Index'">Cek Index</span>
                                            </button>
                                        @endif
                                    </div>
                                    <p
                                        x-show="states[{{ $idx }}]?.reason"
                                        x-text="states[{{ $idx }}]?.reason"
                                        style="margin: 5px 0 0; font-size: 11.5px; color: var(--muted); max-width: 300px; line-height: 1.4;"
                                    ></p>
                                </td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="5" style="text-align: center; padding: 32px 16px; color: var(--muted);">
                                    Tidak ada artikel ditemukan untuk filter tanggal/status ini.
                                </td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </section>
    </div>
    </div>
@endsection
