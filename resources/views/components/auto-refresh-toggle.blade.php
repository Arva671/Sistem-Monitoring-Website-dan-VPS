<div
    class="auto-refresh-control"
    x-data="{
        enabled: localStorage.getItem('ardata_auto_refresh') === '1',
        refreshing: false,
        timer: null,
        init() {
            if (this.enabled) {
                this.startPolling();
            }
        },
        toggle() {
            this.enabled = !this.enabled;
            localStorage.setItem('ardata_auto_refresh', this.enabled ? '1' : '0');
            if (this.enabled) {
                this.startPolling();
            } else {
                this.stopPolling();
            }
        },
        startPolling() {
            this.stopPolling();
            this.timer = setInterval(() => this.pollNow(), 30000);
        },
        stopPolling() {
            if (this.timer) {
                clearInterval(this.timer);
                this.timer = null;
            }
        },
        async pollNow() {
            if (this.refreshing || document.hidden) return;
            this.refreshing = true;
            try {
                await fetch('/monitoring/status', {
                    headers: { Accept: 'application/json' },
                    credentials: 'same-origin',
                    cache: 'no-store'
                });
                const overlays = document.querySelectorAll('.modal-backdrop, .debug-drawer-overlay, .debug-drawer');
                const hasOverlay = Array.from(overlays).some((el) => {
                    const rect = el.getBoundingClientRect();
                    return rect.width > 0 && rect.height > 0;
                });
                if (!hasOverlay) {
                    window.location.reload();
                    return;
                }
            } catch (e) {
                // ignore transient network errors
            } finally {
                this.refreshing = false;
            }
        }
    }"
    @beforeunload.window="stopPolling()"
>
    <button
        type="button"
        role="switch"
        :aria-checked="enabled ? 'true' : 'false'"
        class="button auto-refresh-btn"
        :class="enabled ? 'is-active' : ''"
        :style="enabled
            ? 'background: #dcfce7; border-color: #86efac; color: #166534;'
            : 'background: #e5e7eb; border-color: #d1d5db; color: #4b5563;'"
        @click="toggle()"
        title="Muat ulang data otomatis setiap 30 detik tanpa reload penuh"
    >
        <span class="status-dot" :style="enabled ? 'background: #22c55e;' : 'background: #6b7280;'"></span>
        <span>Auto-Refresh (30d)</span>
        <span class="mono" style="font-size: 11px; font-weight: 700;" x-text="enabled ? (refreshing ? '• Sync...' : 'ON') : 'OFF'">OFF</span>
    </button>
</div>
