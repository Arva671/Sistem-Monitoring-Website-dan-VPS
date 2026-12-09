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

            <x-auto-refresh-toggle />

            @if(!auth()->check() || auth()->user()->isAdmin())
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
            @endif
        </div>
    </header>

    <div class="workspace-content dashboard-content">
        @php
            $webTotal = (int) $kpis['total_websites'];
            $onlinePctLabel = MonitorFormat::percentageId($kpis['online_percentage']) . '%';
            $incidentTotal = (int) collect($donuts['incident'])->sum('count');
        @endphp

        <section aria-label="Distribusi status pemantauan">
            <div class="donut-grid">
                <x-donut-chart
                    title="Status Website"
                    subtitle="Kondisi seluruh target website yang dipantau"
                    :segments="$donuts['website']"
                    :center-value="$webTotal > 0 ? $onlinePctLabel : '0'"
                    :center-label="$webTotal > 0 ? 'Online' : 'Website'"
                    aria-label="Diagram lingkaran status website: {{ $webTotal }} website terdaftar"
                    :footer-text="$webTotal . ' website terdaftar'"
                    :footer-href="route('websites.index')"
                    footer-label="Kelola Website"
                />

                <x-donut-chart
                    title="Kesehatan Server VPS"
                    subtitle="Status sumber daya CPU, RAM, dan Disk"
                    :segments="$donuts['vps']"
                    :center-value="(string) $kpis['total_vps']"
                    center-label="Server"
                    aria-label="Diagram lingkaran kesehatan server VPS: {{ $kpis['total_vps'] }} server terdaftar"
                    :footer-text="$kpis['total_vps'] > 0 ? $kpis['total_vps'] . ' server aktif dipantau' : 'Belum ada server VPS terdaftar'"
                    :footer-href="route('vps.index')"
                    :footer-label="$kpis['total_vps'] > 0 ? 'Kelola Server VPS' : 'Daftarkan Server VPS'"
                />

                <x-donut-chart
                    title="Insiden Aktif per Kategori"
                    subtitle="Gangguan yang belum ditandai selesai"
                    :segments="$donuts['incident']"
                    :center-value="(string) $incidentTotal"
                    center-label="Insiden"
                    aria-label="Diagram lingkaran insiden aktif: {{ $incidentTotal }} insiden belum selesai"
                    :footer-text="$incidentTotal > 0 ? $incidentTotal . ' insiden perlu ditangani' : 'Tidak ada insiden aktif'"
                    :footer-href="route('logs.index', ['status' => 'unresolved'])"
                    footer-label="Lihat Log"
                />
            </div>
        </section>

        <section aria-label="Ringkasan SEO dan Live Indexing">
            <header class="section-header" style="margin-bottom: 10px;">
                <div>
                    <h2>Ringkasan SEO &amp; Live Indexing</h2>
                    <p>Status keterindeksan URL, meta robots, dan deteksi de-index Google pada {{ $seoSummary['total'] }} website</p>
                </div>
                <a class="text-link" href="{{ route('seo.index') }}">
                    Kelola SEO &amp; Indexing
                    <svg aria-hidden="true" class="icon" width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.85" stroke-linecap="round" stroke-linejoin="round">
                        <path d="M4.5 12h14m-5-5 5 5-5 5"></path>
                    </svg>
                </a>
            </header>

            <div class="panel server-summary">
                <div class="tone-accent">
                    <span>
                        <span class="status-dot"></span>
                        Website Diaudit
                    </span>
                    <strong class="mono">{{ $seoSummary['audited'] }} / {{ $seoSummary['total'] }}</strong>
                </div>

                <div class="tone-ok">
                    <span>
                        <span class="status-dot"></span>
                        URL Terindeks / Aman
                    </span>
                    <strong class="mono">{{ $seoSummary['indexed'] > 0 ? $seoSummary['indexed'] : $seoSummary['healthy'] }}</strong>
                </div>

                <div class="tone-warn">
                    <span>
                        <span class="status-dot"></span>
                        Diblokir Teknis
                    </span>
                    <strong class="mono">{{ $seoSummary['blocked'] }}</strong>
                </div>

                <div class="tone-danger">
                    <span>
                        <span class="status-dot"></span>
                        De-Index Google
                    </span>
                    <strong class="mono">{{ $seoSummary['deindexed'] }}</strong>
                </div>
            </div>
        </section>

        <section aria-label="Ringkasan pemantauan">
            <div class="dashboard-analytics-grid" x-data="dashboardOverview(@js($dashboardAnalytics))">
                {{-- Kolom Kiri: Diagram Batang Interaktif --}}
                <article class="panel chart-panel">
                    <div class="chart-panel-head">
                        <div>
                            <h3>Statistik Target &amp; Status</h3>
                            <p>Klik salah satu batang diagram untuk melihat detail target dan saran perbaikan.</p>
                        </div>
                        <span class="badge tone-neutral" x-show="selectedBar === null">
                            Menunggu Pilihan
                        </span>
                        <span
                            class="badge"
                            :class="selectedBar ? 'tone-' + selectedBar.tone : 'tone-neutral'"
                            x-show="selectedBar !== null"
                            x-cloak
                            x-text="selectedBar ? selectedBar.label : ''"
                        ></span>
                    </div>

                    <div class="bar-chart" role="group" aria-label="Diagram batang ringkasan pemantauan">
                        <div class="bar-plot">
                            <div class="bar-yaxis" aria-hidden="true">
                                <div class="bar-yaxis-inner">
                                    <template x-for="tick in axisTicks" :key="'y' + tick">
                                        <span x-text="tick"></span>
                                    </template>
                                </div>
                            </div>

                            <div class="bar-plot-area">
                                <div class="bar-gridlines" aria-hidden="true">
                                    <template x-for="tick in axisTicks" :key="'g' + tick">
                                        <span></span>
                                    </template>
                                </div>

                                <div class="bar-columns">
                                    <template x-for="bar in bars" :key="bar.key">
                                        <button
                                            type="button"
                                            class="bar-col"
                                            :class="{
                                                'is-selected': selectedBarKey === bar.key,
                                                'is-dimmed': selectedBarKey !== null && selectedBarKey !== bar.key
                                            }"
                                            :aria-pressed="selectedBarKey === bar.key ? 'true' : 'false'"
                                            :aria-label="bar.label + ': ' + bar.count"
                                            :title="bar.label + ': ' + bar.count"
                                            @click="selectBar(bar.key)"
                                        >
                                            <span
                                                class="bar-shape"
                                                :class="Number(bar.count) === 0 ? 'is-zero' : ''"
                                                :style="'height: ' + barHeightPercent(bar.count) + '%; --bar-color: ' + bar.color + '; --bar-soft: ' + bar.color_soft + ';'"
                                            >
                                                <span class="bar-value" x-text="bar.count"></span>
                                            </span>
                                        </button>
                                    </template>
                                </div>
                            </div>
                        </div>

                        <div class="bar-xlabels">
                            <template x-for="bar in bars" :key="'x' + bar.key">
                                <button
                                    type="button"
                                    class="bar-xlabel"
                                    :class="selectedBarKey === bar.key ? 'is-selected' : ''"
                                    :style="'--label-color: ' + bar.color"
                                    :title="bar.label + ' — ' + bar.subtitle"
                                    @click="selectBar(bar.key)"
                                >
                                    <strong x-text="bar.label"></strong>
                                    <small x-text="bar.subtitle"></small>
                                </button>
                            </template>
                        </div>
                    </div>

                    <footer class="chart-panel-foot">
                        <span>
                            <svg aria-hidden="true" class="icon" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round">
                                <circle cx="12" cy="12" r="9"></circle>
                                <path d="M12 10v6m0-9h.01"></path>
                            </svg>
                            Klik batang atau label kategori untuk menampilkan detail target dan saran AI.
                        </span>
                    </footer>
                </article>

                {{-- Kolom Kanan: Detail Masalah (Atas) & Saran AI (Bawah) --}}
                <div class="analytics-detail-stack">
                    <article class="panel problem-detail-card">
                        <header class="detail-card-head">
                            <div>
                                <h3>Detail Masalah &amp; Target</h3>
                                <p x-text="selectedBar ? (selectedBar.label + ' • ' + selectedTargets.length + ' target ditemukan') : 'Klik diagram batang di sebelah kiri untuk melihat detail.'"></p>
                            </div>
                            <span
                                class="badge mono"
                                :class="selectedBar ? 'tone-' + selectedBar.tone : 'tone-neutral'"
                                x-text="selectedBar ? selectedTargets.length + ' Target' : 'Belum Dipilih'"
                            >Belum Dipilih</span>
                        </header>

                        <template x-if="selectedBar === null">
                            <div class="analytics-prompt-box">
                                <span class="empty-icon">
                                    <svg aria-hidden="true" class="icon" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round">
                                        <path d="M4 20h16"></path>
                                        <rect x="5" y="10" width="3.5" height="7" rx="1"></rect>
                                        <rect x="10.25" y="6" width="3.5" height="11" rx="1"></rect>
                                        <rect x="15.5" y="12" width="3.5" height="5" rx="1"></rect>
                                    </svg>
                                </span>
                                <strong>Pilih Batang Diagram Terlebih Dahulu</strong>
                                <p>
                                    Klik salah satu batang diagram di sebelah kiri (misalnya
                                    <em>Website Bermasalah</em> atau <em>Server VPS Warning</em>) untuk
                                    menampilkan daftar target dalam bentuk bubble dan penjelasan masalahnya.
                                </p>
                            </div>
                        </template>

                        <template x-if="selectedBar !== null && selectedTargets.length === 0">
                            <div class="analytics-prompt-box">
                                <span class="empty-icon">
                                    <svg aria-hidden="true" class="icon" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round">
                                        <circle cx="12" cy="12" r="8.5"></circle>
                                        <path d="m8.5 12 2.3 2.3 4.7-4.8"></path>
                                    </svg>
                                </span>
                                <strong x-text="'Belum ada data pada ' + selectedBar.label"></strong>
                                <p>
                                    Saat ini tidak terdapat target pada kategori ini. Tambahkan target
                                    monitoring atau jalankan pengecekan ulang untuk memperbarui data.
                                </p>
                            </div>
                        </template>

                        <template x-if="selectedBar !== null && selectedTargets.length > 0">
                            <div class="target-detail-wrap">
                                <div class="target-bubble-list" role="list" aria-label="Daftar target">
                                    <template x-for="item in selectedTargets" :key="item.key">
                                        <button
                                            type="button"
                                            class="target-bubble"
                                            :class="[item.status_tone, selectedTarget && selectedTarget.key === item.key ? 'is-active' : '']"
                                            @click="selectTarget(item)"
                                        >
                                            <span class="status-dot"></span>
                                            <span x-text="item.name"></span>
                                        </button>
                                    </template>
                                </div>

                                <template x-if="selectedTarget !== null">
                                    <div class="target-reason-box">
                                        <div class="target-reason-top">
                                            <div>
                                                <strong x-text="selectedTarget.name"></strong>
                                                <span class="mono" x-text="selectedTarget.subtitle"></span>
                                            </div>
                                            <span class="badge" :class="selectedTarget.status_tone" x-text="selectedTarget.status_label"></span>
                                        </div>
                                        <p x-text="selectedTarget.problem_reason"></p>
                                        <div class="target-reason-actions">
                                            <a :href="selectedTarget.detail_url" class="text-link">
                                                <span x-text="selectedTarget.detail_cta"></span>
                                                <svg aria-hidden="true" class="icon" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.85" stroke-linecap="round" stroke-linejoin="round">
                                                    <path d="M4.5 12h14m-5-5 5 5-5 5"></path>
                                                </svg>
                                            </a>
                                        </div>
                                    </div>
                                </template>
                            </div>
                        </template>
                    </article>

                    <article class="panel ai-suggestion-card">
                        <header class="ai-diagnosis-header">
                            <div class="ai-diagnosis-title">
                                <svg aria-hidden="true" class="icon" width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round">
                                    <path d="M12 3l1.9 4.8L19 9.7l-5.1 1.9L12 16.5l-1.9-4.9L5 9.7l5.1-1.9L12 3z"></path>
                                    <path d="M19 15l.9 2.1L22 18l-2.1.9L19 21l-.9-2.1L16 18l2.1-.9L19 15z"></path>
                                </svg>
                                <div>
                                    <h4>Saran AI</h4>
                                    <span x-text="selectedTarget ? ('Rekomendasi untuk ' + selectedTarget.name + (hasRealAiSummary ? ' • Hasil Analisa AI' : ' • Panduan Penanganan')) : 'Rekomendasi tindakan website & resource VPS'"></span>
                                </div>
                            </div>
                            <button
                                type="button"
                                class="ai-action-button"
                                x-show="selectedTarget && selectedTarget.error_log_id"
                                x-cloak
                                :disabled="Boolean(aiAnalyzingId)"
                                @click="analyzeSelectedTarget()"
                            >
                                <svg aria-hidden="true" class="icon" :class="aiAnalyzingId ? 'spin-icon' : ''" width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.85" stroke-linecap="round" stroke-linejoin="round">
                                    <path d="M19.5 10A7.7 7.7 0 0 0 6 6.5L4 9m0 0V4m0 5h5m-4.5 5A7.7 7.7 0 0 0 18 17.5l2-2.5m0 0v5m0-5h-5"></path>
                                </svg>
                                <span x-text="aiAnalyzingId ? 'Menganalisa...' : (hasRealAiSummary ? 'Analisa Ulang' : 'Analisa dengan AI')"></span>
                            </button>
                        </header>

                        <div class="ai-suggestion-body">
                            <p x-text="currentAiText"></p>
                        </div>
                    </article>
                </div>
            </div>
        </section>

        <section
            class="panel ai-correlation-panel"
            x-data="incidentCorrelationPanel(@js($incidentCorrelation), '{{ route('dashboard.correlate') }}')"
        >
            <header class="ai-correlation-head">
                <div class="ai-diagnosis-title">
                    <svg aria-hidden="true" class="icon" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round">
                        <circle cx="6" cy="6" r="3"></circle>
                        <circle cx="18" cy="6" r="3"></circle>
                        <circle cx="12" cy="18" r="3"></circle>
                        <path d="M8.5 7.5 11 15"></path>
                        <path d="M15.5 7.5 13 15"></path>
                        <path d="M9 6h6"></path>
                    </svg>
                    <div>
                        <div class="ai-correlation-title-row">
                            <h2>Korelasi Insiden Lintas Target (AI)</h2>
                            <span
                                class="badge mono"
                                :class="correlation.active_count >= 2 ? (correlation.has_correlation ? 'tone-danger' : 'tone-warn') : 'tone-ok'"
                                x-text="correlation.active_count + ' Insiden Aktif'"
                            >{{ $incidentCorrelation['active_count'] }} Insiden Aktif</span>
                        </div>
                        <p x-text="correlation.analyzed_at ? ('Terakhir dianalisa ' + correlation.analyzed_at + (correlation.cached ? ' (Cache)' : '')) : 'Analisa otomatis hubungan antar gangguan Website &amp; VPS yang terjadi bersamaan'"></p>
                    </div>
                </div>

                <button
                    type="button"
                    class="ai-action-button"
                    :disabled="isLoading || correlation.active_count < 2"
                    @click="analyzeCorrelation()"
                >
                    <svg aria-hidden="true" class="icon" :class="isLoading ? 'spin-icon' : ''" width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.85" stroke-linecap="round" stroke-linejoin="round">
                        <path d="M19.5 10A7.7 7.7 0 0 0 6 6.5L4 9m0 0V4m0 5h5m-4.5 5A7.7 7.7 0 0 0 18 17.5l2-2.5m0 0v5m0-5h-5"></path>
                    </svg>
                    <span x-text="isLoading ? 'Mengkorelasikan...' : (correlation.has_correlation ? 'Analisa Ulang Korelasi' : 'Analisa Korelasi AI')">Analisa Korelasi AI</span>
                </button>
            </header>

            <div class="ai-correlation-body" x-show="correlation.has_correlation" x-cloak>
                <div class="ai-correlation-summary">
                    <strong x-text="correlation.title"></strong>
                    <p x-text="correlation.root_cause"></p>
                    <div class="ai-correlation-targets" x-show="Array.isArray(correlation.affected_targets) && correlation.affected_targets.length > 0">
                        <span class="ai-correlation-label">Target Terdampak:</span>
                        <template x-for="target in correlation.affected_targets" :key="target">
                            <span class="badge tone-neutral mono" x-text="target"></span>
                        </template>
                    </div>
                </div>
                <div class="ai-correlation-steps" x-show="Array.isArray(correlation.priority_steps) && correlation.priority_steps.length > 0">
                    <span class="ai-correlation-label">Prioritas Penanganan Cepat:</span>
                    <ol>
                        <template x-for="(step, idx) in correlation.priority_steps" :key="idx">
                            <li x-text="step"></li>
                        </template>
                    </ol>
                </div>
            </div>

            <div class="ai-correlation-empty" x-show="!correlation.has_correlation">
                <p x-text="correlation.message">{{ $incidentCorrelation['message'] }}</p>
            </div>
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
