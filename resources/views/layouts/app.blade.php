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
        x-data="appShell({
            lastCheckedAt: @js($shellLastCheckedIso ?? null),
            lastCheckedWib: @js($shellLastCheckedWib ?? 'Belum dicek'),
            statusUrl: @js(route('monitoring.status')),
        })"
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

        <aside class="sidebar" :class="{ 'is-open': mobileNavOpen, 'is-collapsed': sidebarCollapsed }">
            <div class="sidebar-brand-row">
                <a class="brand" href="{{ route('dashboard') }}" title="Ardata Monitor" @click="mobileNavOpen = false">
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
                    class="icon-button sidebar-collapse-btn"
                    :aria-label="sidebarCollapsed ? 'Perluas menu samping' : 'Kecilkan menu samping'"
                    :title="sidebarCollapsed ? 'Perluas sidebar' : 'Kecilkan sidebar'"
                    :aria-expanded="sidebarCollapsed ? 'false' : 'true'"
                    @click="toggleSidebar()"
                >
                    <svg
                        aria-hidden="true"
                        class="icon"
                        width="16"
                        height="16"
                        viewBox="0 0 24 24"
                        fill="none"
                        stroke="currentColor"
                        stroke-width="1.85"
                        stroke-linecap="round"
                        stroke-linejoin="round"
                        :style="sidebarCollapsed ? 'transform: rotate(180deg); transition: transform 180ms ease;' : 'transition: transform 180ms ease;'"
                    >
                        <rect x="3.5" y="4" width="17" height="16" rx="2.2"></rect>
                        <path d="M9.5 4v16"></path>
                        <path d="m15.5 9-3 3 3 3"></path>
                    </svg>
                </button>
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
                    title="Dashboard Overview"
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
                        <svg aria-hidden="true" class="icon nav-chevron" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round">
                            <path d="m9 6.5 5.5 5.5L9 17.5"></path>
                        </svg>
                    @endif
                </a>

                <a
                    href="{{ route('websites.index') }}"
                    title="Manajemen Website"
                    @if(request()->routeIs('websites.*')) aria-current="page" @endif
                >
                    <svg aria-hidden="true" class="icon" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round">
                        <circle cx="12" cy="12" r="8.5"></circle>
                        <path d="M3.5 12h17M12 3.5a13 13 0 0 1 0 17 13 13 0 0 1 0-17Z"></path>
                    </svg>
                    <span>Manajemen Website</span>
                    @if(request()->routeIs('websites.*'))
                        <svg aria-hidden="true" class="icon nav-chevron" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round">
                            <path d="m9 6.5 5.5 5.5L9 17.5"></path>
                        </svg>
                    @endif
                </a>

                <a
                    href="{{ route('seo.index') }}"
                    title="Live Indexing SEO"
                    @if(request()->routeIs('seo.*')) aria-current="page" @endif
                >
                    <svg aria-hidden="true" class="icon" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round">
                        <circle cx="11" cy="11" r="7"></circle>
                        <path d="m20 20-3.5-3.5"></path>
                        <path d="M8.5 11.2 10.2 13l3.3-3.6"></path>
                    </svg>
                    <span>Live Indexing SEO</span>
                    @if(request()->routeIs('seo.*'))
                        <svg aria-hidden="true" class="icon nav-chevron" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round">
                            <path d="m9 6.5 5.5 5.5L9 17.5"></path>
                        </svg>
                    @endif
                </a>

                <a
                    href="{{ route('vps.index') }}"
                    title="Server VPS"
                    @if(request()->routeIs('vps.*')) aria-current="page" @endif
                >
                    <x-server-rack-icon :size="18" />
                    <span>Server VPS</span>
                    @if(request()->routeIs('vps.*'))
                        <svg aria-hidden="true" class="icon nav-chevron" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round">
                            <path d="m9 6.5 5.5 5.5L9 17.5"></path>
                        </svg>
                    @endif
                </a>

                <a
                    href="{{ route('logs.index') }}"
                    title="Log Error & Debug"
                    @if(request()->routeIs('logs.*')) aria-current="page" @endif
                >
                    <svg aria-hidden="true" class="icon" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round">
                        <path d="M13.5 3.5H6a1.5 1.5 0 0 0-1.5 1.5v14A1.5 1.5 0 0 0 6 20.5h12a1.5 1.5 0 0 0 1.5-1.5v-9.5Z"></path>
                        <path d="M13.5 3.5V9.5h6M8 13h8M8 16.5h6"></path>
                    </svg>
                    <span>Log Error &amp; Debug</span>
                    @if(request()->routeIs('logs.*'))
                        <svg aria-hidden="true" class="icon nav-chevron" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round">
                            <path d="m9 6.5 5.5 5.5L9 17.5"></path>
                        </svg>
                    @endif
                </a>

                <p>Pengaturan</p>

                <a
                    href="{{ route('whatsapp.index') }}"
                    title="Integrasi WhatsApp"
                    @if(request()->routeIs('whatsapp.*')) aria-current="page" @endif
                >
                    <x-whatsapp-icon :size="18" />
                    <span>Integrasi WhatsApp</span>
                    @if(request()->routeIs('whatsapp.*'))
                        <svg aria-hidden="true" class="icon nav-chevron" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round">
                            <path d="m9 6.5 5.5 5.5L9 17.5"></path>
                        </svg>
                    @endif
                </a>

                <a
                    href="{{ route('users.index') }}"
                    title="Manajemen Akun"
                    @if(request()->routeIs('users.*')) aria-current="page" @endif
                >
                    <svg aria-hidden="true" class="icon" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round">
                        <path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"></path>
                        <circle cx="9" cy="7" r="4"></circle>
                        <path d="M22 21v-2a4 4 0 0 0-3-3.87"></path>
                        <path d="M16 3.13a4 4 0 0 1 0 7.75"></path>
                    </svg>
                    <span>Manajemen Akun</span>
                    @if(request()->routeIs('users.*'))
                        <svg aria-hidden="true" class="icon nav-chevron" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round">
                            <path d="m9 6.5 5.5 5.5L9 17.5"></path>
                        </svg>
                    @endif
                </a>
            </nav>

            <footer class="sidebar-footer">
                <div class="monitor-status" :title="'Pemantauan Otomatis Aktif • Terakhir cek: ' + lastCheckedWib">
                    <span class="status-dot"></span>
                    <div>
                        <strong>Pemantauan Otomatis Aktif</strong>
                        <small>Terakhir cek: <span class="mono" x-text="lastCheckedWib">{{ $shellLastCheckedWib ?? 'Belum dicek' }}</span></small>
                    </div>
                </div>

                @php
                    $navUser = auth()->user();
                    $navInitials = $navUser
                        ? strtoupper(mb_substr($navUser->name, 0, 2))
                        : 'AI';
                @endphp
                <div class="profile" title="{{ $navUser ? $navUser->name : 'Admin IT • PT Ardata Media' }}">
                    <span class="initials" aria-hidden="true">{{ $navInitials }}</span>
                    <div style="flex: 1; min-width: 0;">
                        <strong>{{ $navUser ? $navUser->name : 'Admin IT • PT Ardata Media' }}</strong>
                        <small>{{ $navUser ? strtoupper($navUser->role ?? 'admin') : 'Pengelola pemantauan' }}</small>
                    </div>
                    @if($navUser)
                        <form method="POST" action="{{ route('logout') }}" style="display: inline;">
                            @csrf
                            <button type="submit" class="icon-button" title="Keluar" aria-label="Keluar">
                                <svg aria-hidden="true" class="icon" width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round">
                                    <path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4"></path>
                                    <polyline points="16 17 21 12 16 7"></polyline>
                                    <line x1="21" y1="12" x2="9" y2="12"></line>
                                </svg>
                            </button>
                        </form>
                    @else
                        <a href="{{ route('login') }}" class="icon-button" title="Masuk" aria-label="Masuk">
                            <svg aria-hidden="true" class="icon" width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round">
                                <path d="M15 3h4a2 2 0 0 1 2 2v14a2 2 0 0 1-2 2h-4"></path>
                                <polyline points="10 17 15 12 10 7"></polyline>
                                <line x1="15" y1="12" x2="3" y2="12"></line>
                            </svg>
                        </a>
                    @endif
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
        x-data="notificationDock({
            initialSuccess: @js(session('success')),
            initialError: @js(session('error')),
            serverNotifications: @js($shellNotifications ?? []),
        })"
        @notify.window="push($event.detail.message, $event.detail.type || 'success')"
        @keydown.escape.window="isOpen = false"
        class="notif-dock"
        role="region"
        aria-label="Notifikasi dan riwayat"
        x-cloak
    >
        <section
            class="notif-popover"
            x-show="isOpen"
            x-transition:enter="notif-pop-enter"
            x-transition:enter-start="notif-pop-start"
            x-transition:enter-end="notif-pop-end"
            x-transition:leave="notif-pop-leave"
            x-transition:leave-start="notif-pop-end"
            x-transition:leave-end="notif-pop-start"
            aria-label="Riwayat Notifikasi"
        >
            <header class="notif-popover-header">
                <div class="notif-popover-title">
                    <svg aria-hidden="true" class="icon" width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.85" stroke-linecap="round" stroke-linejoin="round">
                        <path d="M6 8a6 6 0 0 1 12 0c0 7 3 9 3 9H3s3-2 3-9"></path>
                        <path d="M10.3 21a1.94 1.94 0 0 0 3.4 0"></path>
                    </svg>
                    <strong>Riwayat Notifikasi</strong>
                </div>
                <button
                    type="button"
                    class="icon-button"
                    aria-label="Tutup riwayat notifikasi"
                    @click="isOpen = false"
                >
                    <svg aria-hidden="true" class="icon" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.85" stroke-linecap="round" stroke-linejoin="round">
                        <path d="m6 6 12 12M18 6 6 18"></path>
                    </svg>
                </button>
            </header>

            <div class="notif-popover-list">
                <template x-if="history.length === 0">
                    <div class="notif-popover-empty">
                        <p>Belum ada riwayat notifikasi sistem.</p>
                    </div>
                </template>

                <template x-for="item in history" :key="item.id">
                    <a :href="item.url || '{{ route('notifications.index') }}'" class="notif-history-item">
                        <span
                            class="notif-item-dot"
                            :class="item.tone === 'danger' ? 'tone-danger' : (item.tone === 'ok' ? 'tone-ok' : 'tone-accent')"
                        ></span>
                        <div class="notif-item-body">
                            <div class="notif-item-top">
                                <span class="badge" :class="item.tone === 'danger' ? 'tone-danger' : (item.tone === 'ok' ? 'tone-ok' : 'tone-accent')" x-text="item.badge"></span>
                                <span class="mono notif-item-time" x-text="item.time_wib"></span>
                            </div>
                            <strong x-text="item.title"></strong>
                            <p x-text="item.message"></p>
                        </div>
                    </a>
                </template>
            </div>

            <footer class="notif-popover-footer">
                <a href="{{ route('notifications.index') }}">Lihat seluruh riwayat &rarr;</a>
            </footer>
        </section>

        <div class="notif-dock-row">
            <div
                x-show="activeToast !== null"
                x-transition:enter="notif-slide-enter"
                x-transition:enter-start="notif-slide-start"
                x-transition:enter-end="notif-slide-end"
                x-transition:leave="notif-slide-leave"
                x-transition:leave-start="notif-slide-end"
                x-transition:leave-end="notif-slide-start"
                class="notif-attached-toast"
                :class="activeToast?.type === 'error' ? 'is-error' : ''"
                role="status"
                aria-live="polite"
            >
                <span class="notif-toast-icon">
                    <template x-if="activeToast?.type !== 'error'">
                        <svg aria-hidden="true" class="icon" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round">
                            <circle cx="12" cy="12" r="8.5"></circle>
                            <path d="m8.5 12 2.3 2.3 4.7-4.8"></path>
                        </svg>
                    </template>
                    <template x-if="activeToast?.type === 'error'">
                        <svg aria-hidden="true" class="icon" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round">
                            <circle cx="12" cy="12" r="8.5"></circle>
                            <path d="M12 7.8v4.7m0 3.7h.01"></path>
                        </svg>
                    </template>
                </span>
                <span class="notif-toast-text" x-text="activeToast?.message || ''"></span>
                <button
                    type="button"
                    class="notif-toast-close"
                    aria-label="Tutup notifikasi"
                    title="Tutup notifikasi"
                    @click="dismissActiveToast()"
                >
                    <svg aria-hidden="true" class="icon" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                        <path d="m6 6 12 12M18 6 6 18"></path>
                    </svg>
                </button>
            </div>

            <button
                type="button"
                class="notif-bubble-btn"
                :class="{ 'is-open': isOpen, 'has-attached': activeToast !== null, 'is-pulsing': pulseBubble }"
                aria-label="Buka riwayat notifikasi"
                :aria-expanded="isOpen ? 'true' : 'false'"
                @click="togglePanel()"
            >
                <svg aria-hidden="true" class="icon" width="21" height="21" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round">
                    <path d="M6 8a6 6 0 0 1 12 0c0 7 3 9 3 9H3s3-2 3-9"></path>
                    <path d="M10.3 21a1.94 1.94 0 0 0 3.4 0"></path>
                </svg>
                <span
                    class="notif-unread-badge mono"
                    x-show="unreadCount > 0 && !isOpen"
                    x-text="unreadCount > 9 ? '9+' : unreadCount"
                ></span>
            </button>
        </div>
    </div>
</body>
</html>
