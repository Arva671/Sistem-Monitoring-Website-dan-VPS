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

Alpine.data('toastManager', (initialSuccess = null, initialError = null) => ({
  toasts: [],

  init() {
    if (initialSuccess) {
      this.push(initialSuccess, 'success');
    }
    if (initialError) {
      this.push(initialError, 'error');
    }
  },

  push(message, type = 'success') {
    if (!message) return;
    const id = `${Date.now()}-${Math.random().toString(36).slice(2, 7)}`;
    this.toasts.push({ id, message, type });
    window.setTimeout(() => {
      this.dismiss(id);
    }, 4500);
  },

  dismiss(id) {
    this.toasts = this.toasts.filter((item) => item.id !== id);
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
