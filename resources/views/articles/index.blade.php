@extends('layouts.app')

@section('title', 'Artikel Terbaru')

@section('content')
    <header class="page-header">
        <div>
            <h1>Monitoring Artikel Terbaru</h1>
            <p>Daftar artikel terbit &amp; antrean dari <span class="mono">internal.ardata.co.id/publish-artikel</span> • Rekap WA otomatis tiap pukul <strong>21:00 WIB</strong></p>
        </div>
        <div class="header-actions" style="display: flex; gap: 8px; flex-wrap: wrap;">
            <form method="POST" action="{{ route('articles.sync') }}">
                @csrf
                <input type="hidden" name="date" value="{{ $filters['date'] ?: $today }}" />
                <button type="submit" class="button button-outline">
                    <svg aria-hidden="true" class="icon" width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.85" stroke-linecap="round" stroke-linejoin="round">
                        <path d="M19.5 10A7.7 7.7 0 0 0 6 6.5L4 9m0 0V4m0 5h5m-4.5 5A7.7 7.7 0 0 0 18 17.5l2-2.5m0 0v5m0-5h-5"></path>
                    </svg>
                    <span>Sinkronkan URL ke Cek Index</span>
                </button>
            </form>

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
                <div style="display: flex; gap: 8px; flex-wrap: wrap;">
                    <span class="badge tone-neutral">Total: <strong class="mono">{{ $summary['total'] }}</strong></span>
                    <span class="badge tone-ok"><span class="status-dot"></span>Selesai / Terbit: <strong class="mono">{{ $summary['selesai'] }}</strong></span>
                    <span class="badge tone-warn"><span class="status-dot"></span>Pending: <strong class="mono">{{ $summary['pending'] }}</strong></span>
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
                    @if($filters['date'] !== $today || $filters['status'] !== '' || $filters['search'] !== '')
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
                        @forelse($articles as $item)
                            <tr>
                                <td class="mono" style="white-space: nowrap; font-size: 12px;">
                                    {{ $item['article_date'] ?: '-' }}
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
                                <td style="white-space: nowrap;">
                                    @if($item['index_status'] === 'indexed')
                                        <span class="badge tone-ok"><span class="status-dot"></span>Terindeks GSC</span>
                                    @elseif($item['index_status'] === 'indexable')
                                        <span class="badge tone-ok"><span class="status-dot"></span>Indexable OK</span>
                                    @elseif($item['index_status'] === 'not_indexed_yet')
                                        <span class="badge tone-warn"><span class="status-dot"></span>Belum Terindeks</span>
                                    @elseif($item['index_status'] === 'blocked_technical' || $item['index_status'] === 'deindexed')
                                        <span class="badge tone-danger"><span class="status-dot"></span>{{ $item['index_status'] }}</span>
                                    @elseif($item['index_status'] === 'pending')
                                        <span class="badge tone-neutral">Menunggu Cek</span>
                                    @else
                                        <span class="badge tone-neutral">Belum Disinkron</span>
                                    @endif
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
@endsection
