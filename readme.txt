=== Status Layanan ===

Menghubungkan website ke panel pengelola (TXDVIL Status Layanan – Panel).

Cara pakai:
1. Pasang & aktifkan plugin.
2. Buka Settings → Status Layanan.
3. Tempel kode koneksi (diawali TXSL1.) dari panel, klik Hubungkan.

Perilaku:
- Status dicek otomatis tiap ±1 jam.
- Aktif / Segera jatuh tempo / Lewat jatuh tempo: website tampil normal;
  admin melihat pemberitahuan di dashboard.
- Ditangguhkan: pengunjung melihat halaman "ditangguhkan sementara" (HTTP 503,
  aman untuk SEO). Admin yang login tetap bisa melihat website dengan banner merah.
- Bila panel tidak bisa dihubungi, status terakhir yang berhasil tetap dipakai.
- Cache LiteSpeed, WP Rocket, W3TC, WP Super Cache, WP Fastest Cache, Breeze,
  Autoptimize dibersihkan otomatis saat status berubah.
- Konten dan data website tidak pernah diubah atau dihapus.
