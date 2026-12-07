# Ardata Monitor — Sistem Monitoring Website & Server VPS

Aplikasi pemantauan kesehatan website, uji simulasi fungsi login/register, pemantauan sumber daya server VPS, pencatatan log debugging otomatis, serta integrasi notifikasi WhatsApp gateway **Fonnte** untuk **PT Ardata Media** (Laravel 13 + PostgreSQL Supabase + Blade/Tailwind/Alpine.js).

---

## 1. Koneksi Database (Supabase PostgreSQL)

Aplikasi menggunakan **Supabase PostgreSQL** (`DB_CONNECTION=pgsql`) melalui koneksi **Supavisor Pooler** yang dikonfigurasi di [config/database.php](config/database.php) dan [.env.example](.env.example).

### Skema Tabel Utama
Seluruh skema didefinisikan di `database/migrations/` dan disinkronkan ke schema `public` Supabase dengan Row Level Security (RLS) aktif untuk akses server-side Laravel:

- `websites` — Daftar target website, kategori pengecekan (`live_only` vs `live_and_system`), `tech_stack` (opsional / auto-detect), `expected_keyword`, kredensial akun simulasi terenkripsi (`dummy_password`), interval cek, status live/konten/login, serta penghitung `consecutive_failures`.
- `vps_servers` — Daftar node VPS target (`ip_address`, `agent_endpoint_url`, `threshold_percent`, `check_interval_minutes`, metrik `cpu_usage`, `ram_usage`, `disk_usage`, `uptime`, dan status `aman`/`warning`/`penuh`).
- `monitoring_logs` — Riwayat setiap pengecekan berkala (baik normal maupun bermasalah) untuk kebutuhan telemetry dan audit uptime.
- `error_logs` — Insiden error beserta detail teknis, perbandingan URL redirect, `fingerprint` deduplikasi, `occurrence_count`, `last_occurred_at`, `resolved_at`, dan status penyelesaian (`unresolved`/`resolved`).
- `alert_histories` — Audit log seluruh pengiriman notifikasi WhatsApp Fonnte (`incident`, `recovery`, dan `test`) beserta respons gateway.
- `whatsapp_settings` — Konfigurasi API Gateway Fonnte terenkripsi (`fonnte_token`), penerima (`target_recipient`), pemicu kategori insiden, `alert_cooldown_minutes` (anti-spam), dan `notify_on_recovery`.

### Pengaturan `.env` Database
1. Pastikan ekstensi `pdo_pgsql` dan `pgsql` aktif pada PHP (`php.ini`).
2. Salin `.env.example` menjadi `.env` (`.env` di-ignore oleh Git dan tidak ikut ter-commit):
   - `DB_CONNECTION=pgsql`
   - `DB_HOST` sesuai host Supavisor Pooler dari **Supabase Dashboard → Connect** (mis. `aws-0-...` atau `aws-1-ap-southeast-1.pooler.supabase.com`)
   - `DB_PORT=6543` (Transaction Pooler untuk trafik web; gunakan `5432` Session Pooler saat menjalankan DDL/migrasi besar)
   - `DB_DATABASE=postgres`
   - `DB_USERNAME=postgres.<project-ref>`
   - `DB_PASSWORD=<password-database-supabase>`
   - `DB_SSLMODE=require`
   - `DB_PGSQL_EMULATE_PREPARES=true`

---

## 2. Struktur Frontend (`resources/`)

Frontend dibangun menggunakan **Laravel Blade**, **Tailwind CSS**, **Alpine.js**, dan **Vite** sehingga berjalan menyatu lewat `php artisan serve` setelah aset dibundel:

- [resources/views/layouts/app.blade.php](resources/views/layouts/app.blade.php) — Shell utama aplikasi, navigasi sidebar, dan toast notification manager.
- [resources/views/dashboard/index.blade.php](resources/views/dashboard/index.blade.php) — Halaman **Dashboard Overview** (KPI cards, ringkasan kesehatan server VPS, daftar insiden terbaru, tombol **Cek Semua Sekarang**).
- [resources/views/websites/index.blade.php](resources/views/websites/index.blade.php) — Halaman **Manajemen Website** (pencarian & filter, tabel status live/anti-redirect/fungsi login, modal Tambah/Edit target dengan opsi `Live Saja` & `Live + Fungsi Sistem`, modal hapus, dan debug drawer).
- [resources/views/vps/index.blade.php](resources/views/vps/index.blade.php) — Halaman **Server VPS** (ringkasan status, kartu metrik CPU/RAM/Disk progress bar, ambang peringatan, modal Tambah/Edit/Hapus VPS).
- [resources/views/logs/index.blade.php](resources/views/logs/index.blade.php) & [resources/views/partials/debug-drawer.blade.php](resources/views/partials/debug-drawer.blade.php) — Halaman **Log Error & Debug** (filter kategori/status/pencarian, ekspor CSV, slide-over drawer perbandingan URL redirect & log teknis terminal, tombol **Tandai Selesai** dan **Cek Ulang Target**).
- [resources/views/whatsapp/index.blade.php](resources/views/whatsapp/index.blade.php) — Halaman **Integrasi WhatsApp (Fonnte)** (konfigurasi token terenkripsi, target penerima/grup, checklist pemicu, tombol uji coba, dan pratinjau pesan WhatsApp interaktif).
- [resources/css/app.css](resources/css/app.css) & [resources/js/app.js](resources/js/app.js) — Styling komponen dan state interaktif Alpine.js (`toastManager`, `websitePage`, `vpsPage`, `logsPage`, `whatsappPage`).

---

## 3. Struktur Backend (`app/`, `routes/`, `database/`)

- **Monitoring & Alerting Services (`app/Services/`):**
  - [WebsiteMonitorService.php](app/Services/WebsiteMonitorService.php) — Probe HTTP ketersediaan website, deteksi redirect ke domain asing (header `Location` & `<meta http-equiv="refresh">`), validasi konten HTML (deteksi *blank page*, *suspended/parked*, PHP fatal error, dan `expected_keyword`), auto-detect `tech_stack`, serta simulasi POST login/register akun dummy.
  - [VpsMonitorService.php](app/Services/VpsMonitorService.php) — Mengambil metrik JSON (`cpu_usage`, `ram_usage`, `disk_usage`, `uptime`) dari endpoint agent VPS dan mengevaluasi status `aman`, `warning`, atau `penuh`.
  - [IncidentService.php](app/Services/IncidentService.php) — Deduplikasi insiden aktif di `error_logs` (`occurrence_count`), auto-resolve insiden saat target pulih, dan pembersihan referensi saat target dihapus.
  - [FonnteService.php](app/Services/FonnteService.php) — Integrasi API Fonnte untuk pesan alert insiden, notifikasi pemulihan (`recovery`), dan uji coba dengan jeda anti-spam (*cooldown*) serta pencatatan ke `alert_histories`.
- **Console Scheduler (`app/Console/Commands/` & `routes/console.php`):**
  - [RunMonitoringCommand.php](app/Console/Commands/RunMonitoringCommand.php) (`php artisan monitor:run`) — Mendukung pengecekan terjadwal sesuai `check_interval_minutes` per target (`--type=all|websites|vps`, `--force`, `--website=`, `--vps=`).
  - [routes/console.php](routes/console.php) — Menjalankan `monitor:run` setiap menit (`* * * * *`) dengan `withoutOverlapping`.
- **HTTP Layer (`app/Http/`):**
  - **Controllers:** `DashboardController`, `WebsiteController`, `VpsController`, `ErrorLogController` (termasuk stream CSV export), `WhatsappSettingController`.
  - **Form Requests:** `StoreWebsiteRequest`, `UpdateWebsiteRequest`, `StoreVpsRequest`, `UpdateVpsRequest`, `UpdateWhatsappSettingRequest` (validasi Bahasa Indonesia & `tech_stack` opsional).
  - **API Resources:** `WebsiteResource`, `VpsServerResource`, `ErrorLogResource`, `WhatsappSettingResource`.
  - Pencarian tabel memakai `whereLike(..., caseSensitive: false)` agar *case-insensitive* (`ILIKE`) di PostgreSQL.
- **Models & Helper:**
  - `Website`, `VpsServer`, `ErrorLog`, `MonitoringLog`, `AlertHistory`, `WhatsappSetting`, trait `HasMonitoringSchedule`, dan `MonitorFormat`.

---

## 4. Menjalankan di Lokal (Setup Tim)

```powershell
composer install
npm install
npm run build
copy .env.example .env
php artisan key:generate
```

Setelah mengisi kredensial Supabase pada `.env`:

```powershell
php artisan migrate:status
php artisan serve
```

Untuk menjalankan pengecekan otomatis berkala di lokal (terminal terpisah):

```powershell
php artisan schedule:work
```

### Pengujian Unit
```powershell
php artisan test --testsuite=Unit
```
*(Untuk menjalankan seluruh `tests/Feature`, aktifkan juga ekstensi `pdo_sqlite` pada `php.ini` lokal.)*
