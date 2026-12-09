@extends('layouts.app')

@section('title', 'Manajemen Akun')

@php
    $canManage = auth()->guest() || auth()->user()?->isAdmin();
    $currentUser = auth()->user();
@endphp

@section('content')
    <div
        x-data="{
            openCreateModal: {{ $errors->has('name') || $errors->has('email') || ($errors->has('password') && old('_form_type') === 'create') ? 'true' : 'false' }},
            passwordTarget: null,
            openPasswordModal(user) {
                this.passwordTarget = user;
            },
            closePasswordModal() {
                this.passwordTarget = null;
            },
        }"
        @keydown.escape.window="openCreateModal = false; closePasswordModal();"
        style="display: contents;"
    >
        <header class="page-header">
            <div>
                <h1>Manajemen Akun Pengguna</h1>
                <p>Kelola akses Admin &amp; Viewer serta pembaruan kata sandi tim PT Ardata Media</p>
            </div>
            <div class="header-actions">
                @if($canManage)
                    <button type="button" class="button button-primary" @click="openCreateModal = true">
                        <svg aria-hidden="true" class="icon" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round">
                            <path d="M12 5v14M5 12h14"></path>
                        </svg>
                        Tambah Pengguna
                    </button>
                @endif
            </div>
        </header>

        <div class="workspace-content servers-content">
            @if($errors->any())
                <div class="form-error">{{ $errors->first() }}</div>
            @endif

            <section class="panel server-summary" aria-label="Ringkasan akun pengguna">
                <div class="tone-accent">
                    <span>
                        <span class="status-dot"></span>
                        Total Akun
                    </span>
                    <strong class="mono">{{ $users->count() }}</strong>
                </div>

                <div class="tone-ok">
                    <span>
                        <span class="status-dot"></span>
                        Akun Admin
                    </span>
                    <strong class="mono">{{ $users->filter(fn ($u) => $u->isAdmin())->count() }}</strong>
                </div>

                <div class="tone-neutral">
                    <span>
                        <span class="status-dot"></span>
                        Akun Viewer
                    </span>
                    <strong class="mono">{{ $users->filter(fn ($u) => $u->isViewer())->count() }}</strong>
                </div>

                <div class="tone-accent">
                    <span>
                        <span class="status-dot"></span>
                        Sesi Aktif
                    </span>
                    <strong style="font-size: 13px;">{{ $currentUser ? $currentUser->name . ' (' . strtoupper($currentUser->role ?? 'admin') . ')' : 'Mode Tamu' }}</strong>
                </div>
            </section>

            <div class="panel table-panel">
                <div class="table-scroll">
                    <table class="notif-table">
                        <colgroup>
                            <col style="width: 22%;" />
                            <col style="width: 26%;" />
                            <col style="width: 14%;" />
                            <col style="width: 16%;" />
                            <col style="width: 22%;" />
                        </colgroup>
                        <thead>
                            <tr>
                                <th>Nama</th>
                                <th>Email</th>
                                <th>Role Akses</th>
                                <th>Terdaftar</th>
                                <th>Aksi</th>
                            </tr>
                        </thead>
                        <tbody>
                            @forelse($users as $user)
                                @php
                                    $isSelf = $currentUser && $currentUser->id === $user->id;
                                    $canChangePass = $canManage || $isSelf;
                                @endphp
                                <tr>
                                    <td>
                                        <strong>{{ $user->name }}</strong>
                                        @if($isSelf)
                                            <span class="badge tone-accent" style="margin-left: 4px;">Anda</span>
                                        @endif
                                    </td>
                                    <td class="mono">{{ $user->email }}</td>
                                    <td>
                                        @if($canManage && ! $isSelf)
                                            <form method="POST" action="{{ route('users.role', $user) }}" style="display: inline-flex; align-items: center; gap: 6px;">
                                                @csrf
                                                @method('PATCH')
                                                <span class="select-wrap">
                                                    <select name="role" aria-label="Ubah role {{ $user->name }}" onchange="this.form.submit()" style="min-height: 29px; font-size: 11px;">
                                                        <option value="admin" @selected($user->isAdmin())>Admin</option>
                                                        <option value="viewer" @selected($user->isViewer())>Viewer</option>
                                                    </select>
                                                    <svg aria-hidden="true" class="icon" width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round">
                                                        <path d="m6.5 9 5.5 5.5L17.5 9"></path>
                                                    </svg>
                                                </span>
                                            </form>
                                        @else
                                            <span class="badge {{ $user->isAdmin() ? 'tone-ok' : 'tone-neutral' }}">
                                                {{ $user->isAdmin() ? 'Admin' : 'Viewer' }}
                                            </span>
                                        @endif
                                    </td>
                                    <td class="mono">{{ $user->created_at?->timezone('Asia/Jakarta')->format('d/m/Y') ?? '-' }}</td>
                                    <td>
                                        <div style="display: flex; align-items: center; gap: 6px; flex-wrap: wrap;">
                                            @if($canChangePass)
                                                <button
                                                    type="button"
                                                    class="button button-outline"
                                                    style="min-height: 29px; padding: 0 9px; font-size: 11px;"
                                                    @click="openPasswordModal(@js(['id' => $user->id, 'name' => $user->name, 'email' => $user->email]))"
                                                >
                                                    Ganti Password
                                                </button>
                                            @endif

                                            @if($canManage && ! $isSelf)
                                                <form method="POST" action="{{ route('users.destroy', $user) }}" onsubmit="return confirm('Hapus akun {{ $user->name }}?');" style="display: inline;">
                                                    @csrf
                                                    @method('DELETE')
                                                    <button
                                                        type="submit"
                                                        class="icon-button danger-hover"
                                                        title="Hapus akun"
                                                        aria-label="Hapus akun {{ $user->name }}"
                                                    >
                                                        <svg aria-hidden="true" class="icon" width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round">
                                                            <path d="M3 6h18m-2 0v14a2 2 0 0 1-2 2H7a2 2 0 0 1-2-2V6m3 0V4a2 2 0 0 1 2-2h4a2 2 0 0 1 2 2v2m-6 5v6m4-6v6"></path>
                                                        </svg>
                                                    </button>
                                                </form>
                                            @endif
                                        </div>
                                    </td>
                                </tr>
                            @empty
                                <tr>
                                    <td colspan="5" class="empty-state">
                                        <div class="empty-box">
                                            <strong>Belum ada pengguna terdaftar</strong>
                                            <p>Klik Tambah Pengguna untuk membuat akun Admin atau Viewer pertama.</p>
                                        </div>
                                    </td>
                                </tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>

                <div class="table-footer">
                    <span>Menampilkan {{ $users->count() }} akun terdaftar</span>
                </div>
            </div>
        </div>

        {{-- Modal Tambah Akun --}}
        <div
            class="modal-backdrop"
            x-show="openCreateModal"
            x-cloak
            x-transition.opacity.duration.150ms
            @click.self="openCreateModal = false"
        >
            <div role="dialog" aria-modal="true" class="modal modal-compact">
                <form method="POST" action="{{ route('users.store') }}">
                    @csrf
                    <input type="hidden" name="_form_type" value="create" />

                    <header class="modal-header">
                        <span class="feature-icon tone-accent">
                            <svg aria-hidden="true" class="icon" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round">
                                <path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"></path>
                                <circle cx="9" cy="7" r="4"></circle>
                                <line x1="19" y1="8" x2="19" y2="14"></line>
                                <line x1="22" y1="11" x2="16" y2="11"></line>
                            </svg>
                        </span>
                        <div>
                            <h2>Tambah Pengguna Baru</h2>
                            <p>Buat akun Admin (akses penuh) atau Viewer (lihat saja).</p>
                        </div>
                        <button type="button" class="icon-button" aria-label="Tutup" @click="openCreateModal = false">
                            <svg aria-hidden="true" class="icon" width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round">
                                <path d="m6 6 12 12M18 6 6 18"></path>
                            </svg>
                        </button>
                    </header>

                    <div class="modal-body">
                        <label class="field">
                            <span>Nama Lengkap</span>
                            <input type="text" name="name" value="{{ old('name') }}" required maxlength="120" placeholder="Contoh: Tim Ops Ardata" />
                        </label>

                        <label class="field">
                            <span>Email</span>
                            <input type="email" name="email" value="{{ old('email') }}" required maxlength="150" placeholder="ops@ardatamedia.com" />
                        </label>

                        <label class="field">
                            <span>Role Akses</span>
                            <span class="select-wrap">
                                <select name="role">
                                    <option value="admin" @selected(old('role') === 'admin')>Admin (Akses Penuh)</option>
                                    <option value="viewer" @selected(old('role') === 'viewer')>Viewer (Read-Only)</option>
                                </select>
                                <svg aria-hidden="true" class="icon" width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round">
                                    <path d="m6.5 9 5.5 5.5L17.5 9"></path>
                                </svg>
                            </span>
                        </label>

                        <div class="form-grid">
                            <label class="field">
                                <span>Kata Sandi</span>
                                <input type="password" name="password" required minlength="6" autocomplete="new-password" placeholder="Min. 6 karakter" />
                            </label>

                            <label class="field">
                                <span>Konfirmasi Sandi</span>
                                <input type="password" name="password_confirmation" required minlength="6" autocomplete="new-password" placeholder="Ulangi sandi" />
                            </label>
                        </div>
                    </div>

                    <footer class="modal-footer">
                        <button type="button" class="button button-ghost" @click="openCreateModal = false">Batal</button>
                        <button type="submit" class="button button-primary">Simpan Pengguna</button>
                    </footer>
                </form>
            </div>
        </div>

        {{-- Modal Ganti Password --}}
        <div
            class="modal-backdrop"
            x-show="passwordTarget !== null"
            x-cloak
            x-transition.opacity.duration.150ms
            @click.self="closePasswordModal()"
        >
            <div role="dialog" aria-modal="true" class="modal modal-compact">
                <form method="POST" :action="'/users/' + (passwordTarget?.id || '') + '/password'">
                    @csrf
                    @method('PATCH')

                    <header class="modal-header">
                        <span class="feature-icon tone-accent">
                            <svg aria-hidden="true" class="icon" width="19" height="19" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round">
                                <rect x="3" y="11" width="18" height="11" rx="2" ry="2"></rect>
                                <path d="M7 11V7a5 5 0 0 1 10 0v4"></path>
                            </svg>
                        </span>
                        <div>
                            <h2>Ganti Kata Sandi</h2>
                            <p x-text="passwordTarget ? (passwordTarget.name + ' (' + passwordTarget.email + ')') : ''"></p>
                        </div>
                        <button type="button" class="icon-button" aria-label="Tutup" @click="closePasswordModal()">
                            <svg aria-hidden="true" class="icon" width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round">
                                <path d="m6 6 12 12M18 6 6 18"></path>
                            </svg>
                        </button>
                    </header>

                    <div class="modal-body">
                        <label class="field">
                            <span>Kata Sandi Baru</span>
                            <input type="password" name="password" required minlength="6" autocomplete="new-password" placeholder="Minimal 6 karakter" />
                        </label>

                        <label class="field">
                            <span>Konfirmasi Kata Sandi Baru</span>
                            <input type="password" name="password_confirmation" required minlength="6" autocomplete="new-password" placeholder="Ulangi kata sandi baru" />
                        </label>
                    </div>

                    <footer class="modal-footer">
                        <button type="button" class="button button-ghost" @click="closePasswordModal()">Batal</button>
                        <button type="submit" class="button button-primary">Perbarui Sandi</button>
                    </footer>
                </form>
            </div>
        </div>
    </div>
@endsection

