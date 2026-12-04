# Analisis Sistem dan Use Case UML — Website EWF

Dokumen ini merangkum perilaku yang dapat ditelusuri dari kode proyek saat ini. Analisis bersifat statis (source review); aplikasi/database tidak dijalankan dan tidak ada perintah migrasi atau perubahan data yang dilakukan.

## 1. Sistem dan aktor

**Batas sistem:** aplikasi web EWF berbasis Laravel. Browser berinteraksi melalui Blade dan request HTTP; Laravel menerapkan middleware, controller, model Eloquent, database dan disk `private`/`public`.

| Aktor | Hak akses |
|---|---|
| Pengunjung | Halaman informasi, lowongan, jumlah pelamar, registrasi, login dan reset password. |
| Pelamar (Applicant) | Profil, satu lamaran per email, tracking, konfirmasi wawancara, dokumen internship yang eligible, hapus akun. |
| HRD | Dashboard, lamaran, lowongan, status, jadwal wawancara, dokumen pelamar, sertifikat/LoA, ekspor. |
| Admin | Dashboard, akun HRD, status akun Applicant, log aktivitas dan profil Admin. |

Role tersimpan pada `roles` dan direlasikan oleh `users.role_id`. Registrasi publik membuat role Applicant. Middleware Admin membatasi `/admin`; middleware `hrd` membatasi `/hrd`. Beberapa endpoint lamaran hanya mensyaratkan `auth`, bukan role Applicant eksplisit.

**Peta file inti:** route HTTP ada di `routes/web.php`; alias middleware di `bootstrap/app.php`; autentikasi di `app/Http/Controllers/AuthController.php`; lamaran/tracking pelamar di `CareerApplicationController.php`; alur HRD di `HrdDashboardController.php` dan `HrdCareerOpeningController.php`; admin di `DashboardAdminController.php`, `AdminUsersController.php`, `AdminActivityLogController.php`, `AdminProfileController.php`; profil di `ProfileController.php`; model utama di `app/Models/{User,Role,StaffRegistration,InternshipRegistration,CareerOpening,ApplicationTrackingEvent,ActivityLog,Certificate}.php`; halaman di `resources/views/user`, `resources/views/hrd`, dan `resources/views/admin`; struktur DB di `database/migrations`.

## 2. Fitur pelamar

### 2.1 Halaman informasi dan lowongan

Browser `GET /`, `/kegiatan`, `/tentang-kami`, `/faq`, `/karir` → `routes/web.php` → `HomeController::index`, view route, atau `CareerApplicationController::index` → model dan Blade `resources/views/user/*` → HTML. Beranda mengarahkan Admin/HRD ke dashboard; halaman karir membaca lowongan, lamaran milik email login, jumlah pelamar, program internship dan tracking. `GET /karir/lowongan/jumlah-pelamar` (throttle 60/menit) → `applicantCounts()` → JSON jumlah email unik dengan status accepted/completed dikecualikan.

`NewsController`, `AnnouncementController` dan feed service ada, tetapi route/view berita/pengumuman aktif tidak ditemukan. Ini bukan alur publik yang dapat diakses dari route saat ini.

### 2.2 Registrasi, login, reset password, logout

**Registrasi:** form `user/register/daftar` → `POST /daftar` (guest, 5/menit) → `AuthController::register` → normalisasi/validasi → transaksi cari role Applicant dan buat/pulihkan akun soft-deleted → login dan regenerasi session → ActivityLog → redirect. Email unik; akun Applicant terhapus lunak dengan email sama dapat dipulihkan.

**Login:** form `user/register/masuk` → `POST /login` (guest, 6/menit) → `AuthController::login` → `Auth::attempt` dengan syarat status active → regenerasi session dan ActivityLog → Admin ke dashboard Admin, HRD ke dashboard HRD, lainnya ke tujuan aman. Kredensial salah atau akun nonaktif kembali dengan error validasi.

**Reset password:** `POST /lupa-password` (guest, 5/menit) → Laravel Password Broker dan `ResetPasswordNotification` → URL token → `POST /reset-password` (guest, 5/menit) → validasi token dan password (minimal 8 karakter, huruf+angka, konfirmasi) → hash password, ganti remember token dan event `PasswordReset`. Token salah/kedaluwarsa/throttle dilaporkan broker. Email reset nyata bergantung konfigurasi `MAIL_*` dan layanan mail hosting.

**Logout:** `POST /logout` (auth + no-cache) → `AuthController::logout` → ActivityLog, logout, invalidasi session dan regenerasi CSRF → HRD ke login, pengguna lain ke beranda.

### 2.3 Profil pelamar

`GET/PUT /profil`, `POST /profil/foto`, `/profil/foto-header`, `DELETE /profil` → auth + `PreventAuthenticatedResponseCaching` → `ProfileController` → `User`/registrasi → view, redirect atau JSON. Profil mengubah identitas/email unik/telepon/gender/lokasi; departemen hanya untuk HRD. Foto profil/header JPG/JPEG/PNG/WEBP maksimum 2 MB di disk public.

Hapus akun meminta password saat ini, mencatat log, menghapus registration terkait dalam transaksi dan force-delete user, menginvalidasi session serta menghapus file. Trigger DB saat registration dihapus menonaktifkan/soft-delete user. Penghapusan file setelah commit dapat meninggalkan file yatim jika storage gagal.

### 2.4 Kirim lamaran profesional atau magang/PKL

Form `user/karir.blade.php` → `POST /karir/lamar/{selectedJobId?}` (auth, no-cache, throttle 5/menit) → `CareerApplicationController::store` → validasi job/status, data diri, pendidikan/pengalaman, berkas dan consent → lock email + transaksi → `StaffRegistration` atau `InternshipRegistration` → berkas disk private → `ApplicationTrackingEvent(application_submitted)` → commit → ActivityLog → redirect sukses. Validasi gagal kembali ke form dengan input; konflik/lamaran duplikat mengembalikan notifikasi; kegagalan transaksi membersihkan upload yang sempat disimpan.

Aturan: satu lamaran staff atau internship per email (pemeriksaan lintas kedua jenis); CV wajib PDF untuk internship dan PDF/DOC/DOCX untuk staff, maksimum 5 MB; dokumen pendukung maksimum 10 MB per berkas dan total gabungan 35 MB. Magang mewajibkan pendidikan lengkap, jurusan/bidang yang cocok dengan lowongan, jenis pendaftaran dan periode valid (akhir ≥ awal). Pendidikan staff opsional. Consent privasi wajib. Email lamaran menggunakan email akun.

**Akses:** route hanya mensyaratkan `auth`, bukan middleware role Applicant. Controller menyimpan untuk email user yang login.

### 2.5 Tracking dan konfirmasi wawancara

Halaman karir → `GET /karir/pelacakan` (auth, throttle 60/menit) → `trackingUpdates()` → pencarian dua tabel registrasi berdasarkan email → JSON status/timeline. Konfirmasi → `POST /karir/lamaran/{type}/{application}/wawancara` (auth, throttle 10/menit) → `confirmInterviewAttendance()` → ownership via email, jadwal interview, validasi hadir/tidak hadir dan alasan jika absen → transaksi update dan event tracking → JSON. Bukan pemilik menghasilkan 404, belum dijadwalkan 409, input invalid 422. Event polimorfik tidak punya FK DB langsung ke tabel registrasi.

### 2.6 Dokumen hasil internship

Route auth → `showInternshipLoa()` atau `downloadInternshipDocument()` → registrasi dengan id dan email pemilik → status eligible → HTML Blade atau PDF private. LoA memerlukan accepted/completed; sertifikat memakai `isProgramCompleted()` (completed atau accepted dan tanggal akhir sudah berlalu). Dokumen belum eligible atau bukan milik user tidak diakses. Detail generate ditampilkan sebagai HTML; PDF upload dilayani dari direktori issued milik reference lamaran.

## 3. Fitur HRD

Semua route HRD memakai `auth`, no-cache dan middleware `hrd`; role dibandingkan setelah trim secara case-insensitive.

### 3.1 Dashboard, daftar, filter dan ekspor

`GET /hrd` → `HrdDashboardController::index` → query lamaran, filter/pencarian, statistik, roster dan lowongan → Blade `hrd/*`. `GET /hrd/dashboard/snapshot` (throttle 60/menit) → `dashboardSnapshot()` → JSON statistik/grafik/recent. `GET /hrd/export/{section}` → `export()` → query data → CSV streaming untuk dashboard, applicants atau roster staff/intern. Bukan PDF/Excel.

### 3.2 Kelola lowongan

Form HRD → `POST /hrd/lowongan/{type}`, `PUT /hrd/lowongan/{opening}`, `DELETE /hrd/lowongan/{opening}` → `HrdCareerOpeningController` → validasi type dan field → `CareerOpening` → redirect. Magang mewajibkan major/duration. Hapus adalah hard delete; FK `job_id` memakai `RESTRICT`, sehingga lowongan yang masih dipakai lamaran tidak dapat dihapus.

### 3.3 Pratinjau dan unduh berkas lamaran

Klik dokumen → route preview/download → `HrdDashboardController::previewApplicationDocument()` atau `downloadApplicationDocument()` → helper memeriksa tipe/id/jenis/path disk private → MIME → inline response sandboxed/no-store/nosniff atau download. PDF/gambar disajikan server; DOCX dirender lewat komponen browser di halaman HRD, sehingga bergantung aset JavaScript dan renderer. Format tak didukung menghasilkan 415; dokumen hilang 404. Rendering DOCX belum tentu identik dengan semua aplikasi office.

### 3.4 Status dan wawancara

`POST /hrd/applications/{type}/{application}/status` → `updateStatus()` → validasi → transaksi update status/reviewer, event jika berubah, ActivityLog → JSON. Status staff: pending, in_review, accepted, rejected; internship juga completed. `completed` hanya dari accepted/completed; transisi status lain tidak dibatasi state machine ketat.

`POST /hrd/applications/{type}/{application}/interview` → `scheduleInterview()` → validasi waktu masa depan Asia/Jakarta dan keterangan → simpan UTC; saat jadwal berubah attendance lama direset → event + log → JSON. Validasi gagal 422.

### 3.5 Terbitkan/unduh sertifikat dan LoA

`POST /hrd/documents` → `storeIssuedDocument()` → validasi penerima/status → PDF maksimum 10 MB atau detail generate sertifikat/LoA → simpan file/detail → ActivityLog → redirect. Eligibility internship harus terpenuhi; multi-penerima LoA divalidasi termasuk kesamaan sekolah. Route download → `downloadIssuedDocument()` → eligibility dan metadata/file → HTML hasil generate atau PDF.

## 4. Fitur Admin

Semua route memakai `auth`, no-cache dan `EnsureAdmin` role admin.

### 4.1 Dashboard

`GET /admin` → `DashboardAdminController` → agregasi akun, role, lamaran dan aktivitas → `admin/dashboard`. Dashboard laporan ringkas.

### 4.2 Manajemen pengguna

`GET /admin/users` → `AdminUsersController::index()` → hanya role Applicant/HRD, filter/pagination → view. HRD dibuat dengan validasi email, password minimal 8 karakter berisi huruf+angka dan konfirmasi; dapat diedit, dinonaktifkan/diaktifkan dan soft-delete. Applicant hanya dapat dinonaktifkan/diaktifkan lewat endpoint status. Update/hapus menolak target non-HRD. Mutasi dicatat ActivityLog.

### 4.3 Log aktivitas

`GET /admin/logs` → `AdminActivityLogController::index()` → filter role/kategori/pencarian, ringkasan dan pagination → `admin/logs`. Baca saja; kategori dipetakan dari teks aktivitas.

### 4.4 Profil Admin

`GET/PUT /admin/profile`, `POST /admin/profile/photo` → `AdminProfileController` → validasi dan simpan profil/foto public (JPG/JPEG/PNG/WEBP ≤2 MB) → view/JSON/redirect dan log aktivitas.

## 5. Otorisasi dan temuan alur

| Area | Pengamanan |
|---|---|
| Guest auth | Middleware guest dan throttle pada login/register/reset. |
| Profil/lamaran | Auth + header no-cache; controller memeriksa ownership email untuk tracking, dokumen dan attendance. |
| Admin | `EnsureAdmin` membatasi role admin. |
| HRD | Alias `hrd` terdaftar di `bootstrap/app.php`; role HRD case-insensitive. |
| Berkas pelamar | Private disk; preview mengatur MIME, CSP sandbox, nosniff dan no-store. |

**Bug tujuan redirect:** `AuthController::isAllowedCareerFragment()` hanya mengizinkan `professional-0` s.d. `professional-2`, sedangkan pilihan profesional pada form sampai indeks 4. `next=/karir#apply/professional-3` atau `professional-4` setelah auth akan ditolak dan dialihkan ke `/profil`. Pengiriman lamaran tidak terpengaruh, tetapi tujuan kembali ke form tidak sesuai.

## 6. Data dan matriks status

| Tabel/model | Kegunaan |
|---|---|
| `users`, `roles` | Kredensial, status, profil dan peran; User memakai SoftDeletes/Notifiable. |
| `staff_registrations` | Lamaran profesional, data/pengalaman/pendidikan, file, status, interview. |
| `internship_registrations` | Lamaran magang, program/periode, pendidikan/file, status/interview, sertifikat/LoA. |
| `career_openings` | Lowongan dan status; FK job_id menghambat penghapusan lowongan terpakai. |
| `career_application_tracking_events` | Timeline status/interview/attendance, relasi polimorfik dan actor. |
| `activity_logs` | Audit aktivitas user/IP/waktu; user relation menyertakan soft-deleted. |
| `certificates` | Nomor, file, penerbit/tanggal sertifikat. Detail generate juga ada di registration. |
| `password_reset_tokens`, `sessions` | Token reset dan session Laravel. |

| Entitas | Status diizinkan | Batas |
|---|---|---|
| Akun | active, inactive (alur login mensyaratkan active) | Admin toggle Applicant; HRD diubah via manajemen HRD. |
| Staff registration | pending, in_review, accepted, rejected | Tidak ada completed. |
| Internship registration | pending, in_review, accepted, rejected, completed | completed hanya dari accepted/completed. |
| Career opening | open, closed | Pendaftaran menolak lowongan non-open. |
| Interview attendance | hadir, tidak_hadir | Jika tidak hadir, alasan diwajibkan; jadwal berubah mereset konfirmasi. |

**Status ketersediaan fitur dari source:** halaman informasi/karir, auth, lamaran, tracking, HRD, Admin memiliki route/view/controller. Reset email memerlukan mail hosting aktif; storage memerlukan izin/path benar. Berita/pengumuman controller/service tidak terhubung route/view. Fitur produk/spesifikasi/live quotes disebut beberapa test/teks tetapi route/controller/view produk tidak ditemukan dalam inventaris saat ini, sehingga statusnya tidak terimplementasi pada routing saat ini.

## 7. Relasi `include` / `extend`

Relasi hanya dicantumkan untuk subalur yang wajib terjadi atau kondisi perluasan yang eksplisit.

| Use case | Relasi | Use case terkait | Alasan |
|---|---|---|---|
| Registrasi | `include` | Validasi data registrasi | Validasi wajib sebelum simpan user. |
| Login | `include` | Autentikasi dan cek status | Auth::attempt mensyaratkan status active. |
| Reset password | `include` | Validasi token/password | Password Broker dan validator selalu dipakai. |
| Kirim lamaran | `include` | Validasi persyaratan dan dokumen | Gagal validasi menghentikan penyimpanan. |
| Kirim lamaran | `include` | Simpan record dan tracking awal | Kedua jenis lamaran menghasilkan record dan event submitted. |
| Ubah status | `include` | Catat tracking status | Event dicatat ketika status berubah. |
| Terbitkan dokumen | `include` | Verifikasi kelayakan penerima | Eligibility diperiksa sebelum terbit. |
| Konfirmasi wawancara | `extend` | Isi alasan tidak hadir | Hanya berlaku saat pilihan tidak hadir. |

## 8. Diagram PlantUML per fitur

Setiap blok adalah diagram mandiri dan dapat disimpan sebagai file `.puml` sendiri.

### 8.1 Informasi publik/lowongan
```plantuml
@startuml UC01_Public
left to right direction
actor Pengunjung
rectangle "Website EWF" {
usecase "Lihat halaman informasi" as U1
usecase "Jelajah lowongan" as U2
usecase "Lihat jumlah pelamar" as U3
}
Pengunjung --> U1
Pengunjung --> U2
Pengunjung --> U3
@enduml
```

### 8.2 Registrasi
```plantuml
@startuml UC02_Register
left to right direction
actor Pengunjung
rectangle "Website EWF" {
usecase "Registrasi akun" as U1
usecase "Validasi data" as U2
}
Pengunjung --> U1
U1 ..> U2 : <<include>>
@enduml
```

### 8.3 Login
```plantuml
@startuml UC03_Login
left to right direction
actor Pengguna
rectangle "Website EWF" {
usecase "Login" as U1
usecase "Autentikasi dan cek status" as U2
}
Pengguna --> U1
U1 ..> U2 : <<include>>
@enduml
```

### 8.4 Lupa/reset password
```plantuml
@startuml UC04_ResetPassword
left to right direction
actor Pengguna
rectangle "Website EWF" {
usecase "Minta tautan reset" as U1
usecase "Reset password" as U2
usecase "Validasi token dan password baru" as U3
}
Pengguna --> U1
Pengguna --> U2
U2 ..> U3 : <<include>>
@enduml
```

### 8.5 Profil
```plantuml
@startuml UC05_Profile
left to right direction
actor Pelamar
rectangle "Website EWF" {
usecase "Lihat/ubah profil" as U1
usecase "Ubah foto profil/header" as U2
usecase "Hapus akun" as U3
usecase "Verifikasi password saat ini" as U4
}
Pelamar --> U1
Pelamar --> U2
Pelamar --> U3
U3 ..> U4 : <<include>>
@enduml
```

### 8.6 Pengajuan lamaran
```plantuml
@startuml UC06_Apply
left to right direction
actor Pelamar
rectangle "Website EWF" {
usecase "Kirim lamaran profesional" as U1
usecase "Kirim lamaran magang/PKL" as U2
usecase "Validasi syarat dan dokumen" as U3
usecase "Simpan lamaran dan tracking awal" as U4
}
Pelamar --> U1
Pelamar --> U2
U1 ..> U3 : <<include>>
U2 ..> U3 : <<include>>
U1 ..> U4 : <<include>>
U2 ..> U4 : <<include>>
@enduml
```

### 8.7 Tracking/kehadiran wawancara
```plantuml
@startuml UC07_Tracking
left to right direction
actor Pelamar
rectangle "Website EWF" {
usecase "Lihat status dan timeline" as U1
usecase "Konfirmasi kehadiran" as U2
usecase "Isi alasan tidak hadir" as U3
}
Pelamar --> U1
Pelamar --> U2
U3 ..> U2 : <<extend>>\n[jika tidak hadir]
@enduml
```

### 8.8 Dokumen internship pelamar
```plantuml
@startuml UC08_ApplicantDocs
left to right direction
actor Pelamar
rectangle "Website EWF" {
usecase "Lihat LoA" as U1
usecase "Unduh sertifikat" as U2
usecase "Cek ownership dan eligibility" as U3
}
Pelamar --> U1
Pelamar --> U2
U1 ..> U3 : <<include>>
U2 ..> U3 : <<include>>
@enduml
```

### 8.9 Dashboard/ekspor HRD
```plantuml
@startuml UC09_HrdDashboard
left to right direction
actor HRD
rectangle "Website EWF" {
usecase "Lihat dashboard dan daftar" as U1
usecase "Filter/cari pelamar" as U2
usecase "Lihat snapshot" as U3
usecase "Ekspor CSV" as U4
}
HRD --> U1
HRD --> U2
HRD --> U3
HRD --> U4
@enduml
```

### 8.10 Kelola lowongan HRD
```plantuml
@startuml UC10_HrdOpenings
left to right direction
actor HRD
rectangle "Website EWF" {
usecase "Tambah lowongan" as U1
usecase "Ubah lowongan" as U2
usecase "Hapus lowongan" as U3
}
HRD --> U1
HRD --> U2
HRD --> U3
@enduml
```

### 8.11 Review dokumen pelamar
```plantuml
@startuml UC11_HrdReview
left to right direction
actor HRD
rectangle "Website EWF" {
usecase "Pratinjau dokumen" as U1
usecase "Unduh dokumen" as U2
}
HRD --> U1
HRD --> U2
@enduml
```

### 8.12 Status/interview HRD
```plantuml
@startuml UC12_HrdStatus
left to right direction
actor HRD
rectangle "Website EWF" {
usecase "Ubah status lamaran" as U1
usecase "Catat tracking status" as U2
usecase "Jadwalkan wawancara" as U3
usecase "Lihat tracking" as U4
}
HRD --> U1
HRD --> U3
HRD --> U4
U1 ..> U2 : <<include>>
@enduml
```

### 8.13 Terbitkan dokumen internship
```plantuml
@startuml UC13_HrdIssueDocs
left to right direction
actor HRD
rectangle "Website EWF" {
usecase "Terbitkan sertifikat" as U1
usecase "Terbitkan LoA" as U2
usecase "Verifikasi penerima eligible" as U3
usecase "Unduh dokumen terbit" as U4
}
HRD --> U1
HRD --> U2
HRD --> U4
U1 ..> U3 : <<include>>
U2 ..> U3 : <<include>>
@enduml
```

### 8.14 Dashboard Admin
```plantuml
@startuml UC14_AdminDashboard
left to right direction
actor Admin
rectangle "Website EWF" {
usecase "Lihat dashboard Admin" as U1
}
Admin --> U1
@enduml
```

### 8.15 Manajemen akun
```plantuml
@startuml UC15_AdminUsers
left to right direction
actor Admin
rectangle "Website EWF" {
usecase "Lihat/filter pengguna" as U1
usecase "Buat akun HRD" as U2
usecase "Ubah akun HRD" as U3
usecase "Aktifkan/nonaktifkan akun" as U4
usecase "Hapus akun HRD" as U5
}
Admin --> U1
Admin --> U2
Admin --> U3
Admin --> U4
Admin --> U5
@enduml
```

### 8.16 Log dan profil Admin
```plantuml
@startuml UC16_AdminLogProfile
left to r![alt text](image.png)ight direction
actor Admin
rectangle "Website EWF" {
usecase "Cari/filter log aktivitas" as U1
usecase "Lihat/ubah profil Admin" as U2
usecase "Ubah foto Admin" as U3
}
Admin --> U1
Admin --> U2
Admin --> U3
@enduml
```

## 9. Batasan verifikasi

Dokumen membuktikan alur yang didefinisikan kode, bukan keberhasilan konfigurasi hosting. Deployment harus menyediakan mailer/URL aplikasi, skema DB yang sesuai migration, izin disk private/public dan symlink storage, ekstensi PHP upload serta aset JavaScript DOCX. Pengujian runtime tidak dijalankan pada analisis read-only ini.
