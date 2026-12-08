<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="utf-8" />
    <meta name="viewport" content="width=device-width, initial-scale=1.0" />
    @hasSection('title')
        <title>@yield('title') — Ardata Monitor</title>
    @else
        <title>Ardata Monitor — Sistem Monitoring Website &amp; Server VPS</title>
    @endif
    <meta
        name="description"
        content="Memantau kesehatan website dan server VPS secara real time, mencatat insiden, serta mengirim alert WhatsApp otomatis untuk membantu tim IT merespons gangguan dengan cepat."
    />
    <meta name="csrf-token" content="{{ csrf_token() }}" />
    <link rel="icon" type="image/svg+xml" href="{{ asset('ardata.svg') }}" />
    <link rel="preconnect" href="https://fonts.googleapis.com" />
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin />
    <link
        href="https://fonts.googleapis.com/css2?family=Inter:wght@400..800&family=JetBrains+Mono:wght@400;500;600&display=swap"
        rel="stylesheet"
    />
    @vite(['resources/css/app.css', 'resources/js/app.js'])
</head>
<body>
    <div
        class="app-shell"
        x-data="{ mobileNavOpen: false }"
        @keydown.escape.window="mobileNavOpen = false"
    >
        <div
            class="sidebar-backdrop"
            x-show="mobileNavOpen"
            x-cloak
            x-transition.opacity.duration.150ms
            @click="mobileNavOpen = false"
            aria-hidden="true"
        ></div>

        <aside class="sidebar" :class="mobileNavOpen ? 'is-open' : ''">
            <div class="sidebar-brand-row">
                <a class="brand" href="{{ route('dashboard') }}" @click="mobileNavOpen = false">
                    <span class="brand-symbol">
                        <x-ardata-logo :width="34" :height="32" />
                    </span>
                    <span>
                        <strong>Ardata Monitor</strong>
                        <small>PT Ardata Media</small>
                    </span>
                </a>
                <button
                    type="button"
                    class="icon-button sidebar-close-btn"
                    aria-label="Tutup menu navigasi"
                    @click="mobileNavOpen = false"
                >
                    <svg aria-hidden="true" class="icon" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round">
                        <path d="m6 6 12 12M18 6 6 18"></path>
                    </svg>
                </button>
            </div>

            <nav class="navigation" aria-label="Navigasi utama">
                <p>Pemantauan</p>

                <a
                    href="{{ route('dashboard') }}"
                    @if(request()->routeIs('dashboard')) aria-current="page" @endif
                >
                    <svg aria-hidden="true" class="icon" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round">
                        <rect x="3.5" y="3.5" width="7" height="7" rx="1.3"></rect>
                        <rect x="13.5" y="3.5" width="7" height="7" rx="1.3"></rect>
                        <rect x="3.5" y="13.5" width="7" height="7" rx="1.3"></rect>
                        <rect x="13.5" y="13.5" width="7" height="7" rx="1.3"></rect>
                    </svg>
                    <span>Dashboard Overview</span>
                    @if(request()->routeIs('dashboard'))
                        <svg aria-hidden="true" class="icon" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round">
                            <path d="m9 6.5 5.5 5.5L9 17.5"></path>
                        </svg>
                    @endif
                </a>

                <a
                    href="{{ route('websites.index') }}"
                    @if(request()->routeIs('websites.*')) aria-current="page" @endif
                >
                    <svg aria-hidden="true" class="icon" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round">
                        <circle cx="12" cy="12" r="8.5"></circle>
                        <path d="M3.5 12h17M12 3.5a13 13 0 0 1 0 17 13 13 0 0 1 0-17Z"></path>
                    </svg>
                    <span>Manajemen Website</span>
                    @if(request()->routeIs('websites.*'))
                        <svg aria-hidden="true" class="icon" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round">
                            <path d="m9 6.5 5.5 5.5L9 17.5"></path>
                        </svg>
                    @endif
                </a>

                <a
                    href="{{ route('vps.index') }}"
                    @if(request()->routeIs('vps.*')) aria-current="page" @endif
                >
                    <x-server-rack-icon :size="18" />
                    <span>Server VPS</span>
                    @if(request()->routeIs('vps.*'))
                        <svg aria-hidden="true" class="icon" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round">
                            <path d="m9 6.5 5.5 5.5L9 17.5"></path>
                        </svg>
                    @endif
                </a>

                <a
                    href="{{ route('logs.index') }}"
                    @if(request()->routeIs('logs.*')) aria-current="page" @endif
                >
                    <svg aria-hidden="true" class="icon" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round">
                        <path d="M13.5 3.5H6a1.5 1.5 0 0 0-1.5 1.5v14A1.5 1.5 0 0 0 6 20.5h12a1.5 1.5 0 0 0 1.5-1.5v-9.5Z"></path>
                        <path d="M13.5 3.5V9.5h6M8 13h8M8 16.5h6"></path>
                    </svg>
                    <span>Log Error &amp; Debug</span>
                    @if(request()->routeIs('logs.*'))
                        <svg aria-hidden="true" class="icon" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round">
                            <path d="m9 6.5 5.5 5.5L9 17.5"></path>
                        </svg>
                    @endif
                </a>

                <p>Pengaturan</p>

                <a
                    href="{{ route('whatsapp.index') }}"
                    @if(request()->routeIs('whatsapp.*')) aria-current="page" @endif
                >
                    <x-whatsapp-icon :size="18" />
                    <span>Integrasi WhatsApp</span>
                    @if(request()->routeIs('whatsapp.*'))
                        <svg aria-hidden="true" class="icon" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round">
                            <path d="m9 6.5 5.5 5.5L9 17.5"></path>
                        </svg>
                    @endif
                </a>
            </nav>

            <footer class="sidebar-footer">
                <div class="monitor-status">
                    <span class="status-dot"></span>
                    <div>
                        <strong>Pemantauan Otomatis Aktif</strong>
                        <small>Interval pengecekan 5 menit</small>
                    </div>
                </div>

                <div class="profile">
                    <span class="initials" aria-hidden="true">AI</span>
                    <div>
                        <strong>Admin IT • PT Ardata Media</strong>
                        <small>Pengelola pemantauan</small>
                    </div>
                </div>
            </footer>
        </aside>

        <main class="workspace" tabindex="-1">
            <div class="mobile-topbar">
                <button
                    type="button"
                    class="icon-button mobile-menu-btn"
                    aria-label="Buka menu navigasi"
                    :aria-expanded="mobileNavOpen ? 'true' : 'false'"
                    @click="mobileNavOpen = true"
                >
                    <svg aria-hidden="true" class="icon" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.85" stroke-linecap="round" stroke-linejoin="round">
                        <line x1="4" y1="6" x2="20" y2="6"></line>
                        <line x1="4" y1="12" x2="20" y2="12"></line>
                        <line x1="4" y1="18" x2="20" y2="18"></line>
                    </svg>
                </button>
                <a class="mobile-brand" href="{{ route('dashboard') }}">
                    <x-ardata-logo :width="26" :height="24" />
                    <span>Ardata Monitor</span>
                </a>
            </div>

            @yield('content')

            <footer class="workspace-footer">
                <span>
                    <svg aria-hidden="true" class="icon" width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round">
                        <path d="M12 3.5 20 7v5c0 4.5-3.2 7.2-8 9-4.8-1.8-8-4.5-8-9V7Z"></path>
                        <path d="m8.8 12 2.1 2.1 4.3-4.3"></path>
                    </svg>
                    Sistem Monitoring Website &amp; Server VPS
                </span>
                <span>
                    Zona waktu: <span class="mono">WIB (UTC+7)</span>
                </span>
            </footer>
        </main>
    </div>

    <div
        x-data="toastManager(@js(session('success')), @js(session('error')))"
        @notify.window="push($event.detail.message, $event.detail.type || 'success')"
        class="toast-region"
        role="status"
        aria-live="polite"
        x-cloak
    >
        <template x-for="toast in toasts" :key="toast.id">
            <div
                class="toast"
                :class="toast.type === 'error' ? 'toast-error' : ''"
                x-transition.opacity.duration.200ms
            >
                <template x-if="toast.type !== 'error'">
                    <svg aria-hidden="true" class="icon" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.85" stroke-linecap="round" stroke-linejoin="round">
                        <circle cx="12" cy="12" r="8.5"></circle>
                        <path d="m8.5 12 2.3 2.3 4.7-4.8"></path>
                    </svg>
                </template>
                <template x-if="toast.type === 'error'">
                    <svg aria-hidden="true" class="icon" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.85" stroke-linecap="round" stroke-linejoin="round">
                        <circle cx="12" cy="12" r="8.5"></circle>
                        <path d="M12 7.8v4.7m0 3.7h.01"></path>
                    </svg>
                </template>
                <span x-text="toast.message"></span>
                <button type="button" aria-label="Tutup notifikasi" @click="dismiss(toast.id)">
                    <svg aria-hidden="true" class="icon" width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.85" stroke-linecap="round" stroke-linejoin="round">
                        <path d="m6 6 12 12M18 6 6 18"></path>
                    </svg>
                </button>
            </div>
        </template>
    </div>
</body>
</html>
