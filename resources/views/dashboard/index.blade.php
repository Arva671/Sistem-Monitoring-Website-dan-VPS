@extends('layouts.app')

@php
    use App\Support\MonitorFormat;
@endphp

@section('content')
    <header class="page-header">
        <div>
            <h1>Dashboard Overview</h1>
            <p>Ringkasan kesehatan website dan server VPS PT Ardata Media secara real-time</p>
        </div>
        <div class="header-actions" x-data="{ checkingAll: false }">
            <span class="sync">
                <span class="status-dot"></span>
                <span>
                    Terakhir diperbarui:
                    <span class="mono">{{ MonitorFormat::timeWib($lastCheckedAt) }}</span>
                </span>
            </span>

            <form method="POST" action="{{ route('websites.check-all') }}" @submit="checkingAll = true">
                @csrf
                <input type="hidden" name="include_vps" value="1" />
                <button
                    type="submit"
                    class="button button-primary"
                    :disabled="checkingAll"
                    :aria-busy="checkingAll ? 'true' : 'false'"
                >
                    <svg aria-hidden="true" class="icon" :class="checkingAll ? 'spin-icon' : ''" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.85" stroke-linecap="round" stroke-linejoin="round">
                        <path d="M19.5 10A7.7 7.7 0 0 0 6 6.5L4 9m0 0V4m0 5h5m-4.5 5A7.7 7.7 0 0 0 18 17.5l2-2.5m0 0v5m0-5h-5"></path>
                    </svg>
                    <span x-text="checkingAll ? 'Memeriksa...' : 'Cek Semua Sekarang'">Cek Semua Sekarang</span>
                </button>
            </form>
        </div>
    </header>

    <div class="workspace-content dashboard-content">
        <section aria-label="Ringkasan pemantauan">
            <header class="section-header">
                <div>
                    <h2>Ringkasan Pemantauan</h2>
                </div>
                <div class="date-chip">
                    <svg aria-hidden="true" class="icon" width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round">
                        <rect x="4" y="5.5" width="16" height="15" rx="2"></rect>
                        <path d="M8 3.5v4m8-4v4M4 10h16m-11 4h.01m3 0h.01m3 0h.01m-6 3h.01m3 0h.01"></path>
                    </svg>
                    <span class="mono">{{ MonitorFormat::dateChip() }}</span>
                </div>
            </header>

            <div class="kpi-grid">
                <article class="panel kpi tone-accent">
                    <div class="kpi-top">
                        <span class="kpi-icon">
                            <svg aria-hidden="true" class="icon" width="19" height="19" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round">
                                <circle cx="12" cy="12" r="8.5"></circle>
                                <path d="M3.5 12h17M12 3.5a13 13 0 0 1 0 17 13 13 0 0 1 0-17Z"></path>
                            </svg>
                        </span>
                        <h3>Total Website</h3>
                    </div>
                    <div class="kpi-value">{{ $kpis['total_websites'] }}</div>
                    <p>Target aktif dipantau</p>
                    <x-sparkline variant="total" :empty="$kpis['total_websites'] === 0" />
                </article>

                <article class="panel kpi tone-ok">
                    <div class="kpi-top">
                        <span class="kpi-icon">
                            <svg aria-hidden="true" class="icon" width="19" height="19" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round">
                                <circle cx="12" cy="12" r="8.5"></circle>
                                <path d="m8.5 12 2.3 2.3 4.7-4.8"></path>
                            </svg>
                        </span>
                        <h3>Website Online</h3>
                    </div>
                    <div class="kpi-value">{{ $kpis['online_websites'] }}</div>
                    <span class="badge {{ $kpis['total_websites'] > 0 ? 'tone-ok' : 'tone-neutral' }}">
                        <span class="status-dot"></span>
                        {{ MonitorFormat::percentageId($kpis['online_percentage']) }}% Normal
                    </span>
                    <x-sparkline variant="online" :empty="$kpis['online_websites'] === 0" />
                </article>

                <article class="panel kpi tone-danger">
                    <div class="kpi-top">
                        <span class="kpi-icon">
                            <svg aria-hidden="true" class="icon" width="19" height="19" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round">
                                <circle cx="12" cy="12" r="8.5"></circle>
                                <path d="M12 7.8v4.7m0 3.7h.01"></path>
                            </svg>
                        </span>
                        <h3>Website Bermasalah</h3>
                    </div>
                    <div class="kpi-value">{{ $kpis['problem_websites'] }}</div>
                    <p>{{ MonitorFormat::problemBreakdown($kpis) }}</p>
                    <x-sparkline variant="problem" :empty="$kpis['problem_websites'] === 0" />
                </article>

                <article class="panel kpi tone-warn">
                    <div class="kpi-top">
                        <span class="kpi-icon">
                            <svg aria-hidden="true" class="icon" width="19" height="19" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round">
                                <path d="M10.5 4.9 3.2 17.6A1.6 1.6 0 0 0 4.6 20h14.8a1.6 1.6 0 0 0 1.4-2.4L13.5 4.9a1.7 1.7 0 0 0-3 0Z"></path>
                                <path d="M12 9v4m0 3.5h.01"></path>
                            </svg>
                        </span>
                        <h3>Server VPS Warning</h3>
                    </div>
                    <div class="kpi-value">{{ $kpis['warning_vps'] }}</div>
                    <p>dari {{ $kpis['total_vps'] }} server aktif</p>
                    <x-sparkline variant="vps" :empty="$kpis['total_vps'] === 0" />
                </article>
            </div>
        </section>

        <section class="server-section">
            <header class="section-header">
                <div>
                    <h2>Kesehatan Server VPS</h2>
                    <p>Penggunaan sumber daya pada {{ $kpis['total_vps'] }} server aktif</p>
                </div>
                <a class="text-link" href="{{ route('vps.index') }}">
                    Kelola Server VPS
                    <svg aria-hidden="true" class="icon" width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.85" stroke-linecap="round" stroke-linejoin="round">
                        <path d="M4.5 12h14m-5-5 5 5-5 5"></path>
                    </svg>
                </a>
            </header>

            @if(count($vpsServers) === 0)
                <div class="panel">
                    <div class="empty-box">
                        <span class="empty-icon">
                            <x-server-rack-icon :size="19" />
                        </span>
                        <strong>Belum ada server VPS terdaftar</strong>
                        <p>
                            Daftarkan server VPS untuk mulai memantau penggunaan CPU, RAM, dan
                            penyimpanan secara real-time.
                        </p>
                        <a href="{{ route('vps.index') }}" class="button button-outline" style="margin-top: 4px;">
                            <svg aria-hidden="true" class="icon" width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.85" stroke-linecap="round" stroke-linejoin="round">
                                <path d="M12 5v14M5 12h14"></path>
                            </svg>
                            Daftarkan Server VPS
                        </a>
                    </div>
                </div>
            @else
                <div class="server-grid">
                    @foreach($vpsServers as $server)
                        @php
                            $statusMeta = MonitorFormat::vpsStatusMeta($server['status']);
                            $cpuTone = MonitorFormat::metricTone($server['cpu_usage'], $server['threshold_percent']);
                            $ramTone = MonitorFormat::metricTone($server['ram_usage'], $server['threshold_percent']);
                            $diskTone = MonitorFormat::metricTone($server['disk_usage'], $server['threshold_percent']);
                        @endphp
                        <article class="panel server-card {{ $statusMeta['cardClass'] }}">
                            <div class="server-heading">
                                <span class="server-icon">
                                    <x-server-rack-icon :size="18" />
                                </span>
                                <div class="server-name">
                                    <h3>{{ $server['name'] }}</h3>
                                    <span class="mono">{{ $server['ip_address'] }}</span>
                                </div>
                                <span class="badge {{ $statusMeta['tone'] }}">
                                    <span class="status-dot"></span>
                                    {{ $statusMeta['label'] }}
                                </span>
                            </div>

                            <div class="server-metrics">
                                <div class="server-metric {{ $cpuTone }}">
                                    <div>
                                        <span>CPU Usage</span>
                                        <strong class="mono">{{ MonitorFormat::percentageId($server['cpu_usage']) }}%</strong>
                                    </div>
                                    <div class="progress-track" role="progressbar" aria-label="CPU Usage — {{ $server['name'] }}" aria-valuenow="{{ $server['cpu_usage'] }}" aria-valuemin="0" aria-valuemax="100">
                                        <div class="progress-fill" style="width: {{ min(100, $server['cpu_usage']) }}%;"></div>
                                    </div>
                                </div>

                                <div class="server-metric {{ $ramTone }}">
                                    <div>
                                        <span>RAM Usage</span>
                                        <strong class="mono">{{ MonitorFormat::percentageId($server['ram_usage']) }}%</strong>
                                    </div>
                                    <div class="progress-track" role="progressbar" aria-label="RAM Usage — {{ $server['name'] }}" aria-valuenow="{{ $server['ram_usage'] }}" aria-valuemin="0" aria-valuemax="100">
                                        <div class="progress-fill" style="width: {{ min(100, $server['ram_usage']) }}%;"></div>
                                    </div>
                                </div>

                                <div class="server-metric {{ $diskTone }}">
                                    <div>
                                        <span>Disk Storage</span>
                                        <strong class="mono">{{ MonitorFormat::percentageId($server['disk_usage']) }}%</strong>
                                    </div>
                                    <div class="progress-track" role="progressbar" aria-label="Disk Storage — {{ $server['name'] }}" aria-valuenow="{{ $server['disk_usage'] }}" aria-valuemin="0" aria-valuemax="100">
                                        <div class="progress-fill" style="width: {{ min(100, $server['disk_usage']) }}%;"></div>
                                    </div>
                                </div>
                            </div>

                            <div class="uptime">
                                <svg aria-hidden="true" class="icon" width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round">
                                    <circle cx="12" cy="12" r="8.5"></circle>
                                    <path d="M12 7.5V12l2.8 1.8"></path>
                                </svg>
                                <span>{{ $server['uptime'] ? 'Uptime ' . $server['uptime'] : 'Menunggu pengecekan agent' }}</span>
                            </div>
                        </article>
                    @endforeach
                </div>
            @endif
        </section>

        <section class="panel incident-panel">
            <header class="section-header">
                <div>
                    <h2>Ringkasan Insiden Terbaru</h2>
                    <p>Gangguan yang tercatat pada pemantauan terakhir</p>
                </div>
                <a class="text-link" href="{{ route('logs.index') }}">
                    Lihat Semua Log
                    <svg aria-hidden="true" class="icon" width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.85" stroke-linecap="round" stroke-linejoin="round">
                        <path d="M4.5 12h14m-5-5 5 5-5 5"></path>
                    </svg>
                </a>
            </header>

            <div class="table-scroll">
                <table class="incident-table">
                    <colgroup>
                        <col class="col-indicator" />
                        <col class="col-time" />
                        <col class="col-target" />
                        <col class="col-category" />
                        <col />
                        <col class="col-alert" />
                    </colgroup>
                    <thead>
                        <tr>
                            <th aria-label="Tingkat keparahan"></th>
                            <th>Waktu</th>
                            <th>Target</th>
                            <th>Kategori Masalah</th>
                            <th>Detail Insiden</th>
                            <th>Notifikasi</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse($latestLogs as $log)
                            @php
                                $catMeta = MonitorFormat::categoryMeta($log['category'], 'dashboard');
                            @endphp
                            <tr>
                                <td>
                                    <span class="incident-indicator {{ $catMeta['tone'] }}">
                                        @if($catMeta['isWarn'])
                                            <svg aria-hidden="true" class="icon" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round">
                                                <path d="M10.5 4.9 3.2 17.6A1.6 1.6 0 0 0 4.6 20h14.8a1.6 1.6 0 0 0 1.4-2.4L13.5 4.9a1.7 1.7 0 0 0-3 0Z"></path>
                                                <path d="M12 9v4m0 3.5h.01"></path>
                                            </svg>
                                        @else
                                            <svg aria-hidden="true" class="icon" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round">
                                                <circle cx="12" cy="12" r="8.5"></circle>
                                                <path d="M12 7.8v4.7m0 3.7h.01"></path>
                                            </svg>
                                        @endif
                                    </span>
                                </td>
                                <td class="mono">{{ $log['formatted_time_wib'] }}</td>
                                <td>
                                    <a class="table-target" href="{{ route('logs.index', ['inspect' => $log['id']]) }}">
                                        {{ $log['target_name'] }}
                                    </a>
                                </td>
                                <td>
                                    <span class="badge {{ $catMeta['tone'] }}">{{ $catMeta['label'] }}</span>
                                </td>
                                <td class="mono">{{ $log['detail_summary'] }}</td>
                                <td>
                                    @if($log['wa_sent'])
                                        <span class="badge tone-ok">
                                            <x-whatsapp-icon :size="12" />
                                            Alert WA Terkirim
                                        </span>
                                    @else
                                        <span class="badge tone-neutral">Belum Terkirim</span>
                                    @endif
                                </td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="6" class="empty-state">
                                    <div class="empty-box" style="padding: 18px 12px;">
                                        <span class="empty-icon">
                                            <svg aria-hidden="true" class="icon" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round">
                                                <path d="M13.5 3.5H6a1.5 1.5 0 0 0-1.5 1.5v14A1.5 1.5 0 0 0 6 20.5h12a1.5 1.5 0 0 0 1.5-1.5v-9.5Z"></path>
                                                <path d="M13.5 3.5V9.5h6"></path>
                                                <path d="m9 14.5 2 2 4-4"></path>
                                            </svg>
                                        </span>
                                        <strong>Belum ada catatan insiden</strong>
                                        <p>
                                            Seluruh layanan terpantau stabil atau belum terdapat riwayat
                                            gangguan yang tercatat.
                                        </p>
                                    </div>
                                </td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </section>
    </div>
@endsection
