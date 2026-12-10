@extends('layouts.app')

@section('title', 'Integrasi Google Search Console')

@php
    $gscBadge = $hasJson
        ? ['tone' => 'tone-ok', 'text' => 'GSC Global: Aktif (' . ($clientEmail ?: 'Terhubung') . ')']
        : ['tone' => 'tone-neutral', 'text' => 'GSC Global: Belum Dikonfigurasi'];
@endphp

@section('content')
    <header class="page-header">
        <div>
            <h1>Integrasi Google Search Console (Global)</h1>
            <p>Input 1x kunci Service Account Google (.json) untuk seluruh website PT Ardata Media — dapat diubah kapan saja.</p>
        </div>
        <div class="header-actions">
            <span class="badge {{ $gscBadge['tone'] }}">
                <span class="status-dot"></span>
                {{ $gscBadge['text'] }}
            </span>
        </div>
    </header>

    <div class="workspace-content whatsapp-content">
        <form
            method="POST"
            action="{{ route('gsc-settings.update') }}"
            enctype="multipart/form-data"
            class="panel integration-panel"
        >
            @csrf
            @method('PUT')

            <header class="integration-heading">
                <span class="feature-icon tone-accent">
                    <svg aria-hidden="true" class="icon" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round">
                        <circle cx="11" cy="11" r="7"></circle>
                        <path d="m20 20-3.5-3.5"></path>
                        <path d="M8.5 11.2 10.2 13l3.3-3.6"></path>
                    </svg>
                </span>
                <div>
                    <h2>Kredensial Default Service Account Google (.json)</h2>
                    <p>Semua website dengan kategori <strong>Live + Indexing</strong> otomatis memakai kredensial ini tanpa perlu upload JSON ulang per website.</p>
                </div>
            </header>

            <div class="settings-body">
                @if($errors->any())
                    <div class="form-error">{{ $errors->first() }}</div>
                @endif

                @if($hasJson)
                    <div style="display: flex; align-items: center; justify-content: space-between; gap: 12px; flex-wrap: wrap; padding: 12px 14px; border-radius: 10px; background: #f3faf9; border: 1px solid #d2ece8;">
                        <div>
                            <strong style="color: var(--ok); display: block; font-size: 13px;">Kunci Service Account Global Tersimpan Terenkripsi</strong>
                            <span class="mono" style="font-size: 12px; color: var(--ink);">{{ $clientEmail ?: '-' }}</span>
                            @if(!empty($fromEnv))
                                <small style="display: block; color: var(--muted); margin-top: 2px;">Sumber: Environment Variable (GSC_DEFAULT_SERVICE_ACCOUNT_JSON)</small>
                            @endif
                        </div>
                        @if(empty($fromEnv))
                            <button
                                type="submit"
                                form="delete-gsc-global-form"
                                class="icon-button icon-button-danger"
                                aria-label="Hapus kredensial tersimpan"
                                title="Hapus kredensial tersimpan"
                                onclick="return confirm('Hapus kredensial Default Global GSC JSON yang tersimpan?')"
                            >
                                <svg aria-hidden="true" class="icon" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round">
                                    <polyline points="3 6 5 6 21 6"></polyline>
                                    <path d="M19 6l-1 14a2 2 0 0 1-2 2H8a2 2 0 0 1-2-2L5 6"></path>
                                    <path d="M10 11v6M14 11v6"></path>
                                    <path d="M9 6V4a1 1 0 0 1 1-1h4a1 1 0 0 1 1 1v2"></path>
                                </svg>
                            </button>
                        @endif
                    </div>
                @endif

                <div class="field">
                    <label for="gsc-json-file">Upload File Service Account (.json)</label>
                    <input
                        id="gsc-json-file"
                        type="file"
                        name="gsc_service_account_file"
                        accept=".json,application/json"
                    />
                    <small>Pilih file <code>.json</code> baru untuk mengganti default global, atau tempel teks JSON di bawah ini.</small>
                </div>

                <div class="field">
                    <label for="gsc-json-text">Atau Tempel Teks JSON Service Account</label>
                    <textarea
                        id="gsc-json-text"
                        name="gsc_service_account_json"
                        rows="7"
                        class="mono"
                        style="width: 100%; padding: 10px; border-radius: 8px; border: 1px solid #d9e5e5; font-size: 12px;"
                        placeholder='{"type":"service_account","project_id":"...","private_key":"...","client_email":"..."}'
                    >{{ old('gsc_service_account_json') }}</textarea>
                </div>

                <div style="padding: 12px 14px; border-radius: 10px; background: #f8fbfb; border: 1px solid #e3eded; font-size: 12.5px; color: var(--muted); line-height: 1.55;">
                    <strong style="color: var(--ink);">Cara Penggunaan:</strong>
                    <ol style="margin: 6px 0 0 18px; padding: 0;">
                        <li>Pastikan email Service Account di atas sudah ditambahkan sebagai <strong>Owner</strong> di Google Search Console setiap domain yang dipantau.</li>
                        <li>Saat menambah/mengedit website, Anda tidak perlu upload file JSON lagi — cukup isi Properti GSC (opsional) jika ingin memakai data resmi GSC API.</li>
                    </ol>
                </div>
            </div>

            <footer class="settings-footer" style="display: flex; justify-content: flex-end; gap: 10px; padding: 14px 20px; border-top: 1px solid var(--border);">
                <button type="submit" class="button button-primary">
                    Simpan Pengaturan GSC Global
                </button>
            </footer>
        </form>

        <form id="delete-gsc-global-form" method="POST" action="{{ route('gsc-settings.destroy') }}" style="display: none;">
            @csrf
            @method('DELETE')
        </form>
    </div>
@endsection
