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
  lastCheckedAt: config.lastCheckedAt || null,
  lastCheckedWib: config.lastCheckedWib || 'Belum dicek',
  statusUrl: config.statusUrl || '/monitoring/status',
  pollTimer: null,
  isReloading: false,

  init() {
    this.pollTimer = window.setInterval(() => {
      this.pollStatus();
    }, 15000);

    document.addEventListener('visibilitychange', () => {
      if (!document.hidden) {
        this.pollStatus();
      }
    });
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

        if (!this.hasActiveOverlay()) {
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

    if (!this.isOpen) {
      this.unreadCount += 1;
    }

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
      this.unreadCount = 0;
      this.activeToast = null;
    }
  },
}));

Alpine.data('websitePage', (config = {}) => ({
  openAddModal: Boolean(config.reopenModal),
  isEdit: Boolean(config.isEdit),
  editId: config.editId || null,
  storeUrl: config.storeUrl || '/websites',
  name: config.old?.name || '',
  techStack: config.old?.tech_stack || 'React + Laravel',
  url: config.old?.url || '',
  checkCategory: config.old?.check_category || 'live_and_system',
  loginEndpointUrl: config.old?.login_endpoint_url || '',
  dummyEmail: config.old?.dummy_email || '',
  dummyPassword: '',
  hasDummyPassword: Boolean(config.old?.has_dummy_password),
  interval: Number(config.old?.check_interval_minutes || 5),
  showPassword: false,
  isSubmitting: false,

  deleteTarget: null,
  isDeleting: false,

  debugLog: null,
  aiLogsCache: {},
  isAnalyzing: false,
  isResolving: false,
  isRechecking: false,

  get formAction() {
    return this.isEdit && this.editId
      ? `${this.storeUrl}/${this.editId}`
      : this.storeUrl;
  },

  openCreate() {
    this.isEdit = false;
    this.editId = null;
    this.name = '';
    this.techStack = 'React + Laravel';
    this.url = '';
    this.checkCategory = 'live_and_system';
    this.loginEndpointUrl = '';
    this.dummyEmail = '';
    this.dummyPassword = '';
    this.hasDummyPassword = false;
    this.interval = 5;
    this.showPassword = false;
    this.isSubmitting = false;
    this.openAddModal = true;
  },

  openEdit(website) {
    this.isEdit = true;
    this.editId = website.id;
    this.name = website.name || '';
    this.techStack = website.tech_stack || 'React + Laravel';
    this.url = website.url || '';
    this.checkCategory = website.check_category || 'live_only';
    this.loginEndpointUrl = website.login_endpoint_url || '';
    this.dummyEmail = website.dummy_email || '';
    this.dummyPassword = '';
    this.hasDummyPassword = Boolean(website.has_dummy_password);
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
    this.debugLog =
      logPayload?.id && this.aiLogsCache[logPayload.id]
        ? this.aiLogsCache[logPayload.id]
        : logPayload;
  },

  closeDebug() {
    this.debugLog = null;
  },

  async analyzeAiLog() {
    return runAiDiagnosisOnDrawer(this, 'debugLog');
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

  get formAction() {
    return this.isEdit && this.editId
      ? `${this.storeUrl}/${this.editId}`
      : this.storeUrl;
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

window.Alpine = Alpine;
Alpine.start();
