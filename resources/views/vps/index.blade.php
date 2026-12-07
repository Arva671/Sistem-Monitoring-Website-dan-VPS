@extends('layouts.app')

@section('title', 'Server VPS')

@php
    use App\Support\MonitorFormat;

    $alpineConfig = [
        'reopenModal' => $errors->any(),
        'isEdit' => (bool) old('_edit_vps_id'),
        'editId' => old('_edit_vps_id') ? (int) old('_edit_vps_id') : null,
        'storeUrl' => url('/vps'),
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
                <button type="button" class="button button-primary" @click="openCreate()">
                    <svg aria-hidden="true" class="icon" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round">
                        <path d="M12 5v14M5 12h14"></path>
                    </svg>
                    Tambah Server VPS
                </button>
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
                        <p>Status dan pemakaian sumber daya setiap server terdaftar.</p>
                    </div>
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
                                penggunaan CPU, RAM, dan ruang penyimpanan.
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
                    <div class="server-grid">
                        @foreach($servers as $server)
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

                                <div class="uptime" x-data="{ checkingVps: false }">
                                    <svg aria-hidden="true" class="icon" width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round">
                                        <circle cx="12" cy="12" r="8.5"></circle>
                                        <path d="M12 7.5V12l2.8 1.8"></path>
                                    </svg>
                                    <span>{{ $server['uptime'] ? 'Uptime ' . $server['uptime'] : 'Belum dicek' }}</span>

                                    <span class="server-threshold">
                                        Ambang <span class="mono">{{ $server['threshold_percent'] }}%</span>
                                    </span>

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
                                                <svg aria-hidden="true" class="icon" :class="checkingVps ? 'spin-icon' : ''" width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round">
                                                    <path d="M19.5 10A7.7 7.7 0 0 0 6 6.5L4 9m0 0V4m0 5h5m-4.5 5A7.7 7.7 0 0 0 18 17.5l2-2.5m0 0v5m0-5h-5"></path>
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
                                            <svg aria-hidden="true" class="icon" width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round">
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
                                            <svg aria-hidden="true" class="icon" width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round">
                                                <path d="M3 6h18m-2 0v14a2 2 0 0 1-2 2H7a2 2 0 0 1-2-2V6m3 0V4a2 2 0 0 1 2-2h4a2 2 0 0 1 2 2v2m-6 5v6m4-6v6"></path>
                                            </svg>
                                        </button>
                                    </span>
                                </div>
                            </article>
                        @endforeach
                    </div>
                @endif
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
