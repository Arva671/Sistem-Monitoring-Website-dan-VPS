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
            <h2 x-text="{{ $logVar }}?.seo_detail ? 'Detail Audit SEO & Teknis' : 'Detail Debugging Teknis'">Detail Debugging Teknis</h2>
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

        {{-- 4-Tab Panel Audit SEO (khusus kategori Live + Indexing) --}}
        <section class="comparison" x-show="{{ $logVar }}?.seo_detail" x-cloak style="gap: 10px;">
            <div class="seo-tab-bar" role="tablist" aria-label="Kategori Audit SEO">
                <button
                    type="button"
                    role="tab"
                    :class="(typeof seoTab !== 'undefined' ? seoTab : 'indexability') === 'indexability' ? 'is-active' : ''"
                    @click="if (typeof seoTab !== 'undefined') seoTab = 'indexability'"
                >
                    Indexability
                </button>
                <button
                    type="button"
                    role="tab"
                    :class="(typeof seoTab !== 'undefined' ? seoTab : 'indexability') === 'robots_ai' ? 'is-active' : ''"
                    @click="if (typeof seoTab !== 'undefined') seoTab = 'robots_ai'"
                >
                    Robots &amp; AI
                </button>
                <button
                    type="button"
                    role="tab"
                    :class="(typeof seoTab !== 'undefined' ? seoTab : 'indexability') === 'gsc_trends' ? 'is-active' : ''"
                    @click="if (typeof seoTab !== 'undefined') seoTab = 'gsc_trends'"
                >
                    Tren GSC
                </button>
                <button
                    type="button"
                    role="tab"
                    :class="(typeof seoTab !== 'undefined' ? seoTab : 'indexability') === 'cwv' ? 'is-active' : ''"
                    @click="if (typeof seoTab !== 'undefined') seoTab = 'cwv'"
                >
                    Web Vitals
                </button>
            </div>

            {{-- TAB 1: Indexability & Canonical --}}
            <div x-show="(typeof seoTab === 'undefined' || seoTab === 'indexability')" style="display: grid; gap: 8px;">
                <div style="display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 8px; font-size: 11.5px;">
                    <div>
                        <span style="color: var(--muted); display: block;">Status Indexing</span>
                        <strong class="mono" x-text="{{ $logVar }}?.seo_detail?.index_status || 'pending'"></strong>
                    </div>
                    <div>
                        <span style="color: var(--muted); display: block;">Metode Verifikasi</span>
                        <strong class="mono" x-text="{{ $logVar }}?.seo_detail?.method_used === 'gsc_api' ? 'GSC Resmi' : ({{ $logVar }}?.seo_detail?.method_used === 'serper' ? 'Indikatif SERP (site:)' : 'Pra-Audit Teknis')"></strong>
                    </div>
                    <div>
                        <span style="color: var(--muted); display: block;">HTTP &amp; Redirect</span>
                        <strong class="mono" x-text="({{ $logVar }}?.seo_detail?.http_status || 'N/A') + ({{ $logVar }}?.seo_detail?.is_redirected ? ' (' + {{ $logVar }}?.seo_detail?.redirect_hops + ' hop)' : '')"></strong>
                    </div>
                    <div>
                        <span style="color: var(--muted); display: block;">Last Crawl (GSC)</span>
                        <strong class="mono" x-text="{{ $logVar }}?.seo_detail?.last_crawl_time || '-'"></strong>
                    </div>
                </div>

                <div>
                    <p style="margin-bottom: 4px;">Directives &amp; Headers</p>
                    <div style="display: flex; flex-wrap: wrap; gap: 4px;">
                        <span class="badge tone-neutral" x-text="'Meta: ' + ({{ $logVar }}?.seo_detail?.meta_robots || '-')"></span>
                        <template x-if="{{ $logVar }}?.seo_detail?.header_robots">
                            <span class="badge tone-warn" x-text="'X-Robots: ' + {{ $logVar }}.seo_detail.header_robots"></span>
                        </template>
                        <template x-if="{{ $logVar }}?.seo_detail?.has_noarchive">
                            <span class="badge tone-neutral">noarchive</span>
                        </template>
                        <template x-if="{{ $logVar }}?.seo_detail?.has_nosnippet">
                            <span class="badge tone-neutral">nosnippet</span>
                        </template>
                    </div>
                </div>

                <template x-if="({{ $logVar }}?.seo_detail?.redirect_chain || []).length > 1">
                    <div>
                        <p>Rantai Redirect</p>
                        <div style="display: grid; gap: 4px; font-size: 10.5px;">
                            <template x-for="hop in {{ $logVar }}.seo_detail.redirect_chain" :key="hop.step">
                                <code class="tone-neutral" x-text="'#' + hop.step + ' [' + hop.status + '] ' + hop.url"></code>
                            </template>
                        </div>
                    </div>
                </template>

                <p>Target URL</p>
                <code class="mono" x-text="{{ $logVar }}?.seo_detail?.target_url || '-'"></code>

                <p>HTML Canonical (<span x-text="{{ $logVar }}?.seo_detail?.canonical_status || 'pending'"></span>)</p>
                <code
                    class="mono"
                    :class="{{ $logVar }}?.seo_detail?.canonical_status === 'mismatch' ? 'tone-danger' : 'tone-ok'"
                    x-text="{{ $logVar }}?.seo_detail?.html_canonical || 'Tidak ada tag <link rel=canonical>'"
                ></code>

                <template x-if="{{ $logVar }}?.seo_detail?.http_canonical">
                    <div>
                        <p>HTTP Link Canonical Header</p>
                        <code class="mono" x-text="{{ $logVar }}.seo_detail.http_canonical"></code>
                    </div>
                </template>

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

                <div style="padding: 8px 10px; border-radius: 8px; background: #fafcfc; border: 1px solid var(--line-soft); font-size: 11px; display: grid; gap: 4px;">
                    <div>
                        <strong>&lt;title&gt; (<span class="mono" x-text="({{ $logVar }}?.seo_detail?.title_length || 0) + ' kar'"></span>):</strong>
                        <span x-text="{{ $logVar }}?.seo_detail?.title || '(Kosong)'"></span>
                    </div>
                    <div>
                        <strong>Meta Description (<span class="mono" x-text="({{ $logVar }}?.seo_detail?.description_length || 0) + ' kar'"></span>):</strong>
                        <span x-text="{{ $logVar }}?.seo_detail?.meta_description || '(Kosong)'"></span>
                    </div>
                </div>

                <template x-if="{{ $logVar }}?.seo_detail?.recommended_action">
                    <div style="padding: 8px 10px; border-radius: 8px; background: #f3faf9; border: 1px solid #cce3e1; font-size: 11.5px; line-height: 1.5;">
                        <strong>Rekomendasi Perbaikan:</strong>
                        <span x-text="{{ $logVar }}?.seo_detail?.recommended_action"></span>
                    </div>
                </template>

                <div style="display: flex; flex-wrap: wrap; gap: 6px; margin-top: 2px;">
                    <template x-if="{{ $logVar }}?.seo_detail?.sync_sitemap_url">
                        <form method="POST" :action="{{ $logVar }}.seo_detail.sync_sitemap_url">
                            @csrf
                            <button type="submit" class="button button-outline seo-btn-sm">Sync Sitemap</button>
                        </form>
                    </template>
                    <template x-if="{{ $logVar }}?.seo_detail?.export_seo_url">
                        <a :href="{{ $logVar }}.seo_detail.export_seo_url" class="button button-outline seo-btn-sm">Ekspor CSV SEO</a>
                    </template>
                </div>

                <template x-if="({{ $logVar }}?.seo_detail?.sitemap_urls || []).length > 0">
                    <div>
                        <p>URL Terdaftar (<span class="mono" x-text="{{ $logVar }}?.seo_detail?.total_urls_count || 0"></span> URL)</p>
                        <div style="display: grid; gap: 5px; margin-top: 4px;">
                            <template x-for="u in {{ $logVar }}.seo_detail.sitemap_urls" :key="u.id">
                                <div style="display: flex; align-items: center; justify-content: space-between; gap: 8px; padding: 6px 8px; border: 1px solid var(--line-soft); border-radius: 7px; font-size: 10.5px;">
                                    <div style="min-width: 0;">
                                        <div class="mono" style="overflow: hidden; text-overflow: ellipsis; white-space: nowrap;" x-text="u.url" :title="u.url"></div>
                                        <span style="color: var(--muted);" x-text="(u.lastmod ? 'Mod: ' + u.lastmod + ' • ' : '') + (u.priority ? 'Prio: ' + u.priority : '')"></span>
                                    </div>
                                    <div style="display: flex; align-items: center; gap: 5px; flex-shrink: 0;">
                                        <span x-show="u.removed" class="badge tone-danger" style="font-size: 9.5px;">Hilang dari Sitemap</span>
                                        <span class="badge tone-neutral" style="font-size: 9.5px;" x-text="u.index_status"></span>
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
            </div>

            {{-- TAB 2: Robots.txt & AI Crawlers --}}
            <div x-show="typeof seoTab !== 'undefined' && seoTab === 'robots_ai'" x-cloak style="display: grid; gap: 9px;">
                <div style="display: flex; align-items: center; justify-content: space-between; flex-wrap: wrap; gap: 6px; font-size: 11px;">
                    <span>
                        <strong>/robots.txt:</strong>
                        <span class="mono" x-text="{{ $logVar }}?.seo_detail?.robots_ai?.robots_http_status ? 'HTTP ' + {{ $logVar }}.seo_detail.robots_ai.robots_http_status : 'Belum dicek'"></span>
                    </span>
                    <span
                        class="badge"
                        :class="{{ $logVar }}?.seo_detail?.robots_ai?.has_llms_txt ? 'tone-ok' : 'tone-neutral'"
                        x-text="{{ $logVar }}?.seo_detail?.robots_ai?.has_llms_txt ? '/llms.txt Tersedia ✓' : '/llms.txt Tidak Ditemukan'"
                    ></span>
                </div>

                <template x-if="{{ $logVar }}?.seo_detail?.robots_ai?.has_llms_txt && {{ $logVar }}?.seo_detail?.robots_ai?.llms_txt_excerpt">
                    <div style="padding: 7px 9px; border-radius: 7px; background: #f3faf9; border: 1px solid #cce3e1; font-size: 10.5px; color: var(--body);">
                        <strong>Cuplikan /llms.txt:</strong>
                        <span x-text="{{ $logVar }}.seo_detail.robots_ai.llms_txt_excerpt"></span>
                    </div>
                </template>

                <div>
                    <p style="margin-bottom: 5px;">Search Engine Bots (RFC 9309)</p>
                    <div class="seo-bot-grid">
                        <template x-for="bot in ({{ $logVar }}?.seo_detail?.robots_ai?.search_bots || [])" :key="bot.name">
                            <div class="seo-bot-item" :title="bot.detail || ''">
                                <strong class="mono" x-text="bot.name"></strong>
                                <span
                                    class="badge"
                                    style="font-size: 9.5px;"
                                    :class="bot.status === 'allowed' ? 'tone-ok' : (bot.status === 'blocked' ? 'tone-danger' : 'tone-neutral')"
                                    x-text="bot.status"
                                ></span>
                            </div>
                        </template>
                    </div>
                </div>

                <div>
                    <p style="margin-bottom: 5px;">Matriks Izin AI Crawlers</p>
                    <div class="seo-bot-grid">
                        <template x-for="bot in ({{ $logVar }}?.seo_detail?.robots_ai?.ai_bots || [])" :key="bot.name">
                            <div class="seo-bot-item" :title="bot.detail || ''">
                                <strong class="mono" x-text="bot.name"></strong>
                                <span
                                    class="badge"
                                    style="font-size: 9.5px;"
                                    :class="bot.status === 'allowed' ? 'tone-ok' : (bot.status === 'blocked' ? 'tone-danger' : 'tone-neutral')"
                                    x-text="bot.status"
                                ></span>
                            </div>
                        </template>
                    </div>
                    <template x-if="({{ $logVar }}?.seo_detail?.robots_ai?.ai_bots || []).length === 0">
                        <p style="font-size: 11px; color: var(--muted);">Klik <strong>Cek Ulang Target</strong> untuk mengambil matriks izin bot AI dari <code>/robots.txt</code>.</p>
                    </template>
                </div>
            </div>

            {{-- TAB 3: Tren GSC (28 Hari) --}}
            <div x-show="typeof seoTab !== 'undefined' && seoTab === 'gsc_trends'" x-cloak style="display: grid; gap: 9px;">
                <div style="display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: 6px;">
                    <span class="mono" style="font-size: 10.5px; color: var(--muted);" x-text="'Kuota GSC: ' + ({{ $logVar }}?.seo_detail?.gsc_quota_used || 0) + '/' + ({{ $logVar }}?.seo_detail?.gsc_quota_limit || 2000)"></span>
                    <div style="display: flex; gap: 5px; flex-wrap: wrap;">
                        <template x-if="{{ $logVar }}?.seo_detail?.test_gsc_url && {{ $logVar }}?.seo_detail?.has_gsc_credentials">
                            <form method="POST" :action="{{ $logVar }}.seo_detail.test_gsc_url">
                                @csrf
                                <button type="submit" class="button button-outline seo-btn-sm">Tes GSC</button>
                            </form>
                        </template>
                        <template x-if="{{ $logVar }}?.seo_detail?.gsc_trends?.sync_gsc_url && {{ $logVar }}?.seo_detail?.has_gsc_credentials">
                            <form method="POST" :action="{{ $logVar }}.seo_detail.gsc_trends.sync_gsc_url">
                                @csrf
                                <button type="submit" class="button button-primary seo-btn-sm">Sync Tren 28h</button>
                            </form>
                        </template>
                    </div>
                </div>

                <template x-if="!{{ $logVar }}?.seo_detail?.has_gsc_credentials">
                    <div style="padding: 10px; border-radius: 8px; border: 1px dashed var(--line); font-size: 11px; color: var(--muted); line-height: 1.5;">
                        Kredensial Google Search Console belum dipasang pada website ini. Edit target lalu buka bagian <strong>Hubungkan Google Search Console</strong> untuk melihat grafik klik &amp; tayangan 28 hari.
                    </div>
                </template>

                <template x-if="{{ $logVar }}?.seo_detail?.has_gsc_credentials">
                    <div style="display: grid; gap: 8px;">
                        <div style="display: grid; grid-template-columns: repeat(4, minmax(0, 1fr)); gap: 6px; font-size: 10.5px;">
                            <div style="padding: 7px; border: 1px solid var(--line-soft); border-radius: 7px; background: #fafcfc;">
                                <span style="color: var(--muted); display: block;">Clicks</span>
                                <strong class="mono" x-text="{{ $logVar }}?.seo_detail?.gsc_trends?.totals?.clicks ?? 0"></strong>
                            </div>
                            <div style="padding: 7px; border: 1px solid var(--line-soft); border-radius: 7px; background: #fafcfc;">
                                <span style="color: var(--muted); display: block;">Impr.</span>
                                <strong class="mono" x-text="{{ $logVar }}?.seo_detail?.gsc_trends?.totals?.impressions ?? 0"></strong>
                            </div>
                            <div style="padding: 7px; border: 1px solid var(--line-soft); border-radius: 7px; background: #fafcfc;">
                                <span style="color: var(--muted); display: block;">CTR</span>
                                <strong class="mono" x-text="({{ $logVar }}?.seo_detail?.gsc_trends?.totals?.ctr_pct ?? 0) + '%'"></strong>
                            </div>
                            <div style="padding: 7px; border: 1px solid var(--line-soft); border-radius: 7px; background: #fafcfc;">
                                <span style="color: var(--muted); display: block;">Avg Pos</span>
                                <strong class="mono" x-text="{{ $logVar }}?.seo_detail?.gsc_trends?.totals?.avg_position ?? 0"></strong>
                            </div>
                        </div>

                        <template x-if="({{ $logVar }}?.seo_detail?.gsc_trends?.series || []).length > 0">
                            <div class="seo-trend-chart-wrap" x-data="{ get g() { return typeof buildGscChart === 'function' ? buildGscChart({{ $logVar }}?.seo_detail?.gsc_trends?.series) : { clicksPath: '', impressionsPath: '', dots: [] }; } }">
                                <div style="display: flex; justify-content: space-between; font-size: 10px; color: var(--muted);">
                                    <span>Grafik Tren Harian (Hijau: Clicks • Biru: Impressions)</span>
                                    <span class="mono" x-text="({{ $logVar }}?.seo_detail?.gsc_trends?.totals?.days_count || 0) + ' hari'"></span>
                                </div>
                                <svg viewBox="0 0 420 128" style="width: 100%; height: auto; display: block; background: #ffffff; border-radius: 7px; border: 1px solid var(--line-soft);">
                                    <path :d="g.impressionsPath" fill="none" stroke="#3ec1bd" stroke-width="1.8" stroke-dasharray="3 2"></path>
                                    <path :d="g.clicksPath" fill="none" stroke="#0f5c66" stroke-width="2.2"></path>
                                </svg>
                            </div>
                        </template>

                        <template x-if="({{ $logVar }}?.seo_detail?.gsc_trends?.series || []).length === 0">
                            <p style="font-size: 11px; color: var(--muted);">Klik <strong>Sync Tren 28h</strong> untuk menarik data Search Analytics dari GSC.</p>
                        </template>
                    </div>
                </template>
            </div>

            {{-- TAB 4: Core Web Vitals --}}
            <div x-show="typeof seoTab !== 'undefined' && seoTab === 'cwv'" x-cloak style="display: grid; gap: 9px;">
                <div style="display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: 6px;">
                    <span class="badge" :class="{{ $logVar }}?.seo_detail?.cwv?.pagespeed_configured ? 'tone-ok' : 'tone-neutral'">
                        <span x-text="{{ $logVar }}?.seo_detail?.cwv?.pagespeed_configured ? 'PageSpeed API Siap' : 'PAGESPEED_API_KEY Kosong'"></span>
                    </span>
                    <template x-if="{{ $logVar }}?.seo_detail?.cwv?.check_cwv_url">
                        <form method="POST" :action="{{ $logVar }}.seo_detail.cwv.check_cwv_url">
                            @csrf
                            <button type="submit" class="button button-primary seo-btn-sm">Cek PageSpeed (Mobile &amp; Desktop)</button>
                        </form>
                    </template>
                </div>

                <div class="seo-cwv-cards">
                    {{-- Mobile Card --}}
                    <div class="seo-cwv-card">
                        <div style="display: flex; align-items: center; justify-content: space-between;">
                            <strong>Mobile</strong>
                            <span
                                class="badge"
                                :class="{{ $logVar }}?.seo_detail?.cwv?.mobile?.overall_status === 'good' ? 'tone-ok' : ({{ $logVar }}?.seo_detail?.cwv?.mobile?.overall_status === 'poor' ? 'tone-danger' : 'tone-warn')"
                                x-text="{{ $logVar }}?.seo_detail?.cwv?.mobile?.performance_score !== null && {{ $logVar }}?.seo_detail?.cwv?.mobile?.performance_score !== undefined ? ({{ $logVar }}.seo_detail.cwv.mobile.performance_score + '/100') : 'Belum Cek'"
                            ></span>
                        </div>
                        <div class="seo-cwv-metrics-mini">
                            <div><span>LCP (≤2.5s)</span><strong class="mono" x-text="{{ $logVar }}?.seo_detail?.cwv?.mobile?.lcp_sec !== null && {{ $logVar }}?.seo_detail?.cwv?.mobile?.lcp_sec !== undefined ? ({{ $logVar }}.seo_detail.cwv.mobile.lcp_sec + 's') : '-'"></strong></div>
                            <div><span>INP (≤200ms)</span><strong class="mono" x-text="{{ $logVar }}?.seo_detail?.cwv?.mobile?.inp_ms !== null && {{ $logVar }}?.seo_detail?.cwv?.mobile?.inp_ms !== undefined ? ({{ $logVar }}.seo_detail.cwv.mobile.inp_ms + 'ms') : '-'"></strong></div>
                            <div><span>CLS (≤0.1)</span><strong class="mono" x-text="{{ $logVar }}?.seo_detail?.cwv?.mobile?.cls_score ?? '-'"></strong></div>
                            <div><span>TTFB / FCP</span><strong class="mono" x-text="({{ $logVar }}?.seo_detail?.cwv?.mobile?.ttfb_ms ?? '-') + 'ms'"></strong></div>
                        </div>
                    </div>

                    {{-- Desktop Card --}}
                    <div class="seo-cwv-card">
                        <div style="display: flex; align-items: center; justify-content: space-between;">
                            <strong>Desktop</strong>
                            <span
                                class="badge"
                                :class="{{ $logVar }}?.seo_detail?.cwv?.desktop?.overall_status === 'good' ? 'tone-ok' : ({{ $logVar }}?.seo_detail?.cwv?.desktop?.overall_status === 'poor' ? 'tone-danger' : 'tone-warn')"
                                x-text="{{ $logVar }}?.seo_detail?.cwv?.desktop?.performance_score !== null && {{ $logVar }}?.seo_detail?.cwv?.desktop?.performance_score !== undefined ? ({{ $logVar }}.seo_detail.cwv.desktop.performance_score + '/100') : 'Belum Cek'"
                            ></span>
                        </div>
                        <div class="seo-cwv-metrics-mini">
                            <div><span>LCP (≤2.5s)</span><strong class="mono" x-text="{{ $logVar }}?.seo_detail?.cwv?.desktop?.lcp_sec !== null && {{ $logVar }}?.seo_detail?.cwv?.desktop?.lcp_sec !== undefined ? ({{ $logVar }}.seo_detail.cwv.desktop.lcp_sec + 's') : '-'"></strong></div>
                            <div><span>INP (≤200ms)</span><strong class="mono" x-text="{{ $logVar }}?.seo_detail?.cwv?.desktop?.inp_ms !== null && {{ $logVar }}?.seo_detail?.cwv?.desktop?.inp_ms !== undefined ? ({{ $logVar }}.seo_detail.cwv.desktop.inp_ms + 'ms') : '-'"></strong></div>
                            <div><span>CLS (≤0.1)</span><strong class="mono" x-text="{{ $logVar }}?.seo_detail?.cwv?.desktop?.cls_score ?? '-'"></strong></div>
                            <div><span>TTFB / FCP</span><strong class="mono" x-text="({{ $logVar }}?.seo_detail?.cwv?.desktop?.ttfb_ms ?? '-') + 'ms'"></strong></div>
                        </div>
                    </div>
                </div>

                <template x-if="{{ $logVar }}?.seo_detail?.cwv?.last_cwv_checked_at">
                    <span class="mono" style="font-size: 10px; color: var(--muted);" x-text="'Terakhir diukur: ' + {{ $logVar }}.seo_detail.cwv.last_cwv_checked_at"></span>
                </template>
            </div>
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
