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

        <section class="comparison" x-show="{{ $logVar }}?.seo_detail" x-cloak>
            <h4>
                <svg aria-hidden="true" class="icon" width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round">
                    <circle cx="11" cy="11" r="7"></circle>
                    <path d="m20 20-3.5-3.5"></path>
                    <path d="M8.5 11.2 10.2 13l3.3-3.6"></path>
                </svg>
                Detail Audit SEO &amp; Live Indexing
            </h4>

            <div style="display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 8px; margin-bottom: 10px; font-size: 11.5px;">
                <div>
                    <span style="color: var(--muted); display: block;">Status Indexing</span>
                    <strong class="mono" x-text="{{ $logVar }}?.seo_detail?.index_status || 'pending'"></strong>
                </div>
                <div>
                    <span style="color: var(--muted); display: block;">Metode Verifikasi</span>
                    <strong class="mono" x-text="{{ $logVar }}?.seo_detail?.method_used === 'gsc_api' ? 'GSC Resmi' : ({{ $logVar }}?.seo_detail?.method_used === 'serper' ? 'Indikatif SERP (site:)' : 'Pra-Audit Teknis')"></strong>
                </div>
                <div>
                    <span style="color: var(--muted); display: block;">HTTP / Redirect</span>
                    <strong class="mono" x-text="({{ $logVar }}?.seo_detail?.http_status || 'N/A') + ({{ $logVar }}?.seo_detail?.is_redirected ? ' (' + {{ $logVar }}?.seo_detail?.redirect_hops + ' hop)' : '')"></strong>
                </div>
                <div>
                    <span style="color: var(--muted); display: block;">robots.txt</span>
                    <strong class="mono" x-text="{{ $logVar }}?.seo_detail?.robots_allowed === false ? 'Diblokir (Disallow)' : ({{ $logVar }}?.seo_detail?.robots_allowed === true ? 'Diizinkan' : 'Menunggu')"></strong>
                </div>
                <div>
                    <span style="color: var(--muted); display: block;">Meta Robots / X-Robots</span>
                    <strong class="mono" x-text="{{ $logVar }}?.seo_detail?.meta_robots || '-'"></strong>
                </div>
                <div>
                    <span style="color: var(--muted); display: block;">Last Crawl (GSC)</span>
                    <strong class="mono" x-text="{{ $logVar }}?.seo_detail?.last_crawl_time || '-'"></strong>
                </div>
            </div>

            <p>Target URL</p>
            <code class="mono" x-text="{{ $logVar }}?.seo_detail?.target_url || '-'"></code>

            <template x-if="{{ $logVar }}?.seo_detail?.is_redirected">
                <div>
                    <p>Final URL (Setelah Redirect)</p>
                    <code class="mono" x-text="{{ $logVar }}?.seo_detail?.final_url || '-'"></code>
                </div>
            </template>

            <p>HTML Canonical (<span x-text="{{ $logVar }}?.seo_detail?.canonical_status || 'pending'"></span>)</p>
            <code class="mono" x-text="{{ $logVar }}?.seo_detail?.html_canonical || 'Tidak ada tag canonical'"></code>

            <template x-if="{{ $logVar }}?.seo_detail?.google_canonical || {{ $logVar }}?.seo_detail?.user_canonical">
                <div>
                    <p>GSC Google Canonical / User Canonical</p>
                    <code class="mono" x-text="({{ $logVar }}?.seo_detail?.google_canonical || '-') + ' | ' + ({{ $logVar }}?.seo_detail?.user_canonical || '-')"></code>
                </div>
            </template>

            <template x-if="{{ $logVar }}?.seo_detail?.coverage_state">
                <div>
                    <p>Coverage State (GSC)</p>
                    <code class="mono" x-text="{{ $logVar }}?.seo_detail?.coverage_state"></code>
                </div>
            </template>

            <template x-if="{{ $logVar }}?.seo_detail?.title !== null">
                <div style="margin-top: 6px; font-size: 11.5px; color: var(--body);">
                    <strong>&lt;title&gt;:</strong> <span x-text="{{ $logVar }}?.seo_detail?.title || '(Kosong)'"></span>
                    • <strong>Meta Desc:</strong> <span x-text="{{ $logVar }}?.seo_detail?.has_meta_description ? 'Ada' : 'Kosong'"></span>
                </div>
            </template>

            <template x-if="{{ $logVar }}?.seo_detail?.recommended_action">
                <div style="margin-top: 8px; padding: 8px 10px; border-radius: 8px; background: #f3faf9; font-size: 11.5px; line-height: 1.5;">
                    <strong>Rekomendasi Perbaikan:</strong>
                    <span x-text="{{ $logVar }}?.seo_detail?.recommended_action"></span>
                </div>
            </template>

            <template x-if="({{ $logVar }}?.seo_detail?.sitemap_urls || []).length > 0">
                <div style="margin-top: 10px;">
                    <p>Daftar URL Sitemap / Terdaftar (<span class="mono" x-text="{{ $logVar }}?.seo_detail?.total_urls_count || 0"></span> URL)</p>
                    <div style="display: grid; gap: 6px; margin-top: 4px;">
                        <template x-for="u in {{ $logVar }}.seo_detail.sitemap_urls" :key="u.id">
                            <div style="display: flex; align-items: center; justify-content: space-between; gap: 8px; padding: 6px 8px; border: 1px solid var(--line-soft); border-radius: 7px; font-size: 11px;">
                                <div style="min-width: 0; overflow: hidden; text-overflow: ellipsis; white-space: nowrap;">
                                    <span class="mono" x-text="u.url" :title="u.url"></span>
                                </div>
                                <div style="display: flex; align-items: center; gap: 6px; flex-shrink: 0;">
                                    <span class="badge tone-neutral" style="font-size: 10px;" x-text="u.index_status"></span>
                                    <form method="POST" :action="u.check_url" style="display: inline;">
                                        @csrf
                                        <button type="submit" class="button button-outline" style="padding: 2px 7px; font-size: 10px;">Cek</button>
                                    </form>
                                </div>
                            </div>
                        </template>
                    </div>
                </div>
            </template>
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
