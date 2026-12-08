@php
    $logVar = $logVar ?? 'selectedLog';
    $closeCall = $closeCall ?? 'closeDrawer()';
@endphp

<aside class="debug-drawer" aria-label="Detail Debugging Teknis">
    <div class="drawer-body">
        <div class="drawer-top">
            <span class="feature-icon tone-accent">
                <svg aria-hidden="true" class="icon" width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.85" stroke-linecap="round" stroke-linejoin="round">
                    <polyline points="4 17 10 11 4 5"></polyline>
                    <line x1="12" y1="19" x2="20" y2="19"></line>
                </svg>
            </span>
            <h2>Detail Debugging Teknis</h2>
            <button
                type="button"
                class="icon-button"
                aria-label="Tutup detail"
                title="Tutup detail"
                @click="{{ $closeCall }}"
            >
                <svg aria-hidden="true" class="icon" width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round">
                    <path d="m6 6 12 12M18 6 6 18"></path>
                </svg>
            </button>
        </div>

        <div class="drawer-header">
            <span class="badge" :class="{{ $logVar }}?.category_tone || 'tone-danger'">
                <span class="status-dot"></span>
                <span x-text="{{ $logVar }}?.category_label || 'Insiden'"></span>
            </span>
            <h3 x-text="{{ $logVar }}?.target_name || '-'"></h3>
            <p class="mono">
                <svg aria-hidden="true" class="icon" width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round">
                    <circle cx="12" cy="12" r="8.5"></circle>
                    <path d="M12 7.5V12l2.8 1.8"></path>
                </svg>
                <span x-text="{{ $logVar }}?.formatted_occurred_drawer || 'Belum pernah dicek'"></span>
            </p>
        </div>

        <div class="metrics-strip">
            <div :class="{{ $logVar }}?.http_is_error ? 'tone-danger' : ''">
                <span>Kode HTTP</span>
                <strong class="mono" x-text="{{ $logVar }}?.http_code || 'N/A'"></strong>
            </div>
            <div>
                <span>Response Time</span>
                <strong class="mono" x-text="{{ $logVar }}?.formatted_response_time || 'N/A'"></strong>
            </div>
            <div :class="{{ $logVar }}?.wa_sent ? 'tone-ok' : 'tone-neutral'">
                <span>Notifikasi WA</span>
                <strong x-text="{{ $logVar }}?.wa_sent ? 'Terkirim via Fonnte' : 'Belum Terkirim'"></strong>
            </div>
        </div>

        <section class="comparison" x-show="{{ $logVar }}?.category === 'redirect_detected'" x-cloak>
            <h4>
                <svg aria-hidden="true" class="icon" width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round">
                    <circle cx="12" cy="12" r="8.5"></circle>
                    <path d="M3.5 12h17M12 3.5a13 13 0 0 1 0 17 13 13 0 0 1 0-17Z"></path>
                </svg>
                Perbandingan URL (Deteksi Redirect)
            </h4>
            <p>URL Awal (Target Valid)</p>
            <code class="tone-ok" x-text="{{ $logVar }}?.initial_url || '-'"></code>

            <div class="redirect-label">
                <svg aria-hidden="true" class="icon" width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round">
                    <path d="M12 5v14m-5-5 5 5 5-5"></path>
                </svg>
                Dialihkan secara tidak sah ke:
            </div>

            <p>URL Tujuan Redirect (Asing)</p>
            <code class="tone-danger" x-text="{{ $logVar }}?.redirect_url || '-'"></code>
        </section>

        <section class="ai-diagnosis" x-show="{{ $logVar }}?.id" x-cloak>
            <div class="ai-diagnosis-header">
                <div class="ai-diagnosis-title">
                    <svg aria-hidden="true" class="icon" width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round">
                        <path d="M12 3l1.9 4.5L18.5 9.4l-4.6 1.9L12 15.8l-1.9-4.5L5.5 9.4l4.6-1.9Z"></path>
                        <path d="M5 17l.8 1.8L7.6 19.6 5.8 20.4 5 22.2l-.8-1.8-1.8-.8 1.8-.8Z"></path>
                        <path d="M19 3l.7 1.4L21 5l-1.3.6L19 7l-.7-1.4L17 5l1.3-.6Z"></path>
                    </svg>
                    <div>
                        <h4>Diagnosa AI Otomatis</h4>
                        <span
                            class="mono"
                            x-show="{{ $logVar }}?.formatted_ai_analyzed_at"
                            x-text="'Dianalisa ' + ({{ $logVar }}?.formatted_ai_analyzed_at || '')"
                        ></span>
                    </div>
                </div>

                <button
                    type="button"
                    class="ai-action-button"
                    :disabled="isAnalyzing"
                    :aria-busy="isAnalyzing ? 'true' : 'false'"
                    @click="analyzeAiLog()"
                >
                    <svg aria-hidden="true" class="icon" :class="isAnalyzing ? 'spin-icon' : ''" width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.85" stroke-linecap="round" stroke-linejoin="round">
                        <path d="M19.5 10A7.7 7.7 0 0 0 6 6.5L4 9m0 0V4m0 5h5m-4.5 5A7.7 7.7 0 0 0 18 17.5l2-2.5m0 0v5m0-5h-5"></path>
                    </svg>
                    <span
                        x-text="isAnalyzing ? 'Menganalisa...' : ({{ $logVar }}?.ai_summary ? 'Analisa Ulang' : 'Analisa AI')"
                    >Analisa AI</span>
                </button>
            </div>

            <div class="ai-diagnosis-body" x-show="{{ $logVar }}?.ai_summary">
                <p x-text="{{ $logVar }}?.ai_summary || ''"></p>
            </div>

            <p class="ai-diagnosis-empty" x-show="!{{ $logVar }}?.ai_summary">
                Belum ada hasil analisa AI untuk insiden ini. Klik <strong>Analisa AI</strong> untuk mendapatkan perkiraan penyebab dan langkah perbaikan cepat.
            </p>
        </section>

        <section class="terminal">
            <h4>
                <svg aria-hidden="true" class="icon" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.85" stroke-linecap="round" stroke-linejoin="round">
                    <polyline points="4 17 10 11 4 5"></polyline>
                    <line x1="12" y1="19" x2="20" y2="19"></line>
                </svg>
                Log Teknis
                <span aria-hidden="true">
                    <i></i>
                    <i></i>
                    <i></i>
                </span>
            </h4>
            <div class="terminal-content mono">
                <template x-for="(line, idx) in ({{ $logVar }}?.technical_log_lines || [])" :key="idx">
                    <div>
                        <span x-text="String(idx + 1).padStart(2, '0')"></span>
                        <code x-text="line"></code>
                    </div>
                </template>
            </div>
        </section>
    </div>

    <footer class="drawer-footer">
        <template x-if="{{ $logVar }}?.id">
            <form
                method="POST"
                :action="'/logs/' + {{ $logVar }}.id + '/resolve'"
                @submit="isResolving = true"
            >
                @csrf
                @method('PATCH')
                <button
                    type="submit"
                    class="button button-primary"
                    :disabled="{{ $logVar }}?.status === 'resolved' || isResolving"
                    :aria-busy="isResolving ? 'true' : 'false'"
                >
                    <svg aria-hidden="true" class="icon" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round">
                        <path d="m5 12 4.5 4.5L19 7"></path>
                    </svg>
                    <span x-text="{{ $logVar }}?.status === 'resolved' ? 'Selesai' : (isResolving ? 'Memproses...' : 'Tandai Selesai')"></span>
                </button>
            </form>
        </template>

        <template x-if="{{ $logVar }}?.target_id">
            <form
                method="POST"
                :action="{{ $logVar }}.target_type === 'vps' ? ('/vps/' + {{ $logVar }}.target_id + '/check') : ('/websites/' + {{ $logVar }}.target_id + '/check')"
                @submit="isRechecking = true"
            >
                @csrf
                <button
                    type="submit"
                    class="button button-outline"
                    :disabled="isRechecking"
                    :aria-busy="isRechecking ? 'true' : 'false'"
                >
                    <svg aria-hidden="true" class="icon" :class="isRechecking ? 'spin-icon' : ''" width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round">
                        <path d="M19.5 10A7.7 7.7 0 0 0 6 6.5L4 9m0 0V4m0 5h5m-4.5 5A7.7 7.7 0 0 0 18 17.5l2-2.5m0 0v5m0-5h-5"></path>
                    </svg>
                    <span x-text="isRechecking ? 'Memeriksa Target...' : 'Cek Ulang Target'"></span>
                </button>
            </form>
        </template>
    </footer>
</aside>
