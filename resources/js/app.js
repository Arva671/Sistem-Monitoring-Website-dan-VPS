import Alpine from 'alpinejs';

async function requestIncidentAiAnalysis(log) {
  if (!log?.id) return null;

  const csrfToken = document
    .querySelector('meta[name="csrf-token"]')
    ?.getAttribute('content');

  const response = await fetch(`/logs/${log.id}/analyze`, {
    method: 'POST',
    headers: {
      Accept: 'application/json',
      'Content-Type': 'application/json',
      ...(csrfToken ? { 'X-CSRF-TOKEN': csrfToken } : {}),
    },
    body: JSON.stringify({
      force: Boolean(log.ai_summary),
    }),
  });

  const data = await response.json().catch(() => ({}));
  return { ok: response.ok && Boolean(data.success), data };
}

async function runAiDiagnosisOnDrawer(component, logProp) {
  const currentLog = component[logProp];
  if (!currentLog?.id || component.isAnalyzing) return;

  component.isAnalyzing = true;
  try {
    const result = await requestIncidentAiAnalysis(currentLog);
    if (result?.data?.log) {
      component.aiLogsCache[result.data.log.id] = result.data.log;
      component[logProp] = result.data.log;
    }
    window.dispatchEvent(
      new CustomEvent('notify', {
        detail: {
          message:
            result?.data?.message ||
            (result?.ok ? 'Analisa AI selesai.' : 'Gagal menjalankan analisa AI.'),
          type: result?.ok ? 'success' : 'error',
        },
      })
    );
  } catch {
    window.dispatchEvent(
      new CustomEvent('notify', {
        detail: { message: 'Gagal menghubungi server untuk analisa AI.', type: 'error' },
      })
    );
  } finally {
    component.isAnalyzing = false;
  }
}

Alpine.data('appShell', (config = {}) => ({
  mobileNavOpen: false,
  sidebarCollapsed: false,
  autoRefreshEnabled: true,
  lastCheckedAt: config.lastCheckedAt || null,
  lastCheckedWib: config.lastCheckedWib || 'Belum dicek',
  statusUrl: config.statusUrl || '/monitoring/status',
  pollTimer: null,
  isReloading: false,

  init() {
    try {
      this.sidebarCollapsed = window.localStorage.getItem('ardata_sidebar_collapsed') === '1';
    } catch {
      this.sidebarCollapsed = false;
    }
  },

  toggleAutoRefresh() {
    this.autoRefreshEnabled = !this.autoRefreshEnabled;
    try {
      window.localStorage.setItem('ardata_auto_refresh', this.autoRefreshEnabled ? '1' : '0');
    } catch {
      // ignore storage errors
    }
  },

  toggleSidebar() {
    this.sidebarCollapsed = !this.sidebarCollapsed;
    try {
      window.localStorage.setItem(
        'ardata_sidebar_collapsed',
        this.sidebarCollapsed ? '1' : '0'
      );
    } catch {
      // ignore storage errors
    }
  },

  hasActiveOverlay() {
    const overlays = document.querySelectorAll('.modal-backdrop, .debug-drawer-overlay, .debug-drawer');
    return Array.from(overlays).some((el) => {
      const rect = el.getBoundingClientRect();
      return rect.width > 0 && rect.height > 0;
    });
  },

  async pollStatus() {
    if (document.hidden || this.isReloading) return;

    try {
      const response = await fetch(this.statusUrl, {
        headers: { Accept: 'application/json' },
        cache: 'no-store',
      });
      if (!response.ok) return;

      const data = await response.json();
      if (data.last_checked_wib) {
        this.lastCheckedWib = data.last_checked_wib;
      }

      if (data.last_checked_at && data.last_checked_at !== this.lastCheckedAt) {
        const message = `Analisa otomatis selesai (${data.last_checked_wib}) — ${data.status_summary}.`;
        const type = data.has_problem ? 'error' : 'success';

        if (!this.hasActiveOverlay() && !window.__ardataHoldReload) {
          try {
            window.sessionStorage.setItem(
              'ardata_auto_refresh_notice',
              JSON.stringify({ message, type })
            );
          } catch {
            // ignore storage errors
          }
          this.isReloading = true;
          window.location.reload();
        } else {
          this.lastCheckedAt = data.last_checked_at;
          window.dispatchEvent(
            new CustomEvent('notify', {
              detail: {
                message: `${message} Tutup panel ini atau muat ulang halaman untuk melihat data terbaru.`,
                type,
              },
            })
          );
        }
      }
    } catch {
      // ignore transient polling network errors
    }
  },
}));

Alpine.data('notificationDock', (config = {}) => ({
  isOpen: false,
  activeToast: null,
  pulseBubble: false,
  unreadCount: 0,
  history: [],

  getSeenIds() {
    try {
      const raw = window.localStorage.getItem('ardata_seen_notif_ids');
      const parsed = raw ? JSON.parse(raw) : [];
      return new Set(Array.isArray(parsed) ? parsed.map(String) : []);
    } catch {
      return new Set();
    }
  },

  markAllAsSeen() {
    const seen = this.getSeenIds();
    this.history.forEach((item) => {
      if (item?.id !== undefined && item?.id !== null) {
        seen.add(String(item.id));
      }
    });
    const trimmed = Array.from(seen).slice(-100);
    try {
      window.localStorage.setItem('ardata_seen_notif_ids', JSON.stringify(trimmed));
    } catch {
      // ignore storage errors
    }
    this.unreadCount = 0;
  },

  recomputeUnread() {
    if (this.isOpen) {
      this.markAllAsSeen();
      return;
    }
    const seen = this.getSeenIds();
    this.unreadCount = this.history.filter(
      (item) => item?.id !== undefined && item?.id !== null && !seen.has(String(item.id))
    ).length;
  },

  init() {
    const serverItems = Array.isArray(config.serverNotifications)
      ? config.serverNotifications
      : [];

    let localItems = [];
    try {
      const saved = window.sessionStorage.getItem('ardata_local_notif_log');
      if (saved) {
        const parsed = JSON.parse(saved);
        if (Array.isArray(parsed)) {
          localItems = parsed;
        }
      }
    } catch {
      localItems = [];
    }

    this.history = [...localItems, ...serverItems].slice(0, 15);
    this.recomputeUnread();

    try {
      const rawNotice = window.sessionStorage.getItem('ardata_auto_refresh_notice');
      if (rawNotice) {
        window.sessionStorage.removeItem('ardata_auto_refresh_notice');
        const parsed = JSON.parse(rawNotice);
        if (parsed?.message) {
          this.push(parsed.message, parsed.type || 'success', {
            badge: 'Cek Otomatis',
            title: 'Pemantauan Berkala',
          });
        }
      }
    } catch {
      // ignore storage errors
    }

    if (config.initialSuccess) {
      this.push(config.initialSuccess, 'success', {
        badge: 'Info Sistem',
        title: 'Status Sistem',
      });
    }
    if (config.initialError) {
      this.push(config.initialError, 'error', {
        badge: 'Peringatan',
        title: 'Status Sistem',
      });
    }
  },

  push(message, type = 'success', meta = {}) {
    if (!message) return;

    const now = new Date();
    const pad = (n) => String(n).padStart(2, '0');
    const timeLabel = `${pad(now.getHours())}:${pad(now.getMinutes())} WIB`;
    const id = `local-${Date.now()}-${Math.random().toString(36).slice(2, 6)}`;

    const entry = {
      id,
      badge: meta.badge || (type === 'error' ? 'Peringatan' : 'Notifikasi'),
      title: meta.title || 'Ardata Monitor',
      message,
      tone: type === 'error' ? 'danger' : 'ok',
      time_wib: timeLabel,
      url: meta.url || '/notifications',
    };

    this.history = [entry, ...this.history].slice(0, 15);
    try {
      const localOnly = this.history.filter((item) => String(item.id).startsWith('local-')).slice(0, 6);
      window.sessionStorage.setItem('ardata_local_notif_log', JSON.stringify(localOnly));
    } catch {
      // ignore storage errors
    }

    this.recomputeUnread();

    this.pulseBubble = true;
    window.setTimeout(() => {
      this.pulseBubble = false;
    }, 650);

    // Re-trigger slide-left animation from the bubble on every new notification
    this.activeToast = null;
    this.$nextTick(() => {
      this.activeToast = { id, message, type };
    });
  },

  dismissActiveToast() {
    this.activeToast = null;
  },

  togglePanel() {
    this.isOpen = !this.isOpen;
    if (this.isOpen) {
      this.markAllAsSeen();
      this.activeToast = null;
    }
  },
}));

Alpine.data('dashboardOverview', (config = {}) => ({
  bars: Array.isArray(config.bars) ? config.bars : [],
  targets: config.targets && typeof config.targets === 'object' ? config.targets : {},
  selectedBarKey: null,
  selectedTargetKey: null,
  aiAnalyzingId: null,
  aiCache: {},

  get maxBarValue() {
    const counts = this.bars.map((bar) => Number(bar.count || 0));
    return Math.max(1, ...counts);
  },

  get selectedBar() {
    if (!this.selectedBarKey) return null;
    return this.bars.find((bar) => bar.key === this.selectedBarKey) || null;
  },

  get selectedTargets() {
    if (!this.selectedBarKey) return [];
    const list = this.targets[this.selectedBarKey];
    return Array.isArray(list) ? list : [];
  },

  get selectedTarget() {
    const list = this.selectedTargets;
    if (list.length === 0) return null;
    if (this.selectedTargetKey) {
      const match = list.find((item) => item.key === this.selectedTargetKey);
      if (match) return match;
    }
    return list[0];
  },

  get resolvedAiSummary() {
    const target = this.selectedTarget;
    if (!target) return null;
    if (target.error_log_id && this.aiCache[target.error_log_id]) {
      return this.aiCache[target.error_log_id];
    }
    return target.ai_summary || null;
  },

  get hasRealAiSummary() {
    return Boolean(this.resolvedAiSummary);
  },

  get currentAiText() {
    if (!this.selectedBar) {
      const problemBar = this.bars.find((b) => b.key === 'problem_websites');
      const vpsWarnBar = this.bars.find((b) => b.key === 'warning_vps');
      const problemTargets = problemBar?.targets || [];
      const vpsWarnTargets = vpsWarnBar?.targets || [];

      if (problemTargets.length > 0 || vpsWarnTargets.length > 0) {
        const lines = [];
        if (problemTargets.length > 0) {
          lines.push(`Website Bermasalah (${problemTargets.length}):`);
          problemTargets.slice(0, 3).forEach((t) => {
            lines.push(`• ${t.name} (${t.status_label || 'Bermasalah'}) — ${t.ai_summary || t.problem_summary || 'Perlu pengecekan segera'}`);
          });
        }
        if (vpsWarnTargets.length > 0) {
          lines.push(`Server VPS Perlu Perhatian (${vpsWarnTargets.length}):`);
          vpsWarnTargets.slice(0, 3).forEach((t) => {
            lines.push(`• ${t.name} (${t.status_label || 'Peringatan'}) — ${t.ai_summary || t.problem_summary || 'Penggunaan resource melewati ambang batas'}`);
          });
        }
        lines.push('Klik batang diagram di sebelah kiri untuk detail lengkap & analisa ulang AI.');
        return lines.join('\n');
      }
      return 'Semua website dan server VPS dalam kondisi normal. Klik salah satu batang diagram di sebelah kiri untuk melihat detail target.';
    }

    const target = this.selectedTarget;
    if (!target) {
      if (this.selectedBar.key === 'problem_websites') {
        return 'Tidak ada website bermasalah saat ini. Pertahankan jadwal pengecekan otomatis dan pastikan integrasi notifikasi WhatsApp aktif.';
      }
      if (this.selectedBar.key === 'warning_vps') {
        return 'Seluruh server VPS berada di bawah ambang batas peringatan atau belum ada server VPS terdaftar.';
      }
      return 'Belum ada target terdaftar pada kategori ini. Tambahkan target pemantauan untuk mulai menerima rekomendasi AI.';
    }

    return this.resolvedAiSummary || target.fallback_ai_advice || '';
  },

  barHeightPercent(count) {
    const num = Number(count || 0);
    if (num <= 0) return 0;
    return Math.max(3, Math.round((num / this.axisMax) * 1000) / 10);
  },

  get axisStep() {
    const max = Math.max(0, ...this.bars.map((bar) => Number(bar.count || 0)));
    return Math.max(1, Math.ceil(max / 4));
  },

  get axisMax() {
    return this.axisStep * 4;
  },

  get axisTicks() {
    return [4, 3, 2, 1, 0].map((i) => i * this.axisStep);
  },

  selectBar(key) {
    this.selectedBarKey = key;
    const list = Array.isArray(this.targets[key]) ? this.targets[key] : [];
    this.selectedTargetKey = list.length > 0 ? list[0].key : null;
  },

  selectTarget(target) {
    this.selectedTargetKey = target?.key || null;
  },

  async analyzeSelectedTarget() {
    const target = this.selectedTarget;
    if (!target?.error_log_id || this.aiAnalyzingId) return;

    this.aiAnalyzingId = target.error_log_id;
    try {
      const result = await requestIncidentAiAnalysis({
        id: target.error_log_id,
        ai_summary: this.resolvedAiSummary,
      });

      if (result?.data?.log?.ai_summary) {
        this.aiCache[target.error_log_id] = result.data.log.ai_summary;
      }

      window.dispatchEvent(
        new CustomEvent('notify', {
          detail: {
            message:
              result?.data?.message ||
              (result?.ok ? 'Analisa AI selesai.' : 'Gagal menjalankan analisa AI.'),
            type: result?.ok ? 'success' : 'error',
          },
        })
      );
    } catch {
      window.dispatchEvent(
        new CustomEvent('notify', {
          detail: { message: 'Gagal menghubungi server untuk analisa AI.', type: 'error' },
        })
      );
    } finally {
      this.aiAnalyzingId = null;
    }
  },
}));

Alpine.data('websitePage', (config = {}) => ({
  openAddModal: Boolean(config.reopenModal),
  isEdit: Boolean(config.isEdit),
  editId: config.editId || null,
  storeUrl: config.storeUrl || '/websites',
  name: config.old?.name || '',
  techStack: config.old?.tech_stack ?? '',
  url: config.old?.url || '',
  checkCategory: config.old?.check_category || 'live_and_system',
  loginEndpointUrl: config.old?.login_endpoint_url || '',
  dummyEmail: config.old?.dummy_email || '',
  dummyPassword: '',
  hasDummyPassword: Boolean(config.old?.has_dummy_password),
  gscSiteUrl: config.old?.gsc_site_url || '',
  sitemapUrl: config.old?.sitemap_url || '',
  preferredMethod: config.old?.preferred_method || 'auto',
  hasGscCredentials: Boolean(config.old?.has_gsc_credentials),
  gscClientEmail: config.old?.gsc_client_email || '',
  gscServiceAccountJson: '',
  clearGscJson: false,
  monitorCwv: Boolean(config.old?.monitor_cwv),
  showGscAdvanced: Boolean(config.old?.gsc_site_url || config.old?.has_gsc_credentials),
  showGscJsonPaste: false,
  interval: Number(config.old?.check_interval_minutes || 5),
  showPassword: false,
  isSubmitting: false,

  deleteTarget: null,
  isDeleting: false,

  debugLog: null,
  seoTab: 'indexability',
  aiLogsCache: {},
  isAnalyzing: false,
  isResolving: false,
  isRechecking: false,
  scanningDefaceId: null,

  discoveredCounts: {},
  urlPopupCache: {},
  urlPopupWebsite: null,
  urlPopupItems: [],
  urlPopupSitemaps: [],
  urlPopupSummary: { total: 0, indexed: 0, newly_indexed: 0, indexable: 0, not_indexed_yet: 0, blocked_technical: 0, deindexed: 0, pending: 0 },
  urlPopupFilterStatus: '',
  urlPopupSearch: '',
  urlPopupStartNumber: 1,
  urlPopupLoading: false,
  urlPopupDiscovering: false,
  urlPopupDiscoverError: '',
  urlPopupShowImport: false,
  urlPopupImportText: '',
  urlPopupImporting: false,
  checkingSeoUrlId: null,
  urlPopupBatchChecking: false,
  urlPopupBatchStopRequested: false,
  urlPopupBatchDone: 0,
  urlPopupBatchTotal: 0,
  urlBatchWebsite: null,
  urlBatchQueue: [],
  urlPopupListAbortController: null,
  confirmResetBatchModal: false,

  get normalizedUrlStartNumber() {
    const n = parseInt(this.urlPopupStartNumber, 10);
    return Number.isFinite(n) && n >= 1 ? n : 1;
  },

  get filteredUrlPopupItems() {
    const q = String(this.urlPopupSearch || '').trim().toLowerCase();
    if (!q) {
      return this.urlPopupItems;
    }

    return this.urlPopupItems.filter((item) => {
      const path = String(item?.path || '').toLowerCase();
      const url = String(item?.url || '').toLowerCase();
      const hint = String(item?.detail_hint || '').toLowerCase();
      const coverage = String(item?.coverage_state || '').toLowerCase();
      const label = String(item?.status_label || '').toLowerCase();

      return path.includes(q) || url.includes(q) || hint.includes(q) || coverage.includes(q) || label.includes(q);
    });
  },

  get isCurrentPopupBatchChecking() {
    return Boolean(
      this.urlPopupBatchChecking &&
      this.urlBatchWebsite?.id &&
      this.urlPopupWebsite?.id &&
      this.urlBatchWebsite.id === this.urlPopupWebsite.id
    );
  },

  get formAction() {
    return this.isEdit && this.editId
      ? `${this.storeUrl}/${this.editId}`
      : this.storeUrl;
  },

  openCreate() {
    this.isEdit = false;
    this.editId = null;
    this.name = '';
    this.techStack = '';
    this.url = '';
    this.checkCategory = 'live_and_system';
    this.loginEndpointUrl = '';
    this.dummyEmail = '';
    this.dummyPassword = '';
    this.hasDummyPassword = false;
    this.gscSiteUrl = '';
    this.sitemapUrl = '';
    this.preferredMethod = 'auto';
    this.hasGscCredentials = false;
    this.gscClientEmail = '';
    this.gscServiceAccountJson = '';
    this.clearGscJson = false;
    this.monitorCwv = false;
    this.showGscAdvanced = false;
    this.showGscJsonPaste = false;
    this.interval = 5;
    this.showPassword = false;
    this.isSubmitting = false;
    this.openAddModal = true;
  },

  openEdit(website) {
    this.isEdit = true;
    this.editId = website.id;
    this.name = website.name || '';
    this.techStack = website.tech_stack || '';
    this.url = website.url || '';
    this.checkCategory = website.check_category || 'live_only';
    this.loginEndpointUrl = website.login_endpoint_url || '';
    this.dummyEmail = website.dummy_email || '';
    this.dummyPassword = '';
    this.hasDummyPassword = Boolean(website.has_dummy_password);
    this.gscSiteUrl = website.gsc_site_url || '';
    this.sitemapUrl = website.sitemap_url || '';
    this.preferredMethod = website.preferred_method === 'gsc_api' ? 'gsc_api' : 'auto';
    this.hasGscCredentials = Boolean(website.has_gsc_credentials);
    this.gscClientEmail = website.gsc_client_email || '';
    this.gscServiceAccountJson = '';
    this.clearGscJson = false;
    this.monitorCwv = Boolean(website.monitor_cwv);
    this.showGscAdvanced = Boolean(website.gsc_site_url || website.has_gsc_credentials);
    this.showGscJsonPaste = false;
    this.interval = Number(website.check_interval_minutes || 5);
    this.showPassword = false;
    this.isSubmitting = false;
    this.openAddModal = true;
  },

  closeModal() {
    if (this.isSubmitting) return;
    this.openAddModal = false;
  },

  openDelete(website) {
    this.isDeleting = false;
    this.deleteTarget = website;
  },

  closeDelete() {
    if (this.isDeleting) return;
    this.deleteTarget = null;
  },

  openDebug(logPayload) {
    this.isAnalyzing = false;
    this.isResolving = false;
    this.isRechecking = false;
    this.seoTab = 'indexability';
    this.debugLog =
      logPayload?.id && this.aiLogsCache[logPayload.id]
        ? this.aiLogsCache[logPayload.id]
        : logPayload;
  },

  buildGscChart(series) {
    const list = Array.isArray(series) ? series : [];
    const width = 420;
    const height = 128;
    const padX = 12;
    const padY = 14;
    const plotW = width - padX * 2;
    const plotH = height - padY * 2;

    if (list.length === 0) {
      return { clicksPath: '', impressionsPath: '', dots: [] };
    }

    const maxClicks = Math.max(1, ...list.map((d) => Number(d.clicks || 0)));
    const maxImpr = Math.max(1, ...list.map((d) => Number(d.impressions || 0)));

    const toPoints = (key, maxVal) => list.map((item, idx) => {
      const x = list.length === 1 ? padX + plotW / 2 : padX + (idx / (list.length - 1)) * plotW;
      const y = padY + plotH - (Number(item[key] || 0) / maxVal) * plotH;
      return { x: Number(x.toFixed(1)), y: Number(y.toFixed(1)), val: Number(item[key] || 0), label: item.label };
    });

    const clickPts = toPoints('clicks', maxClicks);
    const imprPts = toPoints('impressions', maxImpr);
    const toPath = (pts) => pts.map((p, i) => `${i === 0 ? 'M' : 'L'} ${p.x} ${p.y}`).join(' ');

    return {
      clicksPath: toPath(clickPts),
      impressionsPath: toPath(imprPts),
      dots: clickPts,
    };
  },

  closeDebug() {
    this.debugLog = null;
  },

  async analyzeAiLog() {
    return runAiDiagnosisOnDrawer(this, 'debugLog');
  },

  async scanDefacement(websiteId, url) {
    if (!websiteId || !url || this.scanningDefaceId) return;
    this.scanningDefaceId = websiteId;

    const csrfToken = document
      .querySelector('meta[name="csrf-token"]')
      ?.getAttribute('content');

    try {
      const response = await fetch(url, {
        method: 'POST',
        headers: {
          Accept: 'application/json',
          'Content-Type': 'application/json',
          ...(csrfToken ? { 'X-CSRF-TOKEN': csrfToken } : {}),
        },
        body: JSON.stringify({}),
      });

      const data = await response.json().catch(() => ({}));
      const ok = response.ok && Boolean(data.success);

      window.dispatchEvent(
        new CustomEvent('notify', {
          detail: {
            message:
              data.message ||
              (ok ? 'Scan defacement AI selesai.' : 'Gagal menjalankan scan defacement AI.'),
            type: ok ? (data.is_suspicious ? 'error' : 'success') : 'error',
          },
        })
      );

      if (ok) {
        setTimeout(() => window.location.reload(), 1100);
      }
    } catch {
      window.dispatchEvent(
        new CustomEvent('notify', {
          detail: { message: 'Gagal menghubungi server untuk scan defacement AI.', type: 'error' },
        })
      );
    } finally {
      this.scanningDefaceId = null;
    }
  },

  syncBackgroundHoldFlag() {
    window.__ardataHoldReload = Boolean(this.urlPopupWebsite !== null || this.urlPopupBatchChecking);
  },

  async openUrlPopup(website) {
    if (!website?.id) return;
    this.confirmResetBatchModal = false;
    this.urlPopupDiscoverError = '';
    this.urlPopupShowImport = false;
    this.urlPopupImportText = '';
    this.urlPopupWebsite = website;
    this.syncBackgroundHoldFlag();

    let cached = this.urlPopupCache[website.id];
    if (!cached) {
      try {
        const raw = window.sessionStorage.getItem(`ardata_seo_urls_${website.id}`);
        if (raw) {
          cached = JSON.parse(raw);
          this.urlPopupCache[website.id] = cached;
        }
      } catch {
        cached = null;
      }
    }
    if (cached && this.urlPopupFilterStatus === '' && this.urlPopupSearch.trim() === '') {
      this.urlPopupItems = Array.isArray(cached.items) ? cached.items : [];
      this.urlPopupSitemaps = Array.isArray(cached.sitemaps) ? cached.sitemaps : (Array.isArray(website.sitemap_urls) ? website.sitemap_urls : []);
      this.urlPopupSummary = cached.summary || { total: 0, indexed: 0, indexable: 0, not_indexed_yet: 0, blocked_technical: 0, deindexed: 0, pending: 0 };
      this.urlPopupLoading = false;
      await this.fetchUrlPopupList(true);
      return;
    }

    this.urlPopupItems = [];
    this.urlPopupSitemaps = Array.isArray(website.sitemap_urls) ? website.sitemap_urls : [];
    this.urlPopupFilterStatus = '';
    this.urlPopupSearch = '';
    this.urlPopupSummary = { total: 0, indexed: 0, newly_indexed: 0, indexable: 0, not_indexed_yet: 0, blocked_technical: 0, deindexed: 0, pending: 0 };
    await this.fetchUrlPopupList(false);
  },

  closeUrlPopup() {
    this.confirmResetBatchModal = false;
    this.urlPopupWebsite = null;
    this.urlPopupItems = [];
    this.urlPopupSitemaps = [];
    this.syncBackgroundHoldFlag();
  },

  async setUrlPopupStatus(status) {
    this.urlPopupFilterStatus = status;
    await this.fetchUrlPopupList(false);
  },

  async fetchUrlPopupList(silent = false) {
    if (!this.urlPopupWebsite?.list_url) return;
    if (!silent) {
      this.urlPopupLoading = true;
    }

    if (this.urlPopupListAbortController) {
      this.urlPopupListAbortController.abort();
    }
    const listController = new AbortController();
    this.urlPopupListAbortController = listController;

    try {
      const params = new URLSearchParams();
      if (this.urlPopupFilterStatus) params.set('status', this.urlPopupFilterStatus);
      if (this.urlPopupSearch.trim()) params.set('search', this.urlPopupSearch.trim());

      const qs = params.toString();
      const targetUrl = qs ? `${this.urlPopupWebsite.list_url}?${qs}` : this.urlPopupWebsite.list_url;
      const response = await fetch(targetUrl, {
        headers: { Accept: 'application/json' },
        signal: listController.signal,
      });
      const data = await response.json().catch(() => ({}));

      if (response.ok && data.ok) {
        this.urlPopupItems = Array.isArray(data.urls) ? data.urls : [];
        if (Array.isArray(data.sitemap_urls)) {
          this.urlPopupSitemaps = data.sitemap_urls;
        }
        if (data.summary) {
          this.urlPopupSummary = data.summary;
          this.discoveredCounts[this.urlPopupWebsite.id] = Number(data.summary.total ?? 0);
        }
        if (!this.urlPopupFilterStatus && !this.urlPopupSearch.trim()) {
          const entry = {
            items: this.urlPopupItems,
            sitemaps: this.urlPopupSitemaps,
            summary: this.urlPopupSummary,
          };
          this.urlPopupCache[this.urlPopupWebsite.id] = entry;
          try {
            window.sessionStorage.setItem(`ardata_seo_urls_${this.urlPopupWebsite.id}`, JSON.stringify(entry));
          } catch {
            // ignore quota errors
          }
        }
      }
    } catch (err) {
      if (err?.name === 'AbortError') {
        return;
      }
      if (!silent) {
        window.dispatchEvent(
          new CustomEvent('notify', {
            detail: { message: 'Gagal memuat daftar URL SEO dari server.', type: 'error' },
          })
        );
      }
    } finally {
      this.urlPopupLoading = false;
    }
  },

  async discoverPopupUrls() {
    if (!this.urlPopupWebsite?.discover_url || this.urlPopupDiscovering) return;
    this.urlPopupDiscovering = true;

    const csrfToken = document
      .querySelector('meta[name="csrf-token"]')
      ?.getAttribute('content');

    try {
      const response = await fetch(this.urlPopupWebsite.discover_url, {
        method: 'POST',
        headers: {
          Accept: 'application/json',
          'Content-Type': 'application/json',
          ...(csrfToken ? { 'X-CSRF-TOKEN': csrfToken } : {}),
        },
        body: JSON.stringify({}),
      });

      const data = await response.json().catch(() => ({}));
      const ok = response.ok && Boolean(data.ok);

      if (ok && typeof data.total_urls === 'number') {
        this.discoveredCounts[this.urlPopupWebsite.id] = data.total_urls;
      }
      if (ok && Array.isArray(data.sitemap_urls)) {
        this.urlPopupSitemaps = data.sitemap_urls;
      }

      if (!ok) {
        this.urlPopupDiscoverError = data.message || 'Gagal memindai URL website.';
        if (data.blocked_by_waf || Number(data.total_urls ?? 0) <= 1) {
          this.urlPopupShowImport = true;
        }
      } else {
        this.urlPopupDiscoverError = '';
      }

      window.dispatchEvent(
        new CustomEvent('notify', {
          detail: {
            message:
              data.message ||
              (ok ? 'Auto-Discovery URL selesai.' : 'Gagal memindai URL website.'),
            type: ok ? 'success' : 'error',
          },
        })
      );

      await this.fetchUrlPopupList(true);
    } catch {
      window.dispatchEvent(
        new CustomEvent('notify', {
          detail: { message: 'Gagal menghubungi server untuk Auto-Discovery URL.', type: 'error' },
        })
      );
    } finally {
      this.urlPopupDiscovering = false;
    }
  },

  async importPopupUrls() {
    if (!this.urlPopupWebsite?.import_url || this.urlPopupImporting || !this.urlPopupImportText.trim()) return;
    this.urlPopupImporting = true;

    const csrfToken = document
      .querySelector('meta[name="csrf-token"]')
      ?.getAttribute('content');

    try {
      const response = await fetch(this.urlPopupWebsite.import_url, {
        method: 'POST',
        headers: {
          Accept: 'application/json',
          'Content-Type': 'application/json',
          ...(csrfToken ? { 'X-CSRF-TOKEN': csrfToken } : {}),
        },
        body: JSON.stringify({ urls_text: this.urlPopupImportText }),
      });

      const data = await response.json().catch(() => ({}));
      const ok = response.ok && Boolean(data.ok);

      if (ok) {
        this.urlPopupImportText = '';
        this.urlPopupShowImport = false;
        this.urlPopupDiscoverError = '';
        if (typeof data.total_urls === 'number') {
          this.discoveredCounts[this.urlPopupWebsite.id] = data.total_urls;
        }
        await this.fetchUrlPopupList(true);
      }

      window.dispatchEvent(
        new CustomEvent('notify', {
          detail: {
            message: data.message || (ok ? 'URL berhasil diimpor.' : 'Gagal mengimpor URL.'),
            type: ok ? 'success' : 'error',
          },
        })
      );
    } catch {
      window.dispatchEvent(
        new CustomEvent('notify', {
          detail: { message: 'Gagal menghubungi server untuk import URL.', type: 'error' },
        })
      );
    } finally {
      this.urlPopupImporting = false;
    }
  },

  async checkSingleSeoUrl(item) {
    if (!item?.check_url || this.checkingSeoUrlId || this.urlPopupBatchChecking) return;
    this.checkingSeoUrlId = item.id;

    const csrfToken = document
      .querySelector('meta[name="csrf-token"]')
      ?.getAttribute('content');

    try {
      const response = await fetch(item.check_url, {
        method: 'POST',
        headers: {
          Accept: 'application/json',
          'Content-Type': 'application/json',
          ...(csrfToken ? { 'X-CSRF-TOKEN': csrfToken } : {}),
        },
        body: JSON.stringify({}),
      });

      const data = await response.json().catch(() => ({}));
      const ok = response.ok && Boolean(data.ok);

      if (ok && data.item) {
        const idx = this.urlPopupItems.findIndex((row) => row.id === item.id);
        if (idx !== -1) {
          this.urlPopupItems.splice(idx, 1, data.item);
        }
        if (data.summary) {
          this.urlPopupSummary = data.summary;
        }
      }

      window.dispatchEvent(
        new CustomEvent('notify', {
          detail: {
            message:
              data.message ||
              (ok ? 'Cek index URL selesai.' : 'Gagal mengecek status index URL.'),
            type: ok ? 'success' : 'error',
          },
        })
      );
    } catch {
      window.dispatchEvent(
        new CustomEvent('notify', {
          detail: { message: 'Gagal menghubungi server saat mengecek URL.', type: 'error' },
        })
      );
    } finally {
      this.checkingSeoUrlId = null;
    }
  },

  urlPopupRunId: 0,
  urlPopupAbortController: null,

  stopBatchCheckSeoUrls() {
    this.urlPopupBatchStopRequested = true;
    this.urlPopupRunId += 1;
    if (this.urlPopupAbortController) {
      try {
        this.urlPopupAbortController.abort();
      } catch {
        // ignore abort errors
      }
      this.urlPopupAbortController = null;
    }
    this.urlPopupBatchChecking = false;
    this.checkingSeoUrlId = null;
    this.urlBatchWebsite = null;
    this.syncBackgroundHoldFlag();
  },

  requestBatchCheckSeoUrls(forceAll = false, statusFilter = '') {
    if (this.urlPopupLoading || this.urlPopupDiscovering || !this.urlPopupWebsite) return;
    if (this.isCurrentPopupBatchChecking) return;

    if (this.urlPopupBatchChecking && this.urlBatchWebsite?.id !== this.urlPopupWebsite?.id) {
      const target = this.urlPopupWebsite;
      const activeName = this.urlBatchWebsite?.name || 'website lain';
      const existingIdx = this.urlBatchQueue.findIndex((q) => q.website?.id === target.id);
      if (existingIdx !== -1) {
        this.urlBatchQueue.splice(existingIdx, 1, { website: target, forceAll, statusFilter });
      } else {
        this.urlBatchQueue.push({ website: target, forceAll, statusFilter });
      }

      window.dispatchEvent(
        new CustomEvent('notify', {
          detail: {
            message: `Pengecekan "${target.name}" akan dimulai setelah "${activeName}" selesai.`,
            type: 'success',
          },
        })
      );
      return;
    }

    if (forceAll && !statusFilter) {
      this.confirmResetBatchModal = true;
      return;
    }
    this.startBatchCheckSeoUrls(forceAll, null, statusFilter);
  },

  confirmResetAndStartBatch() {
    this.confirmResetBatchModal = false;
    this.startBatchCheckSeoUrls(true, null, '');
  },

  async startBatchCheckSeoUrls(forceAll = false, targetWebsite = null, statusFilter = '') {
    const batchWebsite = targetWebsite || this.urlPopupWebsite;
    if (this.urlPopupBatchChecking || !batchWebsite) return;
    if (!targetWebsite && (this.urlPopupLoading || this.urlPopupDiscovering)) return;

    const isViewingTarget = this.urlPopupWebsite?.id === batchWebsite.id;
    const pendingCount = isViewingTarget ? Number(this.urlPopupSummary?.pending || 0) : 1;
    const resumePendingOnly = !statusFilter && !forceAll && pendingCount > 0;

    let queue = [];
    if (isViewingTarget) {
      if (statusFilter) {
        queue = this.urlPopupItems.filter(
          (item) => Boolean(item?.check_url) && item.index_status === statusFilter
        );
      } else if (resumePendingOnly) {
        queue = this.urlPopupItems.filter(
          (item) => Boolean(item?.check_url) && (item.index_status || 'pending') === 'pending'
        );
      } else {
        queue = this.urlPopupItems.filter((item) => Boolean(item?.check_url));
      }
    }

    if (queue.length === 0 && batchWebsite?.list_url) {
      try {
        const qs = statusFilter
          ? `?status=${encodeURIComponent(statusFilter)}`
          : (resumePendingOnly ? '?status=pending' : '');
        const res = await fetch(`${batchWebsite.list_url}${qs}`, {
          headers: { Accept: 'application/json' },
        });
        const payload = await res.json().catch(() => ({}));
        if (res.ok && payload.ok && Array.isArray(payload.urls)) {
          queue = payload.urls.filter((item) => Boolean(item?.check_url));
          if (queue.length === 0 && resumePendingOnly && !statusFilter) {
            const allRes = await fetch(batchWebsite.list_url, {
              headers: { Accept: 'application/json' },
            });
            const allPayload = await allRes.json().catch(() => ({}));
            if (allRes.ok && allPayload.ok && Array.isArray(allPayload.urls)) {
              queue = allPayload.urls.filter((item) => Boolean(item?.check_url));
            }
          }
        }
      } catch {
        queue = [];
      }
    }

    if (queue.length === 0) return;

    const batchWebsiteId = batchWebsite.id;
    const runId = ++this.urlPopupRunId;
    const controller = new AbortController();
    this.urlPopupAbortController = controller;
    this.urlBatchWebsite = batchWebsite;
    this.urlPopupBatchChecking = true;
    this.syncBackgroundHoldFlag();
    this.urlPopupBatchStopRequested = false;
    this.urlPopupBatchDone = 0;
    this.urlPopupBatchTotal = queue.length;

    const csrfToken = document
      .querySelector('meta[name="csrf-token"]')
      ?.getAttribute('content');

    let succeeded = 0;
    let failed = 0;
    let aborted = false;

    try {
      for (const item of queue) {
        if (runId !== this.urlPopupRunId || this.urlPopupBatchStopRequested) {
          aborted = true;
          break;
        }

        this.checkingSeoUrlId = item.id;

        try {
          const response = await fetch(item.check_url, {
            method: 'POST',
            signal: controller.signal,
            headers: {
              Accept: 'application/json',
              'Content-Type': 'application/json',
              ...(csrfToken ? { 'X-CSRF-TOKEN': csrfToken } : {}),
            },
            body: JSON.stringify({}),
          });

          if (runId !== this.urlPopupRunId) {
            aborted = true;
            break;
          }

          const data = await response.json().catch(() => ({}));
          const ok = response.ok && Boolean(data.ok);

          if (ok && data.item) {
            if (this.urlPopupWebsite?.id === batchWebsiteId) {
              const idx = this.urlPopupItems.findIndex((row) => row.id === item.id);
              if (idx !== -1) {
                this.urlPopupItems.splice(idx, 1, data.item);
              }
              if (data.summary) {
                this.urlPopupSummary = data.summary;
              }
            }
            succeeded++;
          } else {
            failed++;
          }
        } catch (err) {
          if (err?.name === 'AbortError' || runId !== this.urlPopupRunId) {
            aborted = true;
            break;
          }
          failed++;
        }

        if (runId === this.urlPopupRunId) {
          this.urlPopupBatchDone++;
        }
      }
    } finally {
      const doneCount = this.urlPopupBatchDone;
      const totalCount = this.urlPopupBatchTotal;
      const batchName = batchWebsite?.name || 'Website';

      if (runId === this.urlPopupRunId) {
        this.checkingSeoUrlId = null;
        this.urlPopupBatchChecking = false;
        this.urlPopupBatchStopRequested = false;
        this.urlPopupAbortController = null;
        this.urlBatchWebsite = null;
        this.syncBackgroundHoldFlag();
      }

      if (doneCount > 0) {
        const msg = aborted
          ? `Cek index ${batchName} dihentikan (${doneCount}/${totalCount} URL tersimpan: ${succeeded} berhasil${failed > 0 ? `, ${failed} gagal` : ''}).`
          : `Cek index ${batchName} selesai untuk ${totalCount} URL (${succeeded} berhasil${failed > 0 ? `, ${failed} gagal` : ''}).`;

        window.dispatchEvent(
          new CustomEvent('notify', {
            detail: {
              message: msg,
              type: failed > 0 && succeeded === 0 ? 'error' : 'success',
            },
          })
        );
      }

      if (!aborted && this.urlBatchQueue.length > 0) {
        const nextJob = this.urlBatchQueue.shift();
        if (nextJob?.website) {
          setTimeout(() => {
            this.startBatchCheckSeoUrls(Boolean(nextJob.forceAll), nextJob.website, nextJob.statusFilter || '');
          }, 250);
        }
      }
    }
  },

  async checkAllPopupSeoUrls() {
    await this.startBatchCheckSeoUrls(false);
  },

  resolveDomainPic(url) {
    let host = '';
    try {
      host = new URL(url).hostname.toLowerCase().replace(/^www\./, '');
    } catch {
      return '';
    }

    const exceptions = new Set([
      'rekomendasi.or.id',
      'homecleaningsurabaya.com',
      'homecleaningsidoarjo.com',
      'cucikarpetsurabaya.com',
      'koperasi.or.id',
      'ktadigital.id',
      'vinsclean.com',
      'akfardwifarma.ac.id',
      'iainjambi.ac.id',
    ]);
    if (exceptions.has(host)) return '';

    const picMap = {
      // Arva (15)
      'laundrykarpetmasjid.com': 'Arva',
      'franchiselaundrymojokerto.com': 'Arva',
      'rumahywka.or.id': 'Arva',
      'munasprok.or.id': 'Arva',
      'kopertis4.or.id': 'Arva',
      'ilmawa.ac.id': 'Arva',
      'menarasiswa.ac.id': 'Arva',
      'nwu.ac.id': 'Arva',
      'ojs-untikaluwuk.ac.id': 'Arva',
      'poltekbajategal.ac.id': 'Arva',
      'staialhikmahtuban.ac.id': 'Arva',
      'staisw.ac.id': 'Arva',
      'stiebankbpdjateng.ac.id': 'Arva',
      'stikba.ac.id': 'Arva',
      'laundrykarpetsurabaya.com': 'Arva',
      // Yuda (16)
      'indoplasma.or.id': 'Yuda',
      'cargo.or.id': 'Yuda',
      'aidsindonesia.or.id': 'Yuda',
      'agpaii.or.id': 'Yuda',
      'smknhmoenadiungaran.sch.id': 'Yuda',
      'smkn9jakarta.sch.id': 'Yuda',
      'smkn3madiun.sch.id': 'Yuda',
      'laundrysofasidoarjo.com': 'Yuda',
      'laundrystrollersidoarjo.com': 'Yuda',
      'partnerbisnislaundry.com': 'Yuda',
      'raffclean.com': 'Yuda',
      'spesialiscucikarpetsidoarjo.com': 'Yuda',
      'vinscleanindonesia.com': 'Yuda',
      'kemitraanlaundry.com': 'Yuda',
      'jasacucistrollersurabaya.com': 'Yuda',
      'franchiselaundrykoin.com': 'Yuda',
      // Isat (15)
      'akbiduk.ac.id': 'Isat',
      'akperhusada.ac.id': 'Isat',
      'akpersumberwaras.ac.id': 'Isat',
      'alaqidah.ac.id': 'Isat',
      'fkipunmabanten.ac.id': 'Isat',
      'iai-agussalimmetro.ac.id': 'Isat',
      'ikabina.ac.id': 'Isat',
      'saudi.or.id': 'Isat',
      'pusmendik.or.id': 'Isat',
      'nocindonesia.or.id': 'Isat',
      'smanegeri1sindang.sch.id': 'Isat',
      'sman2-tsm.sch.id': 'Isat',
      'smkn2dps.sch.id': 'Isat',
      'ujian.or.id': 'Isat',
      'lp2msasbabel.ac.id': 'Isat',
    };

    return picMap[host] || '';
  },

  normalizeSheetGscStatus(item) {
    const raw = String(item?.coverage_state || item?.detail_hint || '').trim();
    const lower = raw.toLowerCase();

    if (lower.includes('crawled - currently not indexed')) return 'Crawled - currently not indexed';
    if (lower.includes('discovered - currently not indexed')) return 'Discovered - currently not indexed';
    if (lower.includes('unknown to google')) return 'URL is unknown to Google';
    if (lower.includes('noindex')) return 'Excluded by noindex tag';
    if (lower.includes('duplicate')) return 'Duplicate without user-selected canonical';
    if (lower.includes('soft 404') || lower.includes('redirect')) return 'Soft 404 / Redirect';

    return raw;
  },

  async copyTextToClipboard(text) {
    let copied = false;

    try {
      if (navigator.clipboard && window.isSecureContext) {
        await navigator.clipboard.writeText(text);
        copied = true;
      }
    } catch {
      copied = false;
    }

    if (!copied) {
      try {
        const ta = document.createElement('textarea');
        ta.value = text;
        ta.setAttribute('readonly', '');
        ta.style.position = 'fixed';
        ta.style.opacity = '0';
        document.body.appendChild(ta);
        ta.select();
        copied = document.execCommand('copy');
        document.body.removeChild(ta);
      } catch {
        copied = false;
      }
    }

    return copied;
  },

  async copySingleSeoUrl(item) {
    const url = item?.url;
    if (!url) return;

    const copied = await this.copyTextToClipboard(url);
    window.dispatchEvent(
      new CustomEvent('notify', {
        detail: {
          message: copied ? `URL disalin: ${url}` : 'Gagal menyalin URL ke clipboard.',
          type: copied ? 'success' : 'error',
        },
      })
    );
  },

  async copyNewlyIndexedUrls() {
    if (!this.urlPopupWebsite?.list_url) return;

    let rows = [];
    if (this.urlPopupFilterStatus === 'newly_indexed') {
      rows = this.urlPopupItems.filter((item) => Boolean(item?.url));
    } else if (this.urlPopupFilterStatus === '' || this.urlPopupFilterStatus === 'indexed') {
      rows = this.urlPopupItems.filter((item) => Boolean(item?.is_newly_indexed) && item?.url);
    }

    if (rows.length === 0) {
      try {
        const res = await fetch(`${this.urlPopupWebsite.list_url}?status=newly_indexed`, {
          headers: { Accept: 'application/json' },
        });
        const data = await res.json().catch(() => ({}));
        if (res.ok && data.ok && Array.isArray(data.urls)) {
          rows = data.urls.filter((item) => Boolean(item?.url));
        }
      } catch {
        rows = [];
      }
    }

    if (rows.length === 0) {
      window.dispatchEvent(
        new CustomEvent('notify', {
          detail: { message: 'Belum ada URL yang baru berubah menjadi terindeks.', type: 'error' },
        })
      );
      return;
    }

    const text = rows.map((item) => item.url).join('\n');
    const copied = await this.copyTextToClipboard(text);

    window.dispatchEvent(
      new CustomEvent('notify', {
        detail: {
          message: copied
            ? `${rows.length} URL baru terindeks berhasil disalin ke clipboard.`
            : 'Gagal menyalin ke clipboard browser.',
          type: copied ? 'success' : 'error',
        },
      })
    );
  },

  async copyNotIndexedUrls() {
    if (!this.urlPopupWebsite?.list_url) return;

    let rows = [];
    if (this.urlPopupFilterStatus === '' || this.urlPopupFilterStatus === 'not_indexed_yet') {
      rows = this.urlPopupItems.filter((item) => item?.index_status === 'not_indexed_yet' && item?.url);
    }

    if (rows.length === 0) {
      try {
        const res = await fetch(`${this.urlPopupWebsite.list_url}?status=not_indexed_yet`, {
          headers: { Accept: 'application/json' },
        });
        const data = await res.json().catch(() => ({}));
        if (res.ok && data.ok && Array.isArray(data.urls)) {
          rows = data.urls.filter((item) => Boolean(item?.url));
        }
      } catch {
        rows = [];
      }
    }

    if (rows.length === 0) {
      window.dispatchEvent(
        new CustomEvent('notify', {
          detail: { message: 'Tidak ada URL berstatus Belum Terindeks untuk disalin.', type: 'error' },
        })
      );
      return;
    }

    const text = rows
      .map((item) => {
        const status = this.normalizeSheetGscStatus(item);
        const pic = this.resolveDomainPic(item.url);
        return `${item.url}\t${status}\t${pic}\tBelum Request`;
      })
      .join('\n');
    const copied = await this.copyTextToClipboard(text);

    window.dispatchEvent(
      new CustomEvent('notify', {
        detail: {
          message: copied
            ? `${rows.length} URL + Status GSC + PIC + Belum Request berhasil disalin (paste di kolom URL Belum Terindex di Sheets).`
            : 'Gagal menyalin ke clipboard browser.',
          type: copied ? 'success' : 'error',
        },
      })
    );
  },
}));

Alpine.data('vpsPage', (config = {}) => ({
  openVpsModal: Boolean(config.reopenModal),
  isEdit: Boolean(config.isEdit),
  editId: config.editId || null,
  storeUrl: config.storeUrl || '/vps',
  name: config.old?.name || '',
  ipAddress: config.old?.ip_address || '',
  agentEndpointUrl: config.old?.agent_endpoint_url || '',
  thresholdPercent: Number(config.old?.threshold_percent ?? 85),
  isSubmitting: false,

  deleteTarget: null,
  isDeleting: false,

  telemetryMap: config.telemetry && typeof config.telemetry === 'object' ? config.telemetry : {},
  selectedVpsId: config.initialInspectId ? String(config.initialInspectId) : '',
  hoveredPointIndex: null,

  get selectedTelemetry() {
    if (!this.selectedVpsId) return null;
    return this.telemetryMap[String(this.selectedVpsId)] || null;
  },

  get formAction() {
    return this.isEdit && this.editId
      ? `${this.storeUrl}/${this.editId}`
      : this.storeUrl;
  },

  openCurveDetail(serverId) {
    if (!serverId) return;
    this.selectedVpsId = String(serverId);
    this.hoveredPointIndex = null;
    this.$nextTick(() => {
      document
        .getElementById('vps-telemetry-panel')
        ?.scrollIntoView({ behavior: 'smooth', block: 'start' });
    });
  },

  closeCurveDetail() {
    this.selectedVpsId = '';
    this.hoveredPointIndex = null;
  },

  metricTone(value, threshold = 85) {
    const val = Number(value || 0);
    const limit = Math.max(1, Number(threshold || 85));
    const warnLimit = Math.max(0, limit - 10);
    if (val >= limit) return 'tone-danger';
    if (val >= warnLimit) return 'tone-warn';
    return 'tone-ok';
  },

  metricStatusLabel(value, threshold = 85) {
    const val = Number(value || 0);
    const limit = Math.max(1, Number(threshold || 85));
    const warnLimit = Math.max(0, limit - 10);
    if (val >= 95 && val >= limit) return 'Kritis / Penuh';
    if (val >= limit) return 'Melewati Ambang';
    if (val >= warnLimit) return 'Mendekati Ambang';
    return 'Normal';
  },

  formatPercent(value) {
    const num = Math.round(Number(value || 0) * 10) / 10;
    return `${num.toLocaleString('id-ID', {
      minimumFractionDigits: Number.isInteger(num) ? 0 : 1,
      maximumFractionDigits: 1,
    })}%`;
  },

  formatStorageGb(gb) {
    const num = Number(gb);
    if (!Number.isFinite(num) || num < 0) return '—';
    if (num > 0 && num < 1) {
      const mb = Math.round(num * 1024);
      return `${mb.toLocaleString('id-ID')} MB`;
    }
    if (num >= 1024) {
      const tb = Math.round((num / 1024) * 100) / 100;
      const decimals = Number.isInteger(tb) ? 0 : (Math.round(tb * 10) / 10 === tb ? 1 : 2);
      return `${tb.toLocaleString('id-ID', { minimumFractionDigits: decimals, maximumFractionDigits: decimals })} TB`;
    }
    const rounded = Math.round(num * 100) / 100;
    const decimals = Number.isInteger(rounded) ? 0 : (Math.round(rounded * 10) / 10 === rounded ? 1 : 2);
    return `${rounded.toLocaleString('id-ID', { minimumFractionDigits: decimals, maximumFractionDigits: decimals })} GB`;
  },

  formatMetricPoint(percent, totalGb) {
    const cap = Number(totalGb || 0);
    if (cap > 0) {
      const clamped = Math.max(0, Math.min(100, Number(percent || 0)));
      return this.formatStorageGb((clamped / 100) * cap);
    }
    return this.formatPercent(percent);
  },

  formatMetricUsedOfTotal(percent, totalGb, usedGb = null) {
    const cap = Number(totalGb || 0);
    if (cap > 0) {
      const clamped = Math.max(0, Math.min(100, Number(percent || 0)));
      const resolvedUsed =
        usedGb !== null && usedGb !== undefined && Number.isFinite(Number(usedGb))
          ? Math.max(0, Number(usedGb))
          : (clamped / 100) * cap;
      return `${this.formatStorageGb(resolvedUsed)} / ${this.formatStorageGb(cap)}`;
    }
    return this.formatPercent(percent);
  },

  formatRamUsedOfTotal(percent, totalGb, usedGb = null) {
    const pctText = this.formatPercent(percent);
    const cap = Number(totalGb || 0);
    if (cap > 0) {
      const clamped = Math.max(0, Math.min(100, Number(percent || 0)));
      const resolvedUsed =
        usedGb !== null && usedGb !== undefined && Number.isFinite(Number(usedGb))
          ? Math.max(0, Number(usedGb))
          : (clamped / 100) * cap;
      return `${pctText} (${this.formatStorageGb(resolvedUsed)} / ${this.formatStorageGb(cap)})`;
    }
    return pctText;
  },

  formatMetricRemaining(percent, totalGb, threshold = 85, freeGb = null) {
    const cap = Number(totalGb || 0);
    if (cap > 0) {
      const clamped = Math.max(0, Math.min(100, Number(percent || 0)));
      const remGb =
        freeGb !== null && freeGb !== undefined && Number.isFinite(Number(freeGb))
          ? Math.max(0, Number(freeGb))
          : ((100 - clamped) / 100) * cap;
      return `Sisa ${this.formatStorageGb(remGb)} • Ambang ${threshold}%`;
    }
    return `Ambang batas: ${threshold}%`;
  },

  formatAxisTick(pct, totalGb) {
    const cap = Number(totalGb || 0);
    if (cap > 0) {
      if (pct <= 0) return '0';
      return this.formatStorageGb((pct / 100) * cap);
    }
    return `${pct}%`;
  },

  buildCurveGeometry(series, key, threshold = 85) {
    const left = 56;
    const right = 16;
    const top = 16;
    const bottom = 26;
    const width = 600;
    const height = 176;
    const plotW = width - left - right;
    const plotH = height - top - bottom;
    const baseY = top + plotH;

    const clamp = (val, min, max) => Math.max(min, Math.min(max, val));
    const thrVal = clamp(Number(threshold || 85), 0, 100);
    const thresholdY = Number((top + plotH - (thrVal / 100) * plotH).toFixed(1));

    if (!Array.isArray(series) || series.length === 0) {
      return {
        points: [],
        linePath: '',
        areaPath: '',
        thresholdY,
        minVal: 0,
        maxVal: 0,
        avgVal: 0,
      };
    }

    const values = series.map((item) => clamp(Number(item?.[key] ?? 0), 0, 100));
    const minVal = Math.min(...values);
    const maxVal = Math.max(...values);
    const avgVal = values.reduce((sum, v) => sum + v, 0) / values.length;

    const points = series.map((item, idx) => {
      const val = values[idx];
      const x =
        series.length === 1
          ? left + plotW / 2
          : left + (idx / (series.length - 1)) * plotW;
      const y = top + plotH - (val / 100) * plotH;

      return {
        idx,
        x: Number(x.toFixed(1)),
        y: Number(y.toFixed(1)),
        val,
        timeLabel: item.time_label || '-',
        fullTime: item.full_time || '-',
      };
    });

    if (points.length === 1) {
      return {
        points,
        linePath: '',
        areaPath: '',
        thresholdY,
        minVal,
        maxVal,
        avgVal,
      };
    }

    let linePath = `M ${points[0].x} ${points[0].y}`;
    for (let i = 0; i < points.length - 1; i += 1) {
      const p0 = points[Math.max(0, i - 1)];
      const p1 = points[i];
      const p2 = points[i + 1];
      const p3 = points[Math.min(points.length - 1, i + 2)];

      const cp1x = Number((p1.x + (p2.x - p0.x) / 6).toFixed(1));
      const cp1y = Number(clamp(p1.y + (p2.y - p0.y) / 6, top, baseY).toFixed(1));
      const cp2x = Number((p2.x - (p3.x - p1.x) / 6).toFixed(1));
      const cp2y = Number(clamp(p2.y - (p3.y - p1.y) / 6, top, baseY).toFixed(1));

      linePath += ` C ${cp1x} ${cp1y}, ${cp2x} ${cp2y}, ${p2.x} ${p2.y}`;
    }

    const first = points[0];
    const last = points[points.length - 1];
    const areaPath = `${linePath} L ${last.x} ${baseY} L ${first.x} ${baseY} Z`;

    return {
      points,
      linePath,
      areaPath,
      thresholdY,
      minVal,
      maxVal,
      avgVal,
    };
  },

  openCreate() {
    this.isEdit = false;
    this.editId = null;
    this.name = '';
    this.ipAddress = '';
    this.agentEndpointUrl = '';
    this.thresholdPercent = 85;
    this.isSubmitting = false;
    this.openVpsModal = true;
  },

  openEdit(server) {
    this.isEdit = true;
    this.editId = server.id;
    this.name = server.name || '';
    this.ipAddress = server.ip_address || '';
    this.agentEndpointUrl = server.agent_endpoint_url || '';
    this.thresholdPercent = Number(server.threshold_percent ?? 85);
    this.isSubmitting = false;
    this.openVpsModal = true;
  },

  closeModal() {
    if (this.isSubmitting) return;
    this.openVpsModal = false;
  },

  openDelete(server) {
    this.isDeleting = false;
    this.deleteTarget = server;
  },

  closeDelete() {
    if (this.isDeleting) return;
    this.deleteTarget = null;
  },
}));

Alpine.data('logsPage', (initialLog = null) => ({
  selectedLog: initialLog,
  aiLogsCache: initialLog?.id ? { [initialLog.id]: initialLog } : {},
  isAnalyzing: false,
  isResolving: false,
  isRechecking: false,

  selectLog(log) {
    this.isAnalyzing = false;
    this.isResolving = false;
    this.isRechecking = false;
    this.selectedLog =
      log?.id && this.aiLogsCache[log.id] ? this.aiLogsCache[log.id] : log;
  },

  closeDrawer() {
    this.selectedLog = null;
  },

  async analyzeAiLog() {
    return runAiDiagnosisOnDrawer(this, 'selectedLog');
  },
}));

Alpine.data('whatsappPage', (config = {}) => ({
  showToken: false,
  tokenInput: '',
  recipientInput: config.targetRecipient || '',
  maskedToken: config.maskedToken || '',
  isSaving: false,
  isTesting: false,

  async copyToken() {
    const val = this.tokenInput.trim() || this.maskedToken || '';
    if (!val) {
      window.dispatchEvent(
        new CustomEvent('notify', {
          detail: { message: 'Belum ada token Fonnte untuk disalin.', type: 'error' },
        })
      );
      return;
    }
    try {
      await navigator.clipboard.writeText(val);
      window.dispatchEvent(
        new CustomEvent('notify', {
          detail: { message: 'Token berhasil disalin ke papan klip.', type: 'success' },
        })
      );
    } catch {
      window.dispatchEvent(
        new CustomEvent('notify', {
          detail: { message: 'Gagal menyalin token.', type: 'error' },
        })
      );
    }
  },

  submitTestForm() {
    const form = this.$refs.testForm;
    if (!form || this.isTesting) return;
    this.isTesting = true;
    form.submit();
  },
}));

Alpine.data('seoPage', (config = {}) => ({
  openPropertyModal: Boolean(config.reopenPropertyModal),
  isEditProperty: false,
  editPropertyId: null,
  propForm: {
    website_id: '',
    name: '',
    base_url: '',
    gsc_site_url: '',
    sitemap_url: '',
    preferred_method: 'auto',
    check_interval_minutes: 1440,
    is_active: true,
    has_gsc_credentials: false,
  },

  openUrlModal: Boolean(config.reopenUrlModal),
  selectedPropertyId: config.selectedPropertyId || '',
  openSerpModal: false,
  serpTestUrl: '',
  deletePropertyTarget: null,

  detailUrl: null,
  isSubmitting: false,
  isRechecking: false,
  testingGscId: null,

  openCreateProperty() {
    this.isEditProperty = false;
    this.editPropertyId = null;
    this.propForm = {
      website_id: '',
      name: '',
      base_url: '',
      gsc_site_url: '',
      sitemap_url: '',
      preferred_method: 'auto',
      check_interval_minutes: 1440,
      is_active: true,
      has_gsc_credentials: false,
    };
    this.isSubmitting = false;
    this.openPropertyModal = true;
  },

  openEditProperty(prop) {
    this.isEditProperty = true;
    this.editPropertyId = prop.id;
    this.propForm = {
      website_id: prop.website_id ? String(prop.website_id) : '',
      name: prop.name || '',
      base_url: prop.base_url || '',
      gsc_site_url: prop.gsc_site_url || '',
      sitemap_url: prop.sitemap_url || '',
      preferred_method: prop.preferred_method || 'auto',
      check_interval_minutes: Number(prop.check_interval_minutes || 1440),
      is_active: Boolean(prop.is_active),
      has_gsc_credentials: Boolean(prop.has_gsc_credentials),
    };
    this.isSubmitting = false;
    this.openPropertyModal = true;
  },

  openDetail(item) {
    this.isRechecking = false;
    this.detailUrl = item;
  },

  closeDetail() {
    this.detailUrl = null;
  },

  closeModals() {
    if (this.isSubmitting) return;
    this.openPropertyModal = false;
    this.openUrlModal = false;
    this.openSerpModal = false;
    this.deletePropertyTarget = null;
  },

  async testGscConnection(propertyId) {
    if (!propertyId || this.testingGscId) return;

    this.testingGscId = propertyId;
    const csrfToken = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content');

    try {
      const response = await fetch(`/seo-indexing/properties/${propertyId}/test-gsc`, {
        method: 'POST',
        headers: {
          Accept: 'application/json',
          ...(csrfToken ? { 'X-CSRF-TOKEN': csrfToken } : {}),
        },
      });
      const data = await response.json().catch(() => ({}));
      window.dispatchEvent(
        new CustomEvent('notify', {
          detail: {
            message: data.message || (response.ok ? 'Koneksi GSC berhasil.' : 'Uji koneksi GSC gagal.'),
            type: response.ok && data.success ? 'success' : 'error',
          },
        })
      );
    } catch {
      window.dispatchEvent(
        new CustomEvent('notify', {
          detail: { message: 'Gagal menghubungi server untuk uji GSC.', type: 'error' },
        })
      );
    } finally {
      this.testingGscId = null;
    }
  },
}));

Alpine.data('incidentCorrelationPanel', (initialState = {}, correlateUrl = '/dashboard/correlate') => ({
  correlation: {
    has_correlation: false,
    cached: false,
    active_count: 0,
    title: null,
    root_cause: null,
    priority_steps: [],
    affected_targets: [],
    analyzed_at: null,
    message: '',
    ...initialState,
  },
  correlateUrl,
  isLoading: false,

  async analyzeCorrelation() {
    if (this.isLoading || !this.correlateUrl) return;
    this.isLoading = true;

    const csrfToken = document
      .querySelector('meta[name="csrf-token"]')
      ?.getAttribute('content');

    try {
      const response = await fetch(this.correlateUrl, {
        method: 'POST',
        headers: {
          Accept: 'application/json',
          'Content-Type': 'application/json',
          ...(csrfToken ? { 'X-CSRF-TOKEN': csrfToken } : {}),
        },
        body: JSON.stringify({ force: true }),
      });

      const data = await response.json().catch(() => ({}));
      const ok = response.ok && Boolean(data.success);

      if (ok) {
        this.correlation = {
          ...this.correlation,
          ...data,
        };
      }

      window.dispatchEvent(
        new CustomEvent('notify', {
          detail: {
            message:
              data.message ||
              (ok ? 'Analisa korelasi insiden AI selesai.' : 'Gagal menganalisa korelasi insiden.'),
            type: ok ? 'success' : 'error',
          },
        })
      );
    } catch {
      window.dispatchEvent(
        new CustomEvent('notify', {
          detail: { message: 'Gagal menghubungi server untuk analisa korelasi AI.', type: 'error' },
        })
      );
    } finally {
      this.isLoading = false;
    }
  },
}));

window.Alpine = Alpine;
Alpine.start();

/**
 * Enable live-search (without pressing Enter) on all filter-bar search inputs
 * across Websites, Error Logs, Notifications, and SEO & Live Indexing pages.
 *
 * - Non-paginated tables (all rows already in DOM): 0ms instant client-side filtering.
 * - Paginated tables (e.g. 284 websites across 12 pages): snappy 150ms debounced
 *   server search with in-memory response cache and NO false "Tidak ada hasil" flash.
 */
function initLiveFilterSearch() {
  const forms = Array.from(document.querySelectorAll('form.filter-bar'));

  forms.forEach((form) => {
    const searchInput = form.querySelector('input[type="search"][name="search"]');
    if (!searchInput) return;

    const container = form.parentElement;
    const allPanels = Array.from(document.querySelectorAll('.table-panel'));
    const targetPanel =
      container?.querySelector(':scope > .table-panel') ||
      form.nextElementSibling?.closest('.table-panel') ||
      allPanels[0];

    if (!targetPanel) return;

    const panelIndex = allPanels.indexOf(targetPanel);
    const sectionHeaderHeading = container?.querySelector(':scope > .section-header h2') || null;
    const allHeadings = sectionHeaderHeading
      ? Array.from(document.querySelectorAll('.section-header h2'))
      : [];
    const headingIndex = sectionHeaderHeading ? allHeadings.indexOf(sectionHeaderHeading) : -1;

    const initialSearchVal = (searchInput.value || '').trim();
    const isPaginatedPage =
      initialSearchVal !== '' ||
      Boolean(targetPanel.querySelector('a[href*="page="], .pagination, .pagination-controls'));

    const responseCache = new Map();
    // Seed cache with initial page HTML so clearing search is 0ms instant
    const initialUrl = new URL(window.location.href).toString();
    responseCache.set(initialUrl, {
      panelHtml: targetPanel.innerHTML,
      headingText: sectionHeaderHeading ? sectionHeaderHeading.textContent : null,
    });

    let debounceTimer = null;
    let activeController = null;
    let requestSeq = 0;

    const applyClientFilter = (rawQuery) => {
      const tbody = targetPanel.querySelector('tbody');
      if (!tbody) return;

      const query = (rawQuery || '').trim().toLowerCase();
      const tokens = query === '' ? [] : query.split(/\s+/).filter(Boolean);

      const existingDynamicEmpty = tbody.querySelector('tr[data-live-search-empty="1"]');
      if (existingDynamicEmpty) {
        existingDynamicEmpty.remove();
      }

      const dataRows = Array.from(tbody.querySelectorAll('tr')).filter(
        (tr) => !tr.querySelector('.empty-box')
      );

      if (dataRows.length === 0) return;

      let visibleCount = 0;
      dataRows.forEach((tr) => {
        if (tokens.length === 0) {
          tr.style.display = '';
          visibleCount++;
          return;
        }

        const rowText = (tr.textContent || '').toLowerCase();
        const isMatch = tokens.every((token) => rowText.includes(token));
        tr.style.display = isMatch ? '' : 'none';
        if (isMatch) visibleCount++;
      });

      if (visibleCount === 0 && tokens.length > 0) {
        const colCount =
          targetPanel.querySelectorAll('thead th').length ||
          dataRows[0]?.children.length ||
          1;
        const emptyRow = document.createElement('tr');
        emptyRow.setAttribute('data-live-search-empty', '1');
        const td = document.createElement('td');
        td.colSpan = colCount;
        td.style.textAlign = 'center';
        td.style.padding = '28px 16px';
        td.style.color = 'var(--muted)';
        td.style.fontSize = '13px';
        td.textContent = `Tidak ada hasil yang cocok untuk "${rawQuery.trim()}".`;
        emptyRow.appendChild(td);
        tbody.appendChild(emptyRow);
      }
    };

    const buildRequestUrl = () => {
      const actionUrl = new URL(
        form.getAttribute('action') || window.location.href,
        window.location.origin
      );
      const params = new URLSearchParams();
      const formData = new FormData(form);

      for (const [key, value] of formData.entries()) {
        const str = typeof value === 'string' ? value.trim() : '';
        if (key === 'page') continue;
        if (str !== '' || key === 'tab') {
          params.set(key, str);
        }
      }

      actionUrl.search = params.toString();
      return actionUrl.toString();
    };

    const applyServerSnapshot = (snapshot, nextUrl) => {
      targetPanel.innerHTML = snapshot.panelHtml;
      if (sectionHeaderHeading && snapshot.headingText !== null) {
        sectionHeaderHeading.textContent = snapshot.headingText;
      }
      window.history.replaceState(null, '', nextUrl);
    };

    const runServerSearch = async () => {
      const nextUrl = buildRequestUrl();
      const mySeq = ++requestSeq;

      if (responseCache.has(nextUrl)) {
        if (activeController) activeController.abort();
        targetPanel.style.opacity = '';
        applyServerSnapshot(responseCache.get(nextUrl), nextUrl);
        return;
      }

      if (activeController) {
        activeController.abort();
      }
      activeController = new AbortController();

      targetPanel.style.transition = 'opacity 100ms ease';
      targetPanel.style.opacity = '0.6';

      try {
        const response = await fetch(nextUrl, {
          method: 'GET',
          headers: {
            'X-Requested-With': 'XMLHttpRequest',
            'X-Live-Search': '1',
          },
          signal: activeController.signal,
        });

        if (!response.ok || mySeq !== requestSeq) return;

        const html = await response.text();
        if (mySeq !== requestSeq) return;

        const doc = new DOMParser().parseFromString(html, 'text/html');
        const nextPanels = Array.from(doc.querySelectorAll('.table-panel'));
        const nextPanel = nextPanels[panelIndex] || nextPanels[0];

        if (!nextPanel) return;

        let nextHeadingText = null;
        if (sectionHeaderHeading && headingIndex >= 0) {
          const nextHeadings = Array.from(doc.querySelectorAll('.section-header h2'));
          if (nextHeadings[headingIndex]) {
            nextHeadingText = nextHeadings[headingIndex].textContent;
          }
        }

        const snapshot = {
          panelHtml: nextPanel.innerHTML,
          headingText: nextHeadingText,
        };
        responseCache.set(nextUrl, snapshot);
        applyServerSnapshot(snapshot, nextUrl);
      } catch (err) {
        if (err?.name === 'AbortError') return;
      } finally {
        if (mySeq === requestSeq) {
          targetPanel.style.opacity = '';
        }
      }
    };

    const triggerSearch = (immediate = false) => {
      if (!isPaginatedPage) {
        // All rows are in the DOM -> 0ms instant client-side filter!
        applyClientFilter(searchInput.value);
        return;
      }

      // Paginated table (e.g. 284 websites): search across ALL pages via server,
      // never flash a false "Tidak ada hasil" from Page 1 only!
      clearTimeout(debounceTimer);
      if (immediate) {
        runServerSearch();
      } else {
        debounceTimer = setTimeout(runServerSearch, 150);
      }
    };

    searchInput.addEventListener('input', () => triggerSearch(false));
    searchInput.addEventListener('search', () => triggerSearch(true));

    // Prevent Enter from reloading the page or clearing typed search text
    searchInput.addEventListener('keydown', (event) => {
      if (event.key === 'Enter') {
        event.preventDefault();
        triggerSearch(true);
      }
    });

    form.addEventListener('submit', (event) => {
      event.preventDefault();
      triggerSearch(true);
    });
  });
}

if (document.readyState === 'loading') {
  document.addEventListener('DOMContentLoaded', initLiveFilterSearch);
} else {
  initLiveFilterSearch();
}
