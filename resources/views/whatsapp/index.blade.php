@extends('layouts.app')

@section('title', 'Integrasi WhatsApp')

@php
    $gatewayBadge = $settings['is_connected']
        ? ['tone' => 'tone-ok', 'text' => 'Gateway Fonnte: Aktif & Otomatis']
        : ['tone' => 'tone-neutral', 'text' => 'Gateway Fonnte: Belum Dikonfigurasi'];

    $alpineConfig = [
        'targetRecipient' => old('target_recipient', $settings['target_recipient'] ?? ''),
        'maskedToken' => $settings['masked_token'] ?? '',
    ];
@endphp

@section('content')
    <div x-data="whatsappPage(@js($alpineConfig))" style="display: contents;">
        <header class="page-header">
            <div>
                <h1>Integrasi WhatsApp (Fonnte)</h1>
                <p>Pengaturan gateway rekap notifikasi error otomatis setiap 3 jam ke tim IT PT Ardata Media</p>
            </div>
            <div class="header-actions">
                <span class="badge {{ $gatewayBadge['tone'] }}">
                    <span class="status-dot"></span>
                    {{ $gatewayBadge['text'] }}
                </span>
            </div>
        </header>

        <div class="workspace-content whatsapp-content">
            <form
                method="POST"
                action="{{ route('whatsapp.update') }}"
                class="panel integration-panel"
                @submit="isSaving = true"
            >
                @csrf
                @method('PUT')

                <header class="integration-heading">
                    <span class="feature-icon tone-accent">
                        <svg aria-hidden="true" class="icon" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round">
                            <path d="M12 3.5 20 7v5c0 4.5-3.2 7.2-8 9-4.8-1.8-8-4.5-8-9V7Z"></path>
                            <path d="m8.8 12 2.1 2.1 4.3-4.3"></path>
                        </svg>
                    </span>
                    <div>
                        <h2>Konfigurasi API Gateway Fonnte</h2>
                        <p>Error tidak dikirim satu per satu — seluruh gangguan direkap dan dikirim otomatis setiap 3 jam.</p>
                    </div>
                </header>

                <div class="settings-body">
                    @if($errors->any())
                        <div class="form-error">{{ $errors->first() }}</div>
                    @endif

                    <div class="field">
                        <label for="api-token">API Token Fonnte</label>
                        <div class="input-actions">
                            <input
                                id="api-token"
                                name="fonnte_token"
                                class="mono"
                                :type="showToken ? 'text' : 'password'"
                                autocomplete="off"
                                placeholder="{{ $settings['masked_token'] ? $settings['masked_token'] . ' (Tersimpan)' : 'Masukkan API Token Fonnte' }}"
                                x-model="tokenInput"
                            />
                            <button
                                type="button"
                                class="icon-button"
                                aria-label="Tampilkan token"
                                title="Tampilkan token"
                                @click="showToken = !showToken"
                            >
                                <svg x-show="!showToken" aria-hidden="true" class="icon" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round">
                                    <path d="M2.5 12s3.4-6 9.5-6 9.5 6 9.5 6-3.4 6-9.5 6-9.5-6-9.5-6Z"></path>
                                    <circle cx="12" cy="12" r="2.5"></circle>
                                </svg>
                                <svg x-show="showToken" x-cloak aria-hidden="true" class="icon" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round">
                                    <path d="M17.94 17.94A10.07 10.07 0 0 1 12 20c-6.1 0-9.5-8-9.5-8a18.45 18.45 0 0 1 5.06-5.94M9.9 4.24A9.12 9.12 0 0 1 12 4c6.1 0 9.5 8 9.5 8a18.5 18.5 0 0 1-2.16 3.19m-6.72-1.07a3 3 0 1 1-4.24-4.24"></path>
                                    <line x1="1" y1="1" x2="23" y2="23"></line>
                                </svg>
                            </button>
                            <button
                                type="button"
                                class="icon-button"
                                aria-label="Salin token"
                                title="Salin token"
                                @click="copyToken()"
                            >
                                <svg aria-hidden="true" class="icon" width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round">
                                    <rect x="9" y="9" width="13" height="13" rx="2" ry="2"></rect>
                                    <path d="M5 15H4a2 2 0 0 1-2-2V4a2 2 0 0 1 2-2h9a2 2 0 0 1 2 2v1"></path>
                                </svg>
                            </button>
                        </div>
                        @if($settings['has_token'])
                            <small x-show="tokenInput === ''">
                                Token Fonnte terenkripsi telah tersimpan di database. Kosongkan kolom ini jika tidak ingin mengganti token.
                            </small>
                        @elseif(! empty($settings['has_unreadable_token']))
                            <small x-show="tokenInput === ''">
                                Token tersimpan dibuat dengan APP_KEY berbeda. Masukkan ulang API Token Fonnte melalui kolom ini lalu klik Simpan Pengaturan.
                            </small>
                        @else
                            <small x-show="tokenInput === ''">
                                Masukkan API Token dari dashboard Fonnte melalui kolom ini lalu klik Simpan Pengaturan.
                            </small>
                        @endif
                    </div>

                    <label class="field">
                        <span>Nomor WhatsApp / ID Grup IT Tujuan</span>
                        <input
                            type="text"
                            name="target_recipient"
                            class="mono"
                            pattern="\S+"
                            placeholder="Contoh: 6281234567890 atau 1203630482910482@g.us"
                            x-model="recipientInput"
                        />
                        <small>
                            Grup IT PT Ardata Media — mendukung nomor pribadi maupun ID grup WhatsApp
                        </small>
                    </label>

                    <fieldset class="triggers">
                        <legend>Jenis Pemicu Notifikasi</legend>

                        <input type="hidden" name="trigger_website_down" value="0" />
                        <label>
                            <input
                                type="checkbox"
                                name="trigger_website_down"
                                value="1"
                                @checked(old('trigger_website_down', $settings['trigger_website_down']))
                            />
                            <span>Website Down / HTTP Error (4xx / 5xx)</span>
                        </label>

                        <input type="hidden" name="trigger_redirect" value="0" />
                        <label>
                            <input
                                type="checkbox"
                                name="trigger_redirect"
                                value="1"
                                @checked(old('trigger_redirect', $settings['trigger_redirect']))
                            />
                            <span>Terdeteksi Redirect ke URL Asing</span>
                        </label>

                        <input type="hidden" name="trigger_login_failed" value="0" />
                        <label>
                            <input
                                type="checkbox"
                                name="trigger_login_failed"
                                value="1"
                                @checked(old('trigger_login_failed', $settings['trigger_login_failed']))
                            />
                            <span>Simulasi Login / Koneksi Database Gagal</span>
                        </label>

                        <input type="hidden" name="trigger_vps_full" value="0" />
                        <label>
                            <input
                                type="checkbox"
                                name="trigger_vps_full"
                                value="1"
                                @checked(old('trigger_vps_full', $settings['trigger_vps_full']))
                            />
                            <span>Resource Server VPS Melewati Ambang Batas (&gt; 85%)</span>
                        </label>
                    </fieldset>
                </div>

                <footer class="integration-footer">
                    <button
                        type="submit"
                        class="button button-primary"
                        :disabled="isSaving"
                        :aria-busy="isSaving ? 'true' : 'false'"
                    >
                        <svg aria-hidden="true" class="icon" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round">
                            <path d="m5 12 4.5 4.5L19 7"></path>
                        </svg>
                        <span x-text="isSaving ? 'Menyimpan...' : 'Simpan Pengaturan'">Simpan Pengaturan</span>
                    </button>

                    <button
                        type="button"
                        class="button button-outline"
                        :disabled="isTesting"
                        :aria-busy="isTesting ? 'true' : 'false'"
                        @click="submitTestForm()"
                    >
                        <svg aria-hidden="true" class="icon" width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round">
                            <line x1="22" y1="2" x2="11" y2="13"></line>
                            <polygon points="22 2 15 22 11 13 2 9 22 2"></polygon>
                        </svg>
                        <span x-text="isTesting ? 'Mengirim Uji Coba...' : 'Kirim Pesan Uji Coba'">Kirim Pesan Uji Coba</span>
                    </button>

                    <button
                        type="button"
                        class="button button-outline"
                        @click="$refs.recapForm.submit()"
                    >
                        <svg aria-hidden="true" class="icon" width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round">
                            <path d="M12 8v4l3 3"></path>
                            <circle cx="12" cy="12" r="9"></circle>
                        </svg>
                        <span>Kirim Rekap 3 Jam</span>
                    </button>
                </footer>
            </form>

            {{-- Dedicated POST form for Kirim Rekap 3 Jam --}}
            <form
                x-ref="recapForm"
                method="POST"
                action="{{ route('whatsapp.recap') }}"
                class="hidden"
            >
                @csrf
            </form>

            {{-- Dedicated POST form for Kirim Pesan Uji Coba --}}
            <form
                x-ref="testForm"
                method="POST"
                action="{{ route('whatsapp.test') }}"
                class="hidden"
            >
                @csrf
                <input type="hidden" name="fonnte_token" :value="tokenInput" />
                <input type="hidden" name="target_recipient" :value="recipientInput" />
            </form>

            <section class="panel integration-panel preview-panel">
                <header class="integration-heading">
                    <span class="feature-icon green-icon">
                        <x-whatsapp-icon :size="20" />
                    </span>
                    <div>
                        <h2>Riwayat Chat Terakhir Bot</h2>
                        <p>Pesan terakhir yang dikirim oleh bot Ardata Monitor via Fonnte.</p>
                    </div>
                </header>

                <div class="preview-body">
                    <div class="chat">
                        <header class="chat-header">
                            <span class="chat-avatar">
                                <svg aria-hidden="true" class="icon" width="19" height="19" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round">
                                    <rect x="4.5" y="7.5" width="15" height="11" rx="3"></rect>
                                    <path d="M12 4v3.5M9.5 12.5h.01M14.5 12.5h.01M9.5 15.5h5M2.5 12v2M21.5 12v2"></path>
                                </svg>
                            </span>
                            <div>
                                <h3>Ardata Monitor Bot</h3>
                                <p>PT Ardata Media • via Fonnte</p>
                            </div>
                        </header>

                        <div class="chat-thread chat-thread-history">
                            @forelse($recentChats as $index => $chat)
                                @php
                                    $prevDate = $index > 0 ? $recentChats[$index - 1]['sent_date_full'] : null;
                                @endphp
                                @if($chat['sent_date_full'] !== $prevDate)
                                    <div class="chat-date">{{ $chat['sent_date_full'] }}</div>
                                @endif

                                <div class="chat-bubble {{ $chat['is_success'] ? '' : 'chat-bubble-failed' }}">
                                    <div class="chat-bubble-meta">
                                        <span class="badge {{ $chat['type_tone'] }}">{{ $chat['type_label'] }}</span>
                                        <span class="mono">→ {{ $chat['recipient'] }}</span>
                                    </div>

                                    <div class="chat-bubble-message">{{ $chat['message'] }}</div>

                                    @if(! $chat['is_success'] && $chat['error_message'])
                                        <div class="chat-bubble-error">{{ $chat['error_message'] }}</div>
                                    @endif

                                    <div class="chat-time mono" title="{{ $chat['sent_full_wib'] }}">
                                        <span>{{ $chat['sent_short_time'] }} WIB</span>
                                        @if($chat['is_success'])
                                            <svg aria-hidden="true" class="icon" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round">
                                                <path d="m2.5 12.5 4 4L15 8"></path>
                                                <path d="m9.5 13.5 3 3L21 8"></path>
                                            </svg>
                                        @else
                                            <svg aria-hidden="true" class="icon chat-fail-icon" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round">
                                                <circle cx="12" cy="12" r="8.5"></circle>
                                                <path d="M12 8v4.5m0 3.2h.01"></path>
                                            </svg>
                                        @endif
                                    </div>
                                </div>
                            @empty
                                <div class="chat-empty">
                                    <strong>Belum ada riwayat chat bot WhatsApp</strong>
                                    <p>
                                        Isi API Token Fonnte dan nomor tujuan, lalu klik <strong>Kirim Pesan Uji Coba</strong> atau jalankan pengecekan target untuk melihat riwayat pesan terakhir di sini.
                                    </p>
                                </div>
                            @endforelse
                        </div>
                    </div>

                    <p class="preview-note">
                        <svg aria-hidden="true" class="icon" width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round">
                            <circle cx="12" cy="12" r="8.5"></circle>
                            <path d="M12 16v-4m0-3.5h.01"></path>
                        </svg>
                        <span>
                            Menampilkan {{ count($recentChats) }} pesan terakhir yang dikirim oleh bot Ardata Monitor via Fonnte dari database.
                        </span>
                    </p>
                </div>
            </section>
        </div>
    </div>
@endsection
