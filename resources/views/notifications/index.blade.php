@extends('layouts.app')

@section('title', 'Riwayat Notifikasi')

@section('content')
    <div
        x-data="{ activeAlert: null }"
        @keydown.escape.window="activeAlert = null"
        style="display: contents;"
    >
        <header class="page-header">
            <div>
                <h1>Riwayat Notifikasi</h1>
                <p>Catatan pengiriman alert WhatsApp Fonnte dan riwayat pengecekan otomatis berkala</p>
            </div>
            <div class="header-actions">
                <a href="{{ route('whatsapp.index') }}" class="button button-outline">
                    <x-whatsapp-icon :size="15" />
                    Pengaturan WhatsApp
                </a>
            </div>
        </header>

        <div class="workspace-content servers-content">
            <section class="panel server-summary" aria-label="Ringkasan riwayat notifikasi">
                <div class="tone-accent">
                    <span>
                        <span class="status-dot"></span>
                        Total Notifikasi WA
                    </span>
                    <strong class="mono">{{ $meta['total_alerts'] }}</strong>
                </div>

                <div class="tone-ok">
                    <span>
                        <span class="status-dot"></span>
                        Berhasil Terkirim
                    </span>
                    <strong class="mono">{{ $meta['sent_alerts'] }}</strong>
                </div>

                <div class="tone-danger">
                    <span>
                        <span class="status-dot"></span>
                        Gagal Terkirim
                    </span>
                    <strong class="mono">{{ $meta['failed_alerts'] }}</strong>
                </div>

                <div class="tone-neutral">
                    <span>
                        <span class="status-dot"></span>
                        Cek Otomatis (24 Jam)
                    </span>
                    <strong class="mono">{{ $meta['checks_24h'] }}</strong>
                </div>
            </section>

            <section>
                <div class="notif-toolbar">
                    <div class="segmented notif-tabs" role="tablist" aria-label="Jenis riwayat notifikasi">
                        <a
                            href="{{ route('notifications.index', array_filter(['tab' => 'alerts', 'search' => $filters['search']])) }}"
                            class="{{ $filters['tab'] === 'alerts' ? 'is-active' : '' }}"
                            role="tab"
                            aria-selected="{{ $filters['tab'] === 'alerts' ? 'true' : 'false' }}"
                        >
                            <span>Riwayat Alert WhatsApp</span>
                        </a>
                        <a
                            href="{{ route('notifications.index', array_filter(['tab' => 'checks', 'search' => $filters['search']])) }}"
                            class="{{ $filters['tab'] === 'checks' ? 'is-active' : '' }}"
                            role="tab"
                            aria-selected="{{ $filters['tab'] === 'checks' ? 'true' : 'false' }}"
                        >
                            <span>Aktivitas Cek Otomatis</span>
                        </a>
                    </div>
                </div>

                <form method="GET" action="{{ route('notifications.index') }}" class="filter-bar">
                    <input type="hidden" name="tab" value="{{ $filters['tab'] }}" />

                    <label class="search">
                        <svg aria-hidden="true" class="icon" width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round">
                            <circle cx="10.5" cy="10.5" r="5.8"></circle>
                            <path d="m15 15 4.5 4.5"></path>
                        </svg>
                        <input
                            type="search"
                            name="search"
                            value="{{ $filters['search'] }}"
                            aria-label="Cari target, penerima, atau pesan..."
                            placeholder="Cari target, penerima, atau pesan..."
                        />
                    </label>

                    @if($filters['tab'] === 'alerts')
                        <span class="select-wrap">
                            <select name="alert_type" aria-label="Filter jenis alert" onchange="this.form.submit()">
                                <option value="" @selected($filters['alert_type'] === '')>Semua Jenis Alert</option>
                                <option value="incident" @selected($filters['alert_type'] === 'incident')>Alert Insiden</option>
                                <option value="recovery" @selected($filters['alert_type'] === 'recovery')>Pemulihan Sistem</option>
                                <option value="test" @selected($filters['alert_type'] === 'test')>Uji Coba Gateway</option>
                            </select>
                            <svg aria-hidden="true" class="icon" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round">
                                <path d="m6.5 9 5.5 5.5L17.5 9"></path>
                            </svg>
                        </span>

                        <span class="select-wrap">
                            <select name="delivery" aria-label="Filter status pengiriman" onchange="this.form.submit()">
                                <option value="" @selected($filters['delivery'] === '')>Semua Status</option>
                                <option value="success" @selected($filters['delivery'] === 'success')>Terkirim</option>
                                <option value="failed" @selected($filters['delivery'] === 'failed')>Gagal</option>
                            </select>
                            <svg aria-hidden="true" class="icon" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round">
                                <path d="m6.5 9 5.5 5.5L17.5 9"></path>
                            </svg>
                        </span>
                    @else
                        <span class="select-wrap">
                            <select name="health" aria-label="Filter status pengecekan" onchange="this.form.submit()">
                                <option value="" @selected($filters['health'] === '')>Semua Hasil Cek</option>
                                <option value="healthy" @selected($filters['health'] === 'healthy')>Normal / Aman</option>
                                <option value="problem" @selected($filters['health'] === 'problem')>Bermasalah / Warning</option>
                            </select>
                            <svg aria-hidden="true" class="icon" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round">
                                <path d="m6.5 9 5.5 5.5L17.5 9"></path>
                            </svg>
                        </span>
                    @endif
                </form>

                @if($filters['tab'] === 'alerts')
                    <div class="panel table-panel">
                        <div class="table-scroll">
                            <table class="notif-table">
                                <colgroup>
                                    <col style="width: 15%;" />
                                    <col style="width: 14%;" />
                                    <col style="width: 16%;" />
                                    <col style="width: 14%;" />
                                    <col style="width: 24%;" />
                                    <col style="width: 10%;" />
                                    <col style="width: 7%;" />
                                </colgroup>
                                <thead>
                                    <tr>
                                        <th>Waktu (WIB)</th>
                                        <th>Jenis</th>
                                        <th>Target</th>
                                        <th>Penerima</th>
                                        <th>Ringkasan Pesan</th>
                                        <th>Status</th>
                                        <th>Detail</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    @forelse($alerts as $alert)
                                        <tr>
                                            <td class="mono">{{ $alert['sent_table'] }}</td>
                                            <td>
                                                <span class="badge {{ $alert['type_tone'] }}">{{ $alert['type_label'] }}</span>
                                            </td>
                                            <td><strong>{{ $alert['target_name'] }}</strong></td>
                                            <td class="mono">{{ $alert['recipient'] }}</td>
                                            <td>{{ $alert['message_preview'] }}</td>
                                            <td>
                                                @if($alert['is_success'])
                                                    <span class="badge tone-ok">Terkirim</span>
                                                @else
                                                    <span class="badge tone-danger">Gagal</span>
                                                @endif
                                            </td>
                                            <td>
                                                <button
                                                    type="button"
                                                    class="icon-button"
                                                    title="Lihat Isi Pesan"
                                                    aria-label="Lihat Isi Pesan"
                                                    @click="activeAlert = @js($alert)"
                                                >
                                                    <svg aria-hidden="true" class="icon" width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round">
                                                        <path d="M2.5 12s3.4-6 9.5-6 9.5 6 9.5 6-3.4 6-9.5 6-9.5-6-9.5-6Z"></path>
                                                        <circle cx="12" cy="12" r="2.5"></circle>
                                                    </svg>
                                                </button>
                                            </td>
                                        </tr>
                                    @empty
                                        <tr>
                                            <td colspan="7" class="empty-state">
                                                <div class="empty-box">
                                                    <span class="empty-icon">
                                                        <svg aria-hidden="true" class="icon" width="19" height="19" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round">
                                                            <path d="M6 8a6 6 0 0 1 12 0c0 7 3 9 3 9H3s3-2 3-9"></path>
                                                            <path d="M10.3 21a1.94 1.94 0 0 0 3.4 0"></path>
                                                        </svg>
                                                    </span>
                                                    <strong>Belum ada riwayat notifikasi WhatsApp</strong>
                                                    <p>
                                                        Seluruh pesan alert insiden, pemulihan sistem, dan uji coba Fonnte akan tercatat otomatis di sini.
                                                    </p>
                                                </div>
                                            </td>
                                        </tr>
                                    @endforelse
                                </tbody>
                            </table>
                        </div>

                        <div class="table-footer">
                            <span>Menampilkan {{ count($alerts) }} riwayat notifikasi terbaru</span>
                        </div>
                    </div>
                @else
                    <div class="panel table-panel">
                        <div class="table-scroll">
                            <table class="notif-table">
                                <colgroup>
                                    <col style="width: 17%;" />
                                    <col style="width: 10%;" />
                                    <col style="width: 22%;" />
                                    <col style="width: 13%;" />
                                    <col style="width: 12%;" />
                                    <col style="width: 26%;" />
                                </colgroup>
                                <thead>
                                    <tr>
                                        <th>Waktu Cek (WIB)</th>
                                        <th>Tipe</th>
                                        <th>Target</th>
                                        <th>Status</th>
                                        <th>Response Time</th>
                                        <th>Hasil Analisa Sistem</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    @forelse($checks as $check)
                                        <tr>
                                            <td class="mono">{{ $check['checked_table'] }}</td>
                                            <td>
                                                <span class="badge tone-neutral">{{ strtoupper($check['target_type']) }}</span>
                                            </td>
                                            <td><strong>{{ $check['target_name'] }}</strong></td>
                                            <td>
                                                <span class="badge {{ $check['is_healthy'] ? 'tone-ok' : 'tone-danger' }}">
                                                    <span class="status-dot"></span>
                                                    {{ $check['is_healthy'] ? 'Normal' : 'Bermasalah' }}
                                                </span>
                                            </td>
                                            <td class="mono">{{ $check['response_time'] }}</td>
                                            <td>{{ $check['summary'] }}</td>
                                        </tr>
                                    @empty
                                        <tr>
                                            <td colspan="6" class="empty-state">
                                                <div class="empty-box">
                                                    <span class="empty-icon">
                                                        <svg aria-hidden="true" class="icon" width="19" height="19" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round">
                                                            <circle cx="12" cy="12" r="8.5"></circle>
                                                            <path d="M12 7.5V12l2.8 1.8"></path>
                                                        </svg>
                                                    </span>
                                                    <strong>Belum ada riwayat pengecekan otomatis</strong>
                                                    <p>
                                                        Setiap kali jadwal pengecekan berkala selesai dijalankan, status hasilnya akan tercatat di sini.
                                                    </p>
                                                </div>
                                            </td>
                                        </tr>
                                    @endforelse
                                </tbody>
                            </table>
                        </div>

                        <div class="table-footer">
                            <span>Menampilkan {{ count($checks) }} aktivitas pengecekan terakhir</span>
                        </div>
                    </div>
                @endif
            </section>
        </div>

        {{-- Modal Detail Isi Pesan Notifikasi --}}
        <div
            class="modal-backdrop"
            x-show="activeAlert !== null"
            x-cloak
            x-transition.opacity.duration.150ms
            @click.self="activeAlert = null"
        >
            <div role="dialog" aria-modal="true" class="modal modal-compact">
                <header class="modal-header">
                    <span class="feature-icon tone-accent">
                        <x-whatsapp-icon :size="19" />
                    </span>
                    <div>
                        <h2 x-text="activeAlert?.type_label || 'Detail Notifikasi'">Detail Notifikasi</h2>
                        <p class="mono" x-text="activeAlert?.sent_drawer || '-'"></p>
                    </div>
                    <button
                        type="button"
                        class="icon-button"
                        aria-label="Tutup"
                        title="Tutup"
                        @click="activeAlert = null"
                    >
                        <svg aria-hidden="true" class="icon" width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round">
                            <path d="m6 6 12 12M18 6 6 18"></path>
                        </svg>
                    </button>
                </header>

                <div class="modal-body">
                    <div class="notif-meta-row">
                        <span class="badge" :class="activeAlert?.is_success ? 'tone-ok' : 'tone-danger'" x-text="activeAlert?.is_success ? 'Terkirim via Fonnte' : 'Gagal Terkirim'"></span>
                        <span class="mono" style="font-size: 11px; color: var(--muted);" x-text="'Tujuan: ' + (activeAlert?.recipient || '-')"></span>
                    </div>

                    <div class="notif-message-box" x-text="activeAlert?.message || '-'"></div>

                    <div class="form-error" x-show="activeAlert?.error_message" x-cloak x-text="activeAlert?.error_message || ''"></div>
                </div>

                <footer class="modal-footer">
                    <template x-if="activeAlert?.error_log_id">
                        <a
                            :href="'/logs?inspect=' + activeAlert.error_log_id"
                            class="button button-outline"
                        >
                            Lihat Log &amp; Analisa AI
                        </a>
                    </template>
                    <button type="button" class="button button-primary" @click="activeAlert = null">Tutup</button>
                </footer>
            </div>
        </div>
    </div>
@endsection

