# Status Layanan

Plugin WordPress untuk **website klien**. Menghubungkan website ke panel pengelola ([txsl-panel](https://github.com/txdvil/txsl-panel)) untuk status kontrak layanan.

- Dicek otomatis tiap ±1 jam (WP-Cron).
- **Aktif / Segera jatuh tempo / Lewat jatuh tempo**: website normal, admin melihat pemberitahuan di dashboard.
- **Ditangguhkan**: pengunjung melihat halaman "ditangguhkan sementara" (HTTP 503 + Retry-After, aman untuk SEO). Admin yang login tetap bisa melihat website dengan banner merah.
- Panel tidak bisa dihubungi → status terakhir yang berhasil tetap dipakai.
- Permintaan dan respons ditandatangani HMAC-SHA256, jadi status tidak bisa dipalsukan.
- Cache LiteSpeed, WP Rocket, W3TC, WP Super Cache, WP Fastest Cache, Breeze, Autoptimize dibersihkan saat status berubah.
- Konten dan data website tidak pernah diubah atau dihapus.

## Cara pakai

1. Pasang lewat TXDVIL Plugin Hub (grup **Klien**) atau upload zip dari Releases.
2. **Settings → Status Layanan**, tempel kode koneksi (`TXSL1.…`) dari panel, klik **Hubungkan**.

## Rilis

Naikkan `Version:` dan `const VER` di `status-layanan.php`, lalu push ke `main`.
