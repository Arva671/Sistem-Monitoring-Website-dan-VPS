@extends('layouts.app')

@section('title', 'Server VPS')

@php
    use App\Support\MonitorFormat;

    $alpineConfig = [
        'reopenModal' => $errors->any(),
        'isEdit' => (bool) old('_edit_vps_id'),
        'editId' => old('_edit_vps_id') ? (int) old('_edit_vps_id') : null,
        'storeUrl' => url('/vps'),
        'initialInspectId' => $initialInspectId ?? null,
        'telemetry' => $vpsTelemetry ?? [],
        'old' => [
            'name' => old('name', ''),
            'ip_address' => old('ip_address', ''),
            'agent_endpoint_url' => old('agent_endpoint_url', ''),
            'threshold_percent' => (int) old('threshold_percent', 85),
        ],
    ];
@endphp

@section('content')
    <div
        x-data="vpsPage(@js($alpineConfig))"
        @keydown.escape.window="closeModal(); closeDelete();"
        style="display: contents;"
    >
        <header class="page-header">
            <div>
                <h1>Server VPS</h1>
                <p>Kelola server dan pantau penggunaan CPU, RAM, serta ruang penyimpanan.</p>
            </div>
            <div class="header-actions">
                <x-auto-refresh-toggle />

                @if(!auth()->check() || auth()->user()->isAdmin())
                    <button type="button" class="button button-primary" @click="openCreate()">
                        <svg aria-hidden="true" class="icon" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round">
                            <path d="M12 5v14M5 12h14"></path>
                        </svg>
                        Tambah Server VPS
                    </button>
                @endif
            </div>
        </header>

        <div class="workspace-content servers-content">
            <section class="panel server-summary" aria-label="Ringkasan server VPS">
                <div class="tone-accent">
                    <span>
                        <span class="status-dot"></span>
                        Total Server VPS
                    </span>
                    <strong class="mono">{{ $meta['total'] }}</strong>
                </div>

                <div class="tone-ok">
                    <span>
                        <span class="status-dot"></span>
                        Aman
                    </span>
                    <strong class="mono">{{ $meta['aman'] }}</strong>
                </div>

                <div class="tone-warn">
                    <span>
                        <span class="status-dot"></span>
                        Peringatan
                    </span>
                    <strong class="mono">{{ $meta['warning'] }}</strong>
                </div>

                <div class="tone-neutral">
                    <span>
                        <span class="status-dot"></span>
                        Menunggu Cek
                    </span>
                    <strong class="mono">{{ $meta['pending'] }}</strong>
                </div>
            </section>

            <section>
                <header class="section-header">
                    <div>
                        <h2>Daftar Server VPS</h2>
                        <p>Tampilan vertikal seluruh server terdaftar. Klik <strong>Detail Pemakaian</strong> untuk inspeksi informasi dan kondisi sumber daya lengkap.</p>
                    </div>
                    @if(count($servers) > 0)
                        <div class="vps-quick-picker">
                            <span class="select-wrap">
                                <select
                                    aria-label="Pilih server VPS untuk dilihat detail pemakaiannya"
                                    x-model="selectedVpsId"
                                    @change="if (selectedVpsId) openCurveDetail(selectedVpsId)"
                                >
                                    <option value="">Pilih Server untuk Detail Pemakaian...</option>
                                    @foreach($servers as $srv)
                                        <option value="{{ $srv['id'] }}">{{ $srv['name'] }} ({{ $srv['ip_address'] }})</option>
                                    @endforeach
                                </select>
                                <svg aria-hidden="true" class="icon" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round">
                                    <path d="m6.5 9 5.5 5.5L17.5 9"></path>
                                </svg>
                            </span>
                        </div>
                    @endif
                </header>

                @if(count($servers) === 0)
                    <div class="panel">
                        <div class="empty-box">
                            <span class="empty-icon">
                                <x-server-rack-icon :size="19" />
                            </span>
                            <strong>Belum ada server VPS terdaftar</strong>
                            <p>
                                Daftarkan server VPS beserta URL endpoint agent monitoring untuk memantau
                                penggunaan CPU, RAM, dan ruang penyimpanan secara lengkap.
                            </p>
                            <button
                                type="button"
                                class="button button-primary"
                                style="margin-top: 4px;"
                                @click="openCreate()"
                            >
                                <svg aria-hidden="true" class="icon" width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round">
                                    <path d="M12 5v14M5 12h14"></path>
                                </svg>
                                Tambah Server VPS
                            </button>
                        </div>
                    </div>
                @else
                    <div class="vps-vertical-list">
                        @foreach($servers as $server)
                            @php
                                $statusMeta = MonitorFormat::vpsStatusMeta($server['status']);
                                $cpuTone = MonitorFormat::metricTone($server['cpu_usage'], $server['threshold_percent']);
                                $ramTone = MonitorFormat::metricTone($server['ram_usage'], $server['threshold_percent']);
                                $diskTone = MonitorFormat::metricTone($server['disk_usage'], $server['threshold_percent']);
                            @endphp
                            <article
                                class="panel vps-row-card {{ $statusMeta['cardClass'] }}"
                                :class="selectedVpsId === '{{ $server['id'] }}' ? 'is-inspected' : ''"
                            >
                                <div class="vps-row-identity">
                                    <span class="server-icon">
                                        <x-server-rack-icon :size="18" />
                                    </span>
                                    <div class="server-name">
                                        <div class="vps-row-title-line">
                                            <h3>{{ $server['name'] }}</h3>
                                            <span class="badge {{ $statusMeta['tone'] }}">
                                                <span class="status-dot"></span>
                                                {{ $statusMeta['label'] }}
                                            </span>
                                            @if(!empty($server['is_maintenance']))
                                                <span class="badge tone-warn" title="Alert WhatsApp dibungkam sementara">Maintenance</span>
                                            @endif
                                        </div>
                                        <div class="vps-row-sub-meta">
                                            <span class="mono">{{ $server['ip_address'] }}</span>
                                            <span>•</span>
                                            <span>{{ $server['uptime'] ? 'Uptime ' . $server['uptime'] : 'Belum dicek' }}</span>
                                            <span>•</span>
                                            <span>Ambang <span class="mono">{{ $server['threshold_percent'] }}%</span></span>
                                        </div>
                                    </div>
                                </div>

                                <div class="vps-row-metrics">
                                    <div class="vps-mini-metric {{ $cpuTone }}">
                                        <div class="vps-mini-metric-top">
                                            <span>CPU</span>
                                            <strong class="mono">{{ MonitorFormat::percentageId($server['cpu_usage']) }}%</strong>
                                        </div>
                                        <div class="progress-track">
                                            <div class="progress-fill" style="width: {{ min(100, $server['cpu_usage']) }}%;"></div>
                                        </div>
                                        <div class="vps-mini-metric-sub mono">Beban prosesor</div>
                                    </div>

                                    <div class="vps-mini-metric {{ $ramTone }}">
                                        <div class="vps-mini-metric-top">
                                            <span>RAM</span>
                                            <strong class="mono">{{ MonitorFormat::percentageId($server['ram_usage']) }}%</strong>
                                        </div>
                                        <div class="progress-track">
                                            <div class="progress-fill" style="width: {{ min(100, $server['ram_usage']) }}%;"></div>
                                        </div>
                                        <div class="vps-mini-metric-sub mono" style="white-space: nowrap;">
                                            {{ !empty($server['ram_total_gb']) ? MonitorFormat::ramUsageLabel($server['ram_usage'], $server['ram_total_gb'], $server['ram_used_gb'] ?? null) : 'Auto-Detect' }}
                                        </div>
                                    </div>

                                    <div class="vps-mini-metric {{ $diskTone }}">
                                        <div class="vps-mini-metric-top">
                                            <span>Disk</span>
                                            <strong class="mono">{{ MonitorFormat::percentageId($server['disk_usage']) }}%</strong>
                                        </div>
                                        <div class="progress-track">
                                            <div class="progress-fill" style="width: {{ min(100, $server['disk_usage']) }}%;"></div>
                                        </div>
                                        <div class="vps-mini-metric-sub mono" style="white-space: nowrap;">
                                            {{ !empty($server['disk_total_gb']) ? MonitorFormat::storageUsageLabel($server['disk_usage'], $server['disk_total_gb'], $server['disk_used_gb'] ?? null, $server['disk_free_gb'] ?? null, true) : 'Auto-Detect' }}
                                        </div>
                                    </div>
                                </div>

                                <div class="vps-row-actions" x-data="{ checkingVps: false }">
                                    <button
                                        type="button"
                                        class="button"
                                        :class="selectedVpsId === '{{ $server['id'] }}' ? 'button-primary' : 'button-outline'"
                                        @click="openCurveDetail({{ $server['id'] }})"
                                    >
                                        <svg aria-hidden="true" class="icon" width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.85" stroke-linecap="round" stroke-linejoin="round">
                                            <path d="M3 17l6-6 4 4 8-8"></path>
                                            <path d="M17 7h4v4"></path>
                                        </svg>
                                        <span x-text="selectedVpsId === '{{ $server['id'] }}' ? 'Detail Dibuka' : 'Detail Pemakaian'">Detail Pemakaian</span>
                                    </button>

                                    @if(!auth()->check() || auth()->user()->isAdmin())
                                        <span class="server-card-actions">
                                            <form
                                                method="POST"
                                                action="{{ route('vps.check', $server['id']) }}"
                                                style="display: contents;"
                                                @submit="checkingVps = true"
                                            >
                                                @csrf
                                                <button
                                                    type="submit"
                                                    class="icon-button"
                                                    title="Cek Resource Server"
                                                    aria-label="Cek Resource Server"
                                                    :disabled="checkingVps"
                                                >
                                                    <svg aria-hidden="true" class="icon" :class="checkingVps ? 'spin-icon' : ''" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round">
                                                        <path d="M19.5 10A7.7 7.7 0 0 0 6 6.5L4 9m0 0V4m0 5h5m-4.5 5A7.7 7.7 0 0 0 18 17.5l2-2.5m0 0v5m0-5h-5"></path>
                                                    </svg>
                                                </button>
                                            </form>

                                            <form
                                                method="POST"
                                                action="{{ route('vps.maintenance', $server['id']) }}"
                                                style="display: contents;"
                                            >
                                                @csrf
                                                @method('PATCH')
                                                <button
                                                    type="submit"
                                                    class="icon-button"
                                                    style="{{ !empty($server['is_maintenance']) ? 'color: var(--warn); border-color: var(--warn);' : '' }}"
                                                    title="{{ !empty($server['is_maintenance']) ? 'Nonaktifkan Mode Maintenance' : 'Aktifkan Mode Maintenance (Bungkam Alert WA)' }}"
                                                    aria-label="Toggle Mode Maintenance"
                                                >
                                                    <svg aria-hidden="true" class="icon" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round">
                                                        <path d="M14.7 6.3a1 1 0 0 0 0 1.4l1.6 1.6a1 1 0 0 0 1.4 0l3.77-3.77a6 6 0 0 1-7.94 7.94l-6.91 6.91a2.12 2.12 0 0 1-3-3l6.91-6.91a6 6 0 0 1 7.94-7.94l-3.76 3.76z"></path>
                                                    </svg>
                                                </button>
                                            </form>

                                            <button
                                                type="button"
                                                class="icon-button"
                                                title="Ubah Server"
                                                aria-label="Ubah Server"
                                                @click="openEdit(@js($server))"
                                            >
                                                <svg aria-hidden="true" class="icon" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round">
                                                    <path d="M16.5 3.5a2.1 2.1 0 0 1 3 3L7 19l-4 1 1-4Z"></path>
                                                </svg>
                                            </button>

                                            <button
                                                type="button"
                                                class="icon-button danger-hover"
                                                title="Hapus Server"
                                                aria-label="Hapus Server"
                                                @click="openDelete(@js($server))"
                                            >
                                                <svg aria-hidden="true" class="icon" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round">
                                                    <path d="M3 6h18m-2 0v14a2 2 0 0 1-2 2H7a2 2 0 0 1-2-2V6m3 0V4a2 2 0 0 1 2-2h4a2 2 0 0 1 2 2v2m-6 5v6m4-6v6"></path>
                                                </svg>
                                            </button>
                                        </span>
                                    @endif
                                </div>
                            </article>
                        @endforeach
                    </div>
                @endif
            </section>

            {{-- Panel Detail Pemakaian Server VPS --}}
            <section
                id="vps-telemetry-panel"
                class="panel vps-telemetry-panel"
                x-show="selectedTelemetry !== null"
                x-cloak
                x-transition.opacity.duration.150ms
                aria-label="Detail pemakaian lengkap server VPS"
            >
                <template x-if="selectedTelemetry !== null">
                    <div class="vps-telemetry-inner">
                        <header class="vps-telemetry-header">
                            <div class="vps-telemetry-title">
                                <span class="server-icon">
                                    <x-server-rack-icon :size="18" />
                                </span>
                                <div>
                                    <div class="vps-row-title-line">
                                        <h2 x-text="'Detail Pemakaian: ' + selectedTelemetry.server.name"></h2>
                                        <span
                                            class="badge"
                                            :class="selectedTelemetry.server.status_meta.tone"
                                            x-text="selectedTelemetry.server.status_meta.label"
                                        ></span>
                                    </div>
                                    <p>
                                        IP <span class="mono" x-text="selectedTelemetry.server.ip_address"></span>
                                        • Terakhir dicek: <span class="mono" x-text="selectedTelemetry.server.formatted_last_checked"></span>
                                    </p>
                                </div>
                            </div>

                            <div class="vps-telemetry-controls">
                                <span class="select-wrap">
                                    <select aria-label="Ganti server VPS" x-model="selectedVpsId">
                                        @foreach($servers as $srv)
                                            <option value="{{ $srv['id'] }}">{{ $srv['name'] }}</option>
                                        @endforeach
                                    </select>
                                    <svg aria-hidden="true" class="icon" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round">
                                        <path d="m6.5 9 5.5 5.5L17.5 9"></path>
                                    </svg>
                                </span>

                                <button
                                    type="button"
                                    class="icon-button"
                                    aria-label="Tutup panel detail pemakaian"
                                    title="Tutup Detail"
                                    @click="closeCurveDetail()"
                                >
                                    <svg aria-hidden="true" class="icon" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.85" stroke-linecap="round" stroke-linejoin="round">
                                        <path d="m6 6 12 12M18 6 6 18"></path>
                                    </svg>
                                </button>
                            </div>
                        </header>

                        {{-- Kotakan Detail Lengkap Server VPS --}}
                        <div class="vps-detail-containers">
                            <article class="vps-detail-box">
                                <h4>Informasi &amp; Konfigurasi Server</h4>
                                <dl class="vps-spec-grid">
                                    <div>
                                        <dt>Nama Server</dt>
                                        <dd x-text="selectedTelemetry.server.name"></dd>
                                    </div>
                                    <div>
                                        <dt>Alamat IP</dt>
                                        <dd class="mono" x-text="selectedTelemetry.server.ip_address"></dd>
                                    </div>
                                    <div>
                                        <dt>Uptime Sistem</dt>
                                        <dd x-text="selectedTelemetry.server.uptime || 'Menunggu pengecekan agent'"></dd>
                                    </div>
                                    <div>
                                        <dt>Kapasitas RAM</dt>
                                        <dd class="mono" x-text="selectedTelemetry.server.ram_total_gb ? formatStorageGb(selectedTelemetry.server.ram_total_gb) : 'Auto-Detect (Menunggu Cek)'"></dd>
                                    </div>
                                    <div>
                                        <dt>Kapasitas Storage</dt>
                                        <dd class="mono" x-text="selectedTelemetry.server.disk_total_gb ? formatStorageGb(selectedTelemetry.server.disk_total_gb) : 'Auto-Detect (Menunggu Cek)'"></dd>
                                    </div>
                                    <div>
                                        <dt>Ambang Peringatan</dt>
                                        <dd class="mono" x-text="selectedTelemetry.server.threshold_percent + '%'"></dd>
                                    </div>
                                    <div>
                                        <dt>Interval Cek</dt>
                                        <dd class="mono" x-text="'Setiap ' + selectedTelemetry.server.check_interval_minutes + ' menit'"></dd>
                                    </div>
                                    <div>
                                        <dt>Status Pemantauan</dt>
                                        <dd x-text="selectedTelemetry.server.is_active ? 'Aktif' : 'Nonaktif'"></dd>
                                    </div>
                                </dl>
                                <div class="vps-endpoint-box">
                                    <span>URL Endpoint Agent</span>
                                    <code class="mono" x-text="selectedTelemetry.server.agent_endpoint_url"></code>
                                </div>
                            </article>

                            <article class="vps-detail-box">
                                <h4>Kondisi Sumber Daya Saat Ini</h4>
                                <div class="vps-resource-tiles">
                                    <div
                                        class="vps-resource-tile"
                                        :class="metricTone(selectedTelemetry.server.cpu_usage, selectedTelemetry.server.threshold_percent)"
                                    >
                                        <div class="vps-tile-head">
                                            <span>CPU Usage</span>
                                            <span class="badge" :class="metricTone(selectedTelemetry.server.cpu_usage, selectedTelemetry.server.threshold_percent)" x-text="metricStatusLabel(selectedTelemetry.server.cpu_usage, selectedTelemetry.server.threshold_percent)"></span>
                                        </div>
                                        <strong class="mono vps-tile-val" x-text="formatPercent(selectedTelemetry.server.cpu_usage)"></strong>
                                        <div class="progress-track">
                                            <div class="progress-fill" :style="'width: ' + Math.min(100, selectedTelemetry.server.cpu_usage) + '%;'"></div>
                                        </div>
                                        <small x-text="'Ambang batas: ' + selectedTelemetry.server.threshold_percent + '%'"></small>
                                    </div>

                                    <div
                                        class="vps-resource-tile"
                                        :class="metricTone(selectedTelemetry.server.ram_usage, selectedTelemetry.server.threshold_percent)"
                                    >
                                        <div class="vps-tile-head">
                                            <span>RAM Usage</span>
                                            <span class="badge" :class="metricTone(selectedTelemetry.server.ram_usage, selectedTelemetry.server.threshold_percent)" x-text="metricStatusLabel(selectedTelemetry.server.ram_usage, selectedTelemetry.server.threshold_percent)"></span>
                                        </div>
                                        <strong class="mono vps-tile-val" x-text="formatRamUsedOfTotal(selectedTelemetry.server.ram_usage, selectedTelemetry.server.ram_total_gb, selectedTelemetry.server.ram_used_gb)"></strong>
                                        <div class="progress-track">
                                            <div class="progress-fill" :style="'width: ' + Math.min(100, selectedTelemetry.server.ram_usage) + '%;'"></div>
                                        </div>
                                        <small x-text="formatMetricRemaining(selectedTelemetry.server.ram_usage, selectedTelemetry.server.ram_total_gb, selectedTelemetry.server.threshold_percent, selectedTelemetry.server.ram_free_gb)"></small>
                                    </div>

                                    <div
                                        class="vps-resource-tile"
                                        :class="metricTone(selectedTelemetry.server.disk_usage, selectedTelemetry.server.threshold_percent)"
                                    >
                                        <div class="vps-tile-head">
                                            <span>Disk Storage</span>
                                            <span class="badge" :class="metricTone(selectedTelemetry.server.disk_usage, selectedTelemetry.server.threshold_percent)" x-text="metricStatusLabel(selectedTelemetry.server.disk_usage, selectedTelemetry.server.threshold_percent)"></span>
                                        </div>
                                        <strong class="mono vps-tile-val" x-text="formatMetricUsedOfTotal(selectedTelemetry.server.disk_usage, selectedTelemetry.server.disk_total_gb, selectedTelemetry.server.disk_used_gb)"></strong>
                                        <div class="progress-track">
                                            <div class="progress-fill" :style="'width: ' + Math.min(100, selectedTelemetry.server.disk_usage) + '%;'"></div>
                                        </div>
                                        <small x-text="formatMetricRemaining(selectedTelemetry.server.disk_usage, selectedTelemetry.server.disk_total_gb, selectedTelemetry.server.threshold_percent, selectedTelemetry.server.disk_free_gb)"></small>
                                    </div>
                                </div>
                            </article>

                            <article class="vps-detail-box vps-incidents-box">
                                <div class="vps-box-head-row">
                                    <h4>Riwayat Insiden &amp; Saran Teknis Server</h4>
                                    <a href="{{ route('logs.index') }}" class="text-link" style="white-space: nowrap; flex-shrink: 0;">Buka Log Insiden &rarr;</a>
                                </div>

                                <template x-if="!selectedTelemetry.recent_incidents || selectedTelemetry.recent_incidents.length === 0">
                                    <div class="vps-clean-note">
                                        <span class="status-dot"></span>
                                        <span>Belum ada insiden tercatat pada server ini. Klik ikon Cek Resource untuk mengambil metrik terbaru.</span>
                                    </div>
                                </template>

                                <template x-if="selectedTelemetry.recent_incidents && selectedTelemetry.recent_incidents.length > 0">
                                    <div class="vps-incident-list">
                                        <template x-for="inc in selectedTelemetry.recent_incidents" :key="inc.id">
                                            <div class="vps-incident-item">
                                                <div class="vps-incident-meta">
                                                    <span class="badge" :class="inc.status === 'resolved' ? 'tone-ok' : 'tone-warn'" x-text="inc.status === 'resolved' ? 'Selesai' : 'Belum Selesai'"></span>
                                                    <span class="mono" x-text="inc.formatted_time_wib"></span>
                                                    <a x-show="inc.status !== 'resolved'" :href="'{{ route('logs.index') }}?inspect=' + inc.id" class="text-link">Debug &rarr;</a>
                                                </div>
                                                <p class="vps-incident-summary" x-text="inc.ai_summary || (inc.status === 'resolved' ? ('Insiden ' + (inc.http_code && inc.http_code !== 'N/A' ? inc.http_code : 'resource server') + ' telah pulih dan kondisi server kembali normal.') : (inc.detail_summary || 'Penggunaan resource server melewati ambang batas.'))"></p>
                                            </div>
                                        </template>
                                    </div>
                                </template>
                            </article>
                        </div>
                    </div>
                </template>
            </section>
        </div>

        {{-- Modal Tambah / Edit Server VPS --}}
        <div
            class="modal-backdrop"
            x-show="openVpsModal"
            x-cloak
            x-transition.opacity.duration.150ms
            @click.self="closeModal()"
        >
            <div
                role="dialog"
                aria-modal="true"
                aria-labelledby="vps-modal-title"
                class="modal modal-compact"
            >
                <form method="POST" :action="formAction" @submit="isSubmitting = true">
                    @csrf
                    <input type="hidden" name="_edit_vps_id" :value="isEdit ? editId : ''" />
                    <template x-if="isEdit">
                        <input type="hidden" name="_method" value="PUT" />
                    </template>

                    <header class="modal-header">
                        <span class="feature-icon tone-accent">
                            <x-server-rack-icon :size="20" />
                        </span>
                        <div>
                            <h2 id="vps-modal-title" x-text="isEdit ? 'Ubah Server VPS' : 'Tambah Server VPS'">
                                Tambah Server VPS
                            </h2>
                            <p>Daftarkan server dan tentukan ambang penggunaan sumber daya.</p>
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

                        <label class="field">
                            <span>Nama Server VPS</span>
                            <input
                                type="text"
                                name="name"
                                required
                                maxlength="64"
                                placeholder="Contoh: VPS-Prod-Ardata-01"
                                x-model="name"
                            />
                        </label>

                        <label class="field">
                            <span>Alamat IP</span>
                            <input
                                type="text"
                                name="ip_address"
                                class="mono"
                                required
                                maxlength="45"
                                autocomplete="off"
                                placeholder="Contoh: 103.145.22.101"
                                x-model="ipAddress"
                            />
                        </label>

                        <label class="field">
                            <span>URL Endpoint Agent Monitoring</span>
                            <input
                                type="url"
                                name="agent_endpoint_url"
                                class="mono"
                                required
                                autocomplete="off"
                                placeholder="https://103.145.22.101:9100/metrics"
                                x-model="agentEndpointUrl"
                            />
                        </label>

                        <label class="field">
                            <span>Bearer Token Agent (Opsional)</span>
                            <input
                                type="password"
                                name="agent_token"
                                class="mono"
                                autocomplete="new-password"
                                placeholder="Kosongkan jika endpoint tidak menggunakan token"
                            />
                            <small>
                                Jika diisi, sistem mengirim header <code>Authorization: Bearer &lt;token&gt;</code> saat mengambil metrik.
                            </small>
                        </label>

                        <label class="field">
                            <span>Ambang Peringatan (%)</span>
                            <input
                                type="number"
                                name="threshold_percent"
                                class="mono"
                                required
                                min="1"
                                max="100"
                                step="1"
                                x-model.number="thresholdPercent"
                            />
                            <small>
                                Berlaku untuk CPU, RAM, dan ruang penyimpanan. Penggunaan di atas 90%
                                tetap ditandai kritis.
                            </small>
                        </label>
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
                            <span x-text="isSubmitting ? 'Menyimpan...' : 'Simpan Server'">Simpan Server</span>
                        </button>
                    </footer>
                </form>
            </div>
        </div>

        {{-- Modal Konfirmasi Hapus Server VPS --}}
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
                    :action="'{{ url('/vps') }}/' + (deleteTarget?.id || '')"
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
                            <h2>Hapus Server VPS</h2>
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
                            Apakah Anda yakin ingin menghapus server
                            <strong x-text="'&quot;' + (deleteTarget?.name || '') + '&quot;'"></strong>
                            (<span class="mono" x-text="deleteTarget?.ip_address || ''"></span>) dari pemantauan?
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
                            <span x-text="isDeleting ? 'Menghapus...' : 'Hapus Server'">Hapus Server</span>
                        </button>
                    </footer>
                </form>
            </div>
        </div>
    </div>
@endsection
