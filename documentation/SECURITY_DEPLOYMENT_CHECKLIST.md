# LABOR_STATION — Security Deployment Checklist

Dokumen ini adalah checklist operasional sebelum LABOR_STATION ditempatkan pada lingkungan production. Checklist ini tidak menyatakan bahwa infrastruktur production telah tersedia atau telah diaudit.

## 1. Application and secrets

- [ ] Set `APP_ENV=production`.
- [ ] Set `APP_DEBUG=false`; pastikan konfigurasi cache Laravel dibangun ulang setelah perubahan environment.
- [ ] Set `APP_URL` ke origin HTTPS backend yang sebenarnya.
- [ ] Set `NEXT_PUBLIC_API_URL` ke URL absolut HTTPS backend dengan path `/api` sebelum `next build`; build production kini gagal jika variabel tidak ada atau memakai HTTP.
- [ ] Simpan `APP_KEY`, database password, mail credentials, dan token di secret manager milik platform deployment. Jangan menyimpan secret di Git, image container, log, atau dokumentasi.
- [ ] Batasi akses operator ke secret berdasarkan least privilege dan rotasi credential ketika personel atau sistem terkait berubah.
- [ ] Pastikan direktori `storage` dan `bootstrap/cache` writable hanya oleh user proses aplikasi; source code dan file konfigurasi lain tidak writable oleh web process.

## 2. Browser, CORS, cookies, and transport

- [ ] Sajikan frontend dan API hanya melalui HTTPS; redirect HTTP ke HTTPS di reverse proxy/load balancer.
- [ ] Set `CORS_ALLOWED_ORIGINS` hanya ke origin frontend yang benar-benar digunakan. Jangan memakai wildcard bersama credential cookies. Konfigurasi production menolak origin kosong, wildcard, HTTP, path, atau kredensial saat boot.
- [ ] Set `SANCTUM_STATEFUL_DOMAINS` ke hostname SPA yang benar, tanpa skema URL. Production wajib mengisi daftar eksplisit hostname frontend; konfigurasi kosong, wildcard, skema, path, dan loopback ditolak saat boot.
- [ ] Pertahankan `SESSION_SECURE_COOKIE=true` pada production.
- [ ] Gunakan `SESSION_HTTP_ONLY=true`; pilih `SESSION_SAME_SITE` sesuai topologi deployment. Untuk SPA same-site, mulai dari `lax`; konfigurasi cross-site `none` hanya jika benar-benar diperlukan dan selalu bersama HTTPS.
- [ ] Aktifkan HSTS di edge/reverse proxy setelah semua subdomain terkait benar-benar HTTPS. Tambahkan `includeSubDomains` atau `preload` hanya setelah audit domain.
- [ ] Verifikasi response headers pada frontend dan API: `X-Content-Type-Options: nosniff`, `X-Frame-Options: DENY` (atau kebijakan framing yang memang diperlukan), dan `Referrer-Policy`.
- [ ] Rancang Content Security Policy berdasarkan inventaris script, style, image, font, API, dan kebutuhan Next.js. Terapkan nonce/hash yang kompatibel; jangan menyalin CSP ketat secara membabi buta karena dapat mematahkan runtime atau fitur POS.
- [ ] Jangan mempercayai header `X-Forwarded-*` dari klien. Konfigurasikan trusted proxy Laravel hanya untuk alamat proxy/load balancer yang dikelola.

## 3. Database and network

- [ ] Tempatkan database pada private network; jangan expose port database ke internet publik.
- [ ] Buat database account khusus aplikasi dengan hak minimum yang dibutuhkan runtime. Pisahkan account migrasi/administrasi dari account runtime bila platform memungkinkan.
- [ ] Untuk PostgreSQL production, set `DB_SSLMODE=verify-full` dan sediakan CA trust yang valid melalui mekanisme TLS/libpq pada host aplikasi. Jangan menurunkan ke `prefer` atau `require` untuk mengatasi kegagalan validasi sertifikat. Konfigurasi Laravel memaksa `verify-full` ketika `APP_ENV=production`, tidak dapat diturunkan melalui `DB_SSLMODE`; sediakan CA trust yang benar.
- [ ] Untuk MySQL/MariaDB production, set `MYSQL_ATTR_SSL_CA` ke file CA yang readable dan mount dari secret/config store. Config Laravel menolak boot production bila driver `pdo_mysql`, constant verifikasi server, atau file CA tidak tersedia; verifikasi sertifikat server dipaksa aktif. Jangan menyimpan CA private key atau credential di repository.
- [ ] Verifikasi TLS dari host aplikasi ke database dengan koneksi nyata; konfigurasi environment saja bukan bukti bahwa TLS aktif.
- [ ] Batasi inbound database hanya dari workload aplikasi, job worker, dan operator yang memang memerlukan akses.

## 4. Authentication and authorization

- [ ] Verifikasi seluruh endpoint API memerlukan autentikasi kecuali endpoint publik yang memang disengaja.
- [ ] Periksa otorisasi server-side pada setiap operasi dan setiap object ID; jangan mengandalkan role, permission, user ID, atau tenant ID dari frontend.
- [ ] Uji akses horizontal dan vertical (BOLA/IDOR), termasuk record milik user lain dan role yang lebih rendah.
- [ ] Pastikan perubahan permission, role, pembayaran, refund, dan status transaksi tercatat pada audit trail yang sesuai.
- [ ] Tetapkan masa berlaku Personal Access Token dan proses pencabutannya untuk credential yang terkompromi. `SANCTUM_EXPIRATION_MINUTES` tidak membatasi session SPA.
- [ ] Tetapkan `SESSION_LIFETIME` secara eksplisit berdasarkan risiko terminal POS dan kebijakan operasional; nilai repository saat ini 120 menit idle. Uji expiry session di lingkungan deployment.
- [ ] Pastikan kegagalan login tidak mengungkap apakah email terdaftar, password salah, atau akun belum memiliki role.
- [ ] Verifikasi rate limit login per akun dan per IP, termasuk respons 429 dan observabilitas percobaan gagal.
- [ ] Uji siklus session SPA: CSRF bootstrap, login dengan session ID yang diregenerasi, akses `/api/me`, dan logout yang mengakhiri session.
- [ ] Endpoint authenticated API dibatasi 120 request/menit per user dan 600 request/menit per IP; tinjau limit berdasarkan pola trafik nyata dan kapasitas server.

## 5. Data protection, backup, and recovery

- [ ] Enkripsi backup dan batasi siapa yang dapat membaca atau memulihkannya.
- [ ] Tetapkan RPO/RTO dan retensi backup sesuai kebutuhan operasional bisnis.
- [ ] Lakukan restore drill berkala ke lingkungan terisolasi; backup yang belum pernah diuji restore belum dapat dianggap dapat dipulihkan.
- [ ] Pastikan log tidak menyimpan password, access token, cookie, secret, payment credentials, atau payload pribadi yang tidak diperlukan.
- [ ] Tetapkan retensi dan akses audit log; lindungi log dari modifikasi oleh akun aplikasi biasa.

## 6. Monitoring and incident response

- [ ] Pantau error rate API, latency, database availability, queue failures, disk usage, dan kegagalan autentikasi.
- [ ] Kirim alert untuk lonjakan 401/403/429/5xx, kegagalan backup, dan anomali akses.
- [ ] Pastikan exception production tidak menampilkan stack trace atau konfigurasi sensitif kepada pengguna.
- [ ] Dokumentasikan pemilik insiden, jalur eskalasi, rotasi secret, pencabutan token, dan prosedur pemulihan.
- [ ] Uji bahwa log dan alert tidak membocorkan data sensitif.

## 7. Release gate

Release production ditahan jika salah satu kondisi berikut belum dimitigasi:

- Critical/High security finding masih terbuka.
- Branch protection dan required status checks belum dapat diverifikasi; jangan merge sebelum admin repository membuktikan proteksi branch target dan kewajiban CI.
- TLS database production belum diverifikasi melalui koneksi nyata (PostgreSQL `verify-full` atau MySQL/MariaDB dengan CA terpasang dan verifikasi sertifikat aktif).
- Backup dan restore belum diuji.
- Authorization/BOLA tests gagal.
- Supplier stock receipt duplicate submission, invoice uniqueness, atomic stock movement, and rollback tests fail.
- Inventory sale-consumption snapshots dan OFFLINE refund restoration harus lulus exact-head regression tests serta concurrency/idempotency tests pada production database engine sesuai [Inventory Consumption Design](INVENTORY_CONSUMPTION_DESIGN.md). CI memverifikasi row locking dua koneksi PostgreSQL, serialisasi critical section pembayaran, dan unique payment guard; pengujian request HTTP API simultan untuk payment/refund/stock tetap menjadi release gate.
- Secret atau debug detail terekspos.
- Monitoring dan jalur respons insiden belum siap.

## 8. Current repository verification boundary

Yang telah diperiksa pada branch security hardening:

- Laravel CORS menggunakan daftar origin eksplisit dari environment.
- Session cookie default menjadi Secure ketika `APP_ENV=production`.
- Sanctum Personal Access Token expiration memiliki default 60 menit; session SPA memiliki masa idle terpisah dari `SESSION_LIFETIME` (default repository 120 menit).
- Endpoint login menerapkan batas 5 percobaan per akun dan 30 per IP per menit; endpoint authenticated API menerapkan batas 120 request per user dan 600 per IP per menit.
- Session SPA diregenerasi saat login, ditolak untuk origin yang tidak termasuk Sanctum stateful domains, dan diinvalidasi saat logout; cookie production Secure/HttpOnly dan session payload terenkripsi secara default.
- Verifikasi password tetap menjalankan bcrypt untuk email yang tidak ditemukan guna mengurangi perbedaan waktu respons saat enumerasi akun.
- Logout session menginvalidasi session, merotasi CSRF token, dan membersihkan cached auth guards.
- Production config gagal-boot jika CORS origins tidak exact HTTPS atau Sanctum stateful domains tidak didefinisikan dengan benar.
- Test suite mencakup rotasi session ID saat login, allowlist origin Sanctum, akses transaksi tanpa permission, serta pengabaian `user_id` dari payload.
- Authenticated API memakai throttle 120 request/menit per user dan 600 request/menit per IP.
- PostgreSQL integration test menggunakan dua koneksi untuk membuktikan blocking `FOR UPDATE`, pembacaan state setelah commit, serta unique guard untuk payment, refund, consumption, dan restoration header; ini bukan simulasi dua HTTP request simultan.
- Next.js menambahkan baseline `X-Content-Type-Options`, `X-Frame-Options`, dan `Referrer-Policy`.
- CI memeriksa test suite backend pada PHP 8.4 dan 8.5 dengan `pdo_mysql` aktif, syntax PHP, audit dependency production, fail-closed production security configuration (termasuk negative test wildcard CORS/loopback Sanctum dan MySQL tanpa CA), lint, TypeScript, dan build frontend.
- [UAT and Release Checklist](UAT_RELEASE_CHECKLIST.md) menyediakan skenario acceptance test POS end-to-end; seluruh skenario masih berstatus Not run sampai dieksekusi pada staging.

Yang belum dapat dibuktikan hanya dari repository:

- TLS database yang benar-benar aktif dan tervalidasi pada server production.
- API HTTP-level concurrent request tests untuk payment, refund, dan inventory masih belum dijalankan; pengujian dua koneksi membuktikan database lock dan unique guard, bukan alur end-to-end request bersamaan.
- Private network/firewall database, konfigurasi reverse proxy, HSTS, dan trusted proxy.
- CSP final yang aman dan kompatibel dengan seluruh fitur aplikasi.
- Backup, restore drill, monitoring, alert routing, dan incident response production.
- Row-level tenant isolation. Model saat ini single-business/single-tenant; multi-outlet atau multi-tenant memerlukan model kepemilikan dan query scoping tersendiri.
- GitHub branch protection dan required status checks belum dapat diverifikasi dengan akses repository saat audit; admin repository harus mengaktifkan dan membuktikan pengaturan tersebut sebelum merge.
- Owner-confirmed recipe-backed stock consumption on READY + PAID orders (atomically transitioning to COMPLETED), immutable ingredient usage snapshots, and idempotent OFFLINE refund stock restoration; see [Inventory Consumption Design](INVENTORY_CONSUMPTION_DESIGN.md).

Jangan menandai checklist sebagai lulus sebelum bukti konfigurasi dan pengujian lingkungan production tersedia.
