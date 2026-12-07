import Alpine from 'alpinejs';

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
    this.isResolving = false;
    this.isRechecking = false;
    this.debugLog = logPayload;
  },

  closeDebug() {
    this.debugLog = null;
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
  isResolving: false,
  isRechecking: false,

  selectLog(log) {
    this.isResolving = false;
    this.isRechecking = false;
    this.selectedLog = log;
  },

  closeDrawer() {
    this.selectedLog = null;
  },
}));

Alpine.data('whatsappPage', (config = {}) => ({
  isActive: Boolean(config.isActive),
  showToken: false,
  tokenInput: '',
  recipientInput: config.targetRecipient || '',
  maskedToken: config.maskedToken || '',
  activeScenario: 'redirect',
  isSaving: false,
  isTesting: false,

  scenarios: {
    redirect: {
      label: 'Redirect Asing',
      time: '14:25',
      status: 'Terdeteksi Redirect ke URL Asing',
      target: 'https://ardatamedia.co.id',
      isTargetUrl: true,
      details: [
        { label: 'Kode HTTP', value: '302 Found', mono: true, isUrl: false },
        {
          label: 'Dialihkan ke',
          value: 'https://domain-asing.xyz/promo',
          mono: false,
          isUrl: true,
        },
      ],
    },
    down: {
      label: 'Website Down',
      time: '14:22',
      status: 'Website tidak dapat diakses',
      target: 'https://promo.ardatamedia.co.id',
      isTargetUrl: true,
      details: [
        {
          label: 'Kode HTTP',
          value: '503 Service Unavailable',
          mono: true,
          isUrl: false,
        },
      ],
    },
    login: {
      label: 'Login Gagal',
      time: '14:24',
      status: 'Simulasi Login Gagal',
      target: 'https://app.klien-retail.id',
      isTargetUrl: true,
      details: [
        {
          label: 'Kode HTTP',
          value: '504 Gateway Timeout',
          mono: true,
          isUrl: false,
        },
      ],
    },
    vps: {
      label: 'VPS Penuh',
      time: '14:18',
      status: 'Penggunaan penyimpanan melewati ambang batas',
      target: 'VPS-Client-Web-02',
      isTargetUrl: false,
      details: [
        {
          label: 'Penggunaan',
          value: '92% (184 / 200 GB)',
          mono: true,
          isUrl: false,
        },
      ],
    },
  },

  get currentScenario() {
    return this.scenarios[this.activeScenario] || this.scenarios.redirect;
  },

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
