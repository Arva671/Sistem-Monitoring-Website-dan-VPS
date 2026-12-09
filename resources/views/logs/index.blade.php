@extends('layouts.app')

@section('title', 'Log Error & Debug')

@section('content')
    <div
        x-data="logsPage(@js($initialSelectedLog))"
        @keydown.escape.window="closeDrawer()"
        style="display: contents;"
    >
        <header class="page-header">
            <div>
                <h1>Log Error &amp; Debugging Otomatis</h1>
                <p>Riwayat insiden sistem dan analisis teknis penyebab gangguan</p>
            </div>
            <div class="header-actions">
                <a
                    href="{{ route('logs.export', array_filter($filters)) }}"
                    class="button button-outline"
                >
                    <svg aria-hidden="true" class="icon" width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round">
                        <path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"></path>
                        <polyline points="7 10 12 15 17 10"></polyline>
                        <line x1="12" y1="15" x2="12" y2="3"></line>
                    </svg>
                    Ekspor CSV
                </a>
            </div>
        </header>

        <div class="log-layout">
            <div class="workspace-content log-content">
                <header class="section-header">
                    <div>
                        <h2>Riwayat Insiden</h2>
                        <p>Pilih insiden untuk melihat detail debugging teknis.</p>
                    </div>
                </header>

                <form method="GET" action="{{ route('logs.index') }}" class="filter-bar">
                    <span class="select-wrap">
                        <select
                            name="category"
                            aria-label="Filter kategori masalah"
                            onchange="this.form.submit()"
                        >
                            <option value="" @selected($filters['category'] === '')>Semua Kategori Masalah</option>
                            <option value="redirect_detected" @selected($filters['category'] === 'redirect_detected')>Redirect ke URL Asing</option>
                            <option value="website_down" @selected($filters['category'] === 'website_down')>Website Down</option>
                            <option value="content_defaced" @selected($filters['category'] === 'content_defaced')>Indikasi Defacement / Spam (AI)</option>
                            <option value="login_failed" @selected($filters['category'] === 'login_failed')>Login/Backend Gagal</option>
                            <option value="vps_resource_full" @selected($filters['category'] === 'vps_resource_full')>Resource VPS Penuh</option>
                        </select>
                        <svg aria-hidden="true" class="icon" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round">
                            <path d="m6.5 9 5.5 5.5L17.5 9"></path>
                        </svg>
                    </span>

                    <span class="select-wrap">
                        <select
                            name="status"
                            aria-label="Filter penanganan"
                            onchange="this.form.submit()"
                        >
                            <option value="" @selected($filters['status'] === '')>Status Penanganan</option>
                            <option value="unresolved" @selected($filters['status'] === 'unresolved')>Belum Selesai</option>
                            <option value="resolved" @selected($filters['status'] === 'resolved')>Selesai</option>
                        </select>
                        <svg aria-hidden="true" class="icon" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round">
                            <path d="m6.5 9 5.5 5.5L17.5 9"></path>
                        </svg>
                    </span>

                    <label class="search">
                        <svg aria-hidden="true" class="icon" width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round">
                            <circle cx="10.5" cy="10.5" r="5.8"></circle>
                            <path d="m15 15 4.5 4.5"></path>
                        </svg>
                        <input
                            type="search"
                            name="search"
                            value="{{ $filters['search'] }}"
                            aria-label="Cari target atau kode error..."
                            placeholder="Cari target atau kode error..."
                        />
                    </label>
                </form>

                <div class="panel table-panel">
                    <div class="table-scroll">
                        <table class="log-table">
                        <colgroup>
                            <col style="width: 21%;" />
                            <col style="width: 24%;" />
                            <col style="width: 25%;" />
                            <col style="width: 12%;" />
                            <col style="width: 18%;" />
                        </colgroup>
                        <thead>
                            <tr>
                                <th>Timestamp</th>
                                <th>Nama Target</th>
                                <th>Kategori Masalah</th>
                                <th>Status WA</th>
                                <th>Penanganan</th>
                            </tr>
                        </thead>
                        <tbody>
                            @forelse($logs as $log)
                                @php
                                    $isResolved = $log['status'] === 'resolved';
                                    $unresolvedTone = $log['is_warn'] ? 'tone-warn' : 'tone-danger';
                                @endphp
                                <tr
                                    @click="selectLog(@js($log))"
                                    :class="selectedLog && selectedLog.id === {{ $log['id'] }} ? 'selected' : ''"
                                >
                                    <td class="mono">{{ $log['formatted_occurred_table'] }}</td>
                                    <td>
                                        <strong>{{ $log['target_name'] }}</strong>
                                    </td>
                                    <td>
                                        <span class="badge {{ $log['category_tone'] }}">
                                            {{ $log['category_label'] }}
                                        </span>
                                    </td>
                                    <td>
                                        @if($log['wa_sent'])
                                            <span class="sent">
                                                <span class="status-dot"></span>
                                                Terkirim
                                            </span>
                                        @else
                                            <span class="unsent">
                                                <span class="status-dot"></span>
                                                Belum
                                            </span>
                                        @endif
                                    </td>
                                    <td>
                                        <span class="badge {{ $isResolved ? 'tone-ok' : $unresolvedTone }}">
                                            {{ $isResolved ? 'Selesai' : 'Belum Selesai' }}
                                        </span>
                                    </td>
                                </tr>
                            @empty
                                <tr>
                                    <td colspan="5" class="empty-state">
                                        <div class="empty-box">
                                            <span class="empty-icon">
                                                <svg aria-hidden="true" class="icon" width="19" height="19" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round">
                                                    <path d="M13.5 3.5H6a1.5 1.5 0 0 0-1.5 1.5v14A1.5 1.5 0 0 0 6 20.5h12a1.5 1.5 0 0 0 1.5-1.5v-9.5Z"></path>
                                                    <path d="M13.5 3.5V9.5h6"></path>
                                                    <path d="m9 14.5 2 2 4-4"></path>
                                                </svg>
                                            </span>
                                            <strong>
                                                {{ $meta['total'] === 0 ? 'Belum ada catatan insiden' : 'Tidak ada insiden yang sesuai filter' }}
                                            </strong>
                                            <p>
                                                {{ $meta['total'] === 0
                                                    ? 'Riwayat error HTTP, deteksi redirect asing, kegagalan login, dan lonjakan resource VPS akan tercatat secara otomatis di halaman ini.'
                                                    : 'Ubah kategori masalah, status penanganan, atau kata kunci pencarian untuk melihat catatan lainnya.' }}
                                            </p>
                                        </div>
                                    </td>
                                </tr>
                            @endforelse
                        </tbody>
                    </table>
                    </div>

                    <div class="table-footer">
                        <span>Menampilkan {{ count($logs) }} dari {{ $meta['total'] }} insiden</span>
                    </div>
                </div>
            </div>

            <div
                class="debug-drawer-overlay"
                x-show="selectedLog !== null"
                x-cloak
                x-transition.opacity.duration.150ms
                @click.self="closeDrawer()"
            >
                @include('partials.debug-drawer', ['logVar' => 'selectedLog', 'closeCall' => 'closeDrawer()'])
            </div>
        </div>
    </div>
@endsection
