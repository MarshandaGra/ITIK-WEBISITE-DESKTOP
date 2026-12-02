# 🎓 ITIK - Sistem Terintegrasi Pendidikan SMKN 2 Jember

## 📌 Deskripsi Project
**ITIK** adalah platform manajemen dan evaluasi pendidikan yang dikembangkan khusus untuk studi kasus **SMK Negeri 2 Jember**. Sistem ini bertujuan untuk meminimalisir *human error* dalam manajemen ujian dan memberikan kemudahan akses bagi guru serta siswa melalui ekosistem Web (Dashboard Admin/Guru) dan Mobile (Aplikasi Siswa).

## ✨ Fitur Utama
* **Manajemen materi dan Soal Massal:** Guru dapat mengunduh *template* Excel, mengisinya secara *offline*, dan mengunggahnya (import) kembali ke sistem.
* **Dashboard Terintegrasi:** Web admin berbasis Laravel untuk manajemen data akademik.
* **Aplikasi Ujian Siswa:** Aplikasi *mobile* berbasis Flutter yang ringan dan mudah digunakan siswa.

## 🛠️ Teknologi yang Digunakan
* **Backend & API:** Laravel (PHP)
* **Frontend Web:** Bootstrap 5 / Blade Template
* **Mobile App:** Flutter (Dart)
* **Database:** MySQL

## 👥 Tim Pengembang (Kelompok 1)
Berikut adalah pembagian peran dalam pengembangan sistem ITIK:

| Nama Anggota | Peran / Tugas Spesifik |
| :--- | :--- |
| **Sa'dan Arya Diputra** | **Project Manager & System Analyst** (Merancang ERD, Flowchart, API, & mengawasi repository) |
| **Natasya Mei Dista** | **Mobile Developer** (Mengembangkan aplikasi Flutter dan integrasi REST API) |
| **Marshanda Gracella Andryanta** | **Backend Developer** (Membuat logika Laravel, Database Migration, & fitur Import Excel) |
| **Achamd Kevin Arisandi** | **Frontend Web Developer** (Melakukan Slicing UI dan integrasi layout Blade Laravel) |
| **Muhammad Ryo Fabriyansah** | **UI/UX Designer & QA** (Merancang desain Figma awal dan melakukan *testing* sistem) |

## 🚀 Cara Instalasi (Local Development)

### Persyaratan:
* PHP >= 8.3 dan Composer
* MySQL/MariaDB (Laragon)
* Node.js dan npm untuk aset web
* Flutter untuk aplikasi mobile (repo terpisah)

### Setup Laravel dan database:
1. Clone repository ini dan masuk ke folder project.
2. Install dependency PHP: `composer install`.
3. Salin `.env.example` menjadi `.env`, lalu isi koneksi MySQL lokal, misalnya `DB_DATABASE=itik`, `DB_USERNAME=root`, dan password sesuai konfigurasi Laragon.
4. Pastikan konfigurasi lokal memakai `APP_ENV=local`, `APP_DEBUG=true`, dan `APP_URL=http://127.0.0.1:8000`. Jangan memakai kredensial production pada `.env` lokal.
5. Buat key aplikasi: `php artisan key:generate`.
6. Buat database kosong bernama `itik` di MySQL. Folder `database/migrations` adalah satu-satunya sumber skema; jalankan `php artisan migrate` untuk membuat tabel.
7. (Opsional) Import data awal dari `database/itik.sql` hanya ke database development setelah memastikan dump tersebut aman dan sesuai versi migrasi. Jangan menggunakannya sebagai pengganti migrasi atau mengimpor dump lama ke production tanpa meninjau dampaknya.
8. Buat tautan file publik: `php artisan storage:link`.
9. Jika materi PDF tidak ikut tersedia di storage lokal, salin file PDF ke `storage/app/public/materi` dan pastikan nilai `isi_materi` pada database menunjuk ke path relatif, misalnya `materi/nama-file.pdf`.
10. Install dependency frontend dengan `npm install`, lalu jalankan `npm run dev` saat mengembangkan UI atau `npm run build` untuk aset siap pakai.

### Menjalankan website dan API:
Laravel menyajikan halaman website dan API dari aplikasi yang sama. Tidak perlu server terpisah untuk membuka website di browser.

```powershell
php artisan serve --host=0.0.0.0 --port=8000
```

Buka `http://127.0.0.1:8000` di browser pada komputer yang sama. Jika menggunakan virtual host Apache Laragon, arahkan document root ke folder `public` dan buka domain `.test`; jangan menjalankan `php artisan serve` pada port yang sama.

### Menghubungkan aplikasi Flutter:
`API_BASE_URL` harus berisi URL hingga prefix `/api`:

* Android Emulator: `http://10.0.2.2:8000/api`
* Perangkat fisik: `http://<IP-LAN-KOMPUTER>:8000/api` (contoh format: `http://192.168.0.10:8000/api`)

Pastikan ponsel dan komputer berada di jaringan yang sama, server Laravel mendengarkan pada `0.0.0.0`, dan firewall Windows mengizinkan koneksi masuk ke port `8000`. Jalankan dari repository Flutter:

```powershell
flutter run --dart-define=API_BASE_URL=http://<IP-LAN-KOMPUTER>:8000/api
```

Jangan gunakan `127.0.0.1` untuk perangkat fisik karena alamat tersebut menunjuk ke ponsel itu sendiri. Gunakan `http://`, bukan `https://`, untuk server pengembangan lokal.

### Kontrak API mobile yang digunakan:
Semua endpoint berikut memerlukan token Sanctum Bearer kecuali login.

| Endpoint | Fungsi |
| :--- | :--- |
| `POST /api/login` | Login siswa/guru dan memperoleh token |
| `GET /api/siswa/materi` | Daftar materi aktif untuk kelas siswa |
| `GET /api/siswa/materi/{materi}/pdf` | Unduh PDF materi yang ditugaskan ke kelas siswa |
| `POST /api/siswa/kuis/{kuis}/mulai` | Membuat atau melanjutkan sesi kuis |
| `GET /api/siswa/kuis/{kuis}` | Memuat soal dan draft jawaban tanpa kunci jawaban |
| `PUT /api/siswa/kuis/{kuis}/jawaban` | Simpan pilihan jawaban atau `jawaban_teks` untuk soal essay |
| `POST /api/siswa/kuis/{kuis}/submit` | Kumpulkan kuis; jawaban tersimpan untuk evaluasi |
| `GET /api/siswa/nilai/{mengerjakan}/evaluasi` | Evaluasi milik siswa sesuai kebijakan tampil jawaban kuis |
| `GET /api/guru/kelas` | Ringkasan kelas aktif yang diajar guru |
| `GET /api/guru/tahun-ajaran/aktif` | Tahun ajaran aktif |
| `GET /api/guru/materi/{materi}/pdf` | Unduh PDF materi pada kelas/mapel yang diajar guru |

Contoh simpan jawaban essay:

```json
{
  "id_soal": "S001",
  "jawaban_teks": "Tuliskan jawaban siswa di sini."
}
```

Jawaban essay tetap berstatus menunggu penilaian sampai guru memberi nilai. Endpoint evaluasi hanya mengembalikan jawaban setelah kuis dikumpulkan, sesuai pengaturan `tampil_jawaban`, dan hanya kepada pemilik pengerjaan.

### Production:
Production harus menggunakan web server yang didukung hosting (misalnya Nginx/Apache) dengan document root `public`, HTTPS, `.env` production yang aman, dan migrasi terencana melalui `php artisan migrate --force`. Jangan menjalankan `php artisan serve` sebagai web server production. Pastikan backup database dan file PDF tersedia sebelum deployment.

### 🔄 SOP Harian GitHub (Penggunaan Branch)
1. Ambil Kode Terbaru Dulu:
   `git checkout main`
   `git pull origin main`
2. Buat Cabang (Branch) Baru
   `git checkout -b (perlu isi nama-tugas/halaman/fitur)`
3. mulailah coding 
4. jika sudah Mulai Ngoding & Simpan (Commit)
   `git add .`
   `git commit -m "(perlu isi nama-tugas/halaman/fitur)"`
5. Kirim Branch ke GitHub (Push)
   `git push origin (perlu isi nama-tugas/halaman/fitur)`

### 📝 Aturan Penulisan Pesan Commit
Agar riwayat pengembangan proyek tetap rapi dan mudah dilacak, tim wajib menggunakan standar awalan (*prefix*) berikut saat melakukan `git commit -m "..."`:

| Awalan (Prefix) | Fungsi / Penjelasan | Contoh Penggunaan |
| :--- | :--- | :--- |
| **`feat:`** | **(Feature)** Menambah fitur, halaman, atau fungsi baru pada sistem. | `feat: membuat halaman dashboard siswa` |
| **`fix:`** | **(Bug Fix)** Memperbaiki *error* atau *bug* pada aplikasi. | `fix: memperbaiki tombol login yang tidak berfungsi` |
| **`docs:`** | **(Documentation)** Mengubah dokumen non-kode seperti file `README.md`. | `docs: menambahkan cara instalasi database` |
| **`style:`** | **(Styling)** Merapikan format kode (spasi, indentasi) tanpa mengubah logika. | `style: merapikan spasi pada file controller` |
| **`refactor:`** | **(Refactoring)** Merombak atau mengoptimalkan struktur kode agar lebih bersih. | `refactor: menyederhanakan logika perhitungan nilai` |
| **`chore:`** | **(Chores)** Tugas pemeliharaan teknis (install package, ubah konfigurasi). | `chore: install package bootstrap untuk frontend` |