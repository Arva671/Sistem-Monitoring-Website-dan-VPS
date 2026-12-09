<div
    class="debug-drawer-overlay"
    x-show="detailUrl !== null"
    x-cloak
    x-transition.opacity.duration.150ms
    @click.self="closeDetail()"
>
    <aside class="debug-drawer" aria-label="Detail Live Indexing SEO">
        <div class="drawer-body">
            <div class="drawer-top">
                <span class="feature-icon tone-accent">
                    <svg aria-hidden="true" class="icon" width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.85" stroke-linecap="round" stroke-linejoin="round">
                        <circle cx="10.5" cy="10.5" r="6"></circle>
                        <path d="m15 15 5 5"></path>
                    </svg>
                </span>
                <h2>Detail Live Indexing SEO</h2>
                <button
                    type="button"
                    class="icon-button"
                    aria-label="Tutup detail"
                    title="Tutup detail"
                    @click="closeDetail()"
                >
                    <svg aria-hidden="true" class="icon" width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round">
                        <path d="m6 6 12 12M18 6 6 18"></path>
                    </svg>
                </button>
            </div>

            <div class="drawer-header">
                <div style="display: flex; flex-wrap: wrap; gap: 6px; align-items: center;">
                    <span class="badge" :class="detailUrl?.status_tone || 'tone-neutral'">
                        <span class="status-dot"></span>
                        <span x-text="detailUrl?.status_label || 'Menunggu Cek'"></span>
                    </span>
                    <span class="badge" :class="detailUrl?.method_used === 'gsc_api' ? 'tone-ok' : (detailUrl?.method_used === 'serper' ? 'tone-warn' : 'tone-neutral')" x-text="detailUrl?.method_label || 'Audit Teknis'"></span>
                </div>
                <h3 style="overflow-wrap: anywhere; font-size: 13.5px;" x-text="detailUrl?.url || '-'"></h3>
                <p class="mono">
                    <span x-text="detailUrl?.formatted_last_checked || 'Belum pernah dicek'"></span>
                </p>
            </div>

            <template x-if="detailUrl?.method_used === 'serper'">
                <div class="seo-indicative-note">
                    Hasil pengecekan berasal dari <strong>Indikatif SERP (site:)</strong>, bukan verifikasi resmi Google Search Console URL Inspection API.
                </div>
            </template>

            <div class="metrics-strip">
                <div :class="(detailUrl?.http_status && detailUrl.http_status !== 200) ? 'tone-danger' : 'tone-ok'">
                    <span>HTTP Status</span>
                    <strong class="mono" x-text="detailUrl?.http_status ? detailUrl.http_status : 'N/A'"></strong>
                </div>
                <div :class="detailUrl?.has_noindex ? 'tone-danger' : 'tone-ok'">
                    <span>Tag Noindex</span>
                    <strong x-text="detailUrl?.has_noindex ? 'Ada (Blokir)' : 'Bebas'"></strong>
                </div>
                <div :class="detailUrl?.robots_allowed === false ? 'tone-danger' : 'tone-ok'">
                    <span>robots.txt</span>
                    <strong x-text="detailUrl?.robots_allowed === false ? 'Disallowed' : 'Allowed'"></strong>
                </div>
            </div>

            <div class="metrics-strip">
                <div>
                    <span>Di Sitemap</span>
                    <strong x-text="detailUrl?.in_sitemap ? 'Terdaftar' : 'Belum/Tidak'"></strong>
                </div>
                <div>
                    <span>Last Crawl Google</span>
                    <strong class="mono" style="font-size: 10.5px;" x-text="detailUrl?.formatted_last_crawl || '-'"></strong>
                </div>
                <div>
                    <span>Verdict / SERP</span>
                    <strong class="mono" style="font-size: 10.5px;" x-text="detailUrl?.last_verdict || 'N/A'"></strong>
                </div>
            </div>

            <section class="seo-advice-box">
                <h4>Metadata On-Page (Title &amp; Meta Description)</h4>
                <p>
                    <strong>&lt;title&gt;:</strong>
                    <span x-text="detailUrl?.title || 'Tidak ditemukan / kosong'"></span>
                </p>
                <p>
                    <strong>&lt;meta name="description"&gt;:</strong>
                    <span x-text="detailUrl?.has_meta_description ? 'Terisi' : 'Kosong / tidak ada'"></span>
                </p>
            </section>

            <section class="comparison">
                <h4>Validasi Canonical &amp; Redirect</h4>
                <p>URL Target</p>
                <code class="tone-ok" x-text="detailUrl?.url || '-'"></code>

                <template x-if="detailUrl?.is_redirected">
                    <div>
                        <div class="redirect-label">Redirect Terdeteksi ke:</div>
                        <code class="tone-danger" x-text="detailUrl?.final_url || '-'"></code>
                    </div>
                </template>

                <p style="margin-top: 6px;">HTML Canonical Terdeteksi</p>
                <code
                    :class="detailUrl?.canonical_matches === false ? 'tone-danger' : 'tone-ok'"
                    x-text="detailUrl?.canonical_url || 'Tidak ada tag canonical (default ke URL sendiri)'"
                ></code>

                <template x-if="detailUrl?.google_canonical || detailUrl?.user_canonical">
                    <div>
                        <p style="margin-top: 6px;">Google Canonical (GSC)</p>
                        <code class="tone-accent" x-text="detailUrl?.google_canonical || '-'"></code>
                        <template x-if="detailUrl?.user_canonical">
                            <div>
                                <p style="margin-top: 6px;">User Canonical (GSC)</p>
                                <code class="tone-neutral" x-text="detailUrl?.user_canonical"></code>
                            </div>
                        </template>
                    </div>
                </template>
            </section>

            <section class="seo-advice-box">
                <h4>Coverage State &amp; Diagnosa Teknis</h4>
                <p class="mono" style="font-size: 11px; color: var(--muted);" x-text="detailUrl?.coverage_state || '-'"></p>
                <p x-text="detailUrl?.diagnosis_summary || '-'"></p>
            </section>

            <section class="seo-advice-box">
                <h4>Rekomendasi Tindakan</h4>
                <p x-text="detailUrl?.recommended_action || '-'"></p>
            </section>
        </div>

        <footer class="drawer-footer">
            <template x-if="detailUrl?.id">
                <form
                    method="POST"
                    :action="'/seo-indexing/urls/' + detailUrl.id + '/check'"
                    @submit="isRechecking = true"
                >
                    @csrf
                    <button
                        type="submit"
                        class="button button-primary"
                        :disabled="isRechecking"
                        :aria-busy="isRechecking ? 'true' : 'false'"
                    >
                        <svg aria-hidden="true" class="icon" :class="isRechecking ? 'spin-icon' : ''" width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round">
                            <path d="M19.5 10A7.7 7.7 0 0 0 6 6.5L4 9m0 0V4m0 5h5m-4.5 5A7.7 7.7 0 0 0 18 17.5l2-2.5m0 0v5m0-5h-5"></path>
                        </svg>
                        <span x-text="isRechecking ? 'Memeriksa URL...' : 'Cek Ulang Sekarang'"></span>
                    </button>
                </form>
            </template>
        </footer>
    </aside>
</div>
