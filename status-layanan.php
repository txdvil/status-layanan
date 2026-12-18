<?php
/**
 * Plugin Name: Status Layanan
 * Description: Menghubungkan website ini ke panel pengelola untuk status layanan (kontrak hosting & pemeliharaan). Bila tagihan perpanjangan belum diselesaikan melewati masa tenggang, website menampilkan halaman "ditangguhkan sementara" kepada pengunjung sampai pelunasan. Konten dan data website tidak diubah atau dihapus.
 * Version: 1.0.0
 * Author: TXDVIL
 * Requires PHP: 7.4
 * Requires at least: 5.8
 * Text Domain: status-layanan
 */

defined( 'ABSPATH' ) || exit;

final class TXSL_Client {

	const VER   = '1.0.0';
	const CONN  = 'txsl_conn';
	const STATE = 'txsl_state';
	const HOOK  = 'txsl_check';
	const SLUG  = 'status-layanan';

	public static function init() {
		add_action( self::HOOK, array( __CLASS__, 'check' ) );
		add_action( 'init', array( __CLASS__, 'ensure_cron' ) );
		add_action( 'template_redirect', array( __CLASS__, 'maybe_lock' ), 0 );
		add_action( 'admin_notices', array( __CLASS__, 'admin_notice' ) );
		add_action( 'admin_bar_menu', array( __CLASS__, 'admin_bar' ), 100 );
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_post_txsl_save', array( __CLASS__, 'handle_save' ) );
		add_action( 'admin_post_txsl_check', array( __CLASS__, 'handle_check' ) );
		add_action( 'admin_post_txsl_disconnect', array( __CLASS__, 'handle_disconnect' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( __FILE__ ), array( __CLASS__, 'action_links' ) );
	}

	/* ------------------------------------------------------------------ state */

	public static function conn() {
		$c = get_option( self::CONN );
		return ( is_array( $c ) && ! empty( $c['h'] ) && ! empty( $c['i'] ) && ! empty( $c['k'] ) ) ? $c : null;
	}

	public static function state() {
		$s = get_option( self::STATE, array() );
		return wp_parse_args(
			is_array( $s ) ? $s : array(),
			array(
				'status'     => 'active',
				'message'    => '',
				'contact'    => '',
				'due'        => '',
				'days'       => null,
				'checked'    => 0,
				'last_ok'    => 0,
				'last_error' => '',
			)
		);
	}

	public static function parse_code( $code ) {
		$code = trim( (string) $code );
		if ( 0 !== strpos( $code, 'TXSL1.' ) ) {
			return null;
		}
		$json = base64_decode( substr( $code, 6 ), true );
		$data = $json ? json_decode( $json, true ) : null;
		if ( ! is_array( $data ) || empty( $data['h'] ) || empty( $data['i'] ) || empty( $data['k'] ) ) {
			return null;
		}
		if ( ! wp_http_validate_url( $data['h'] ) ) {
			return null;
		}
		return array(
			'h' => esc_url_raw( $data['h'] ),
			'i' => sanitize_key( $data['i'] ),
			'k' => (string) $data['k'],
		);
	}

	/* ------------------------------------------------------------------ cron */

	public static function ensure_cron() {
		if ( self::conn() && ! wp_next_scheduled( self::HOOK ) ) {
			wp_schedule_event( time() + 60, 'hourly', self::HOOK );
		}
	}

	public static function activate() {
		if ( ! wp_next_scheduled( self::HOOK ) ) {
			wp_schedule_event( time() + 60, 'hourly', self::HOOK );
		}
	}

	public static function deactivate() {
		wp_clear_scheduled_hook( self::HOOK );
	}

	/**
	 * Ambil status dari panel. Bila panel tidak bisa dihubungi, status terakhir dipertahankan.
	 *
	 * @return true|string true bila berhasil, pesan error bila gagal.
	 */
	public static function check() {
		$c = self::conn();
		if ( ! $c ) {
			return 'Belum terhubung ke panel.';
		}
		$state = self::state();
		$old   = $state['status'];

		$t   = time();
		$res = wp_remote_post(
			$c['h'],
			array(
				'timeout' => 15,
				'body'    => array(
					'id'       => $c['i'],
					't'        => $t,
					'sig'      => hash_hmac( 'sha256', $c['i'] . '|' . $t, $c['k'] ),
					'site_url' => home_url( '/' ),
					'wp'       => get_bloginfo( 'version' ),
					'ver'      => self::VER,
				),
			)
		);

		$state['checked'] = time();
		$err              = '';

		if ( is_wp_error( $res ) ) {
			$err = 'Tidak bisa menghubungi panel: ' . $res->get_error_message();
		} else {
			$code = wp_remote_retrieve_response_code( $res );
			$body = json_decode( wp_remote_retrieve_body( $res ), true );
			if ( 200 !== $code ) {
				$e   = is_array( $body ) && ! empty( $body['error'] ) ? $body['error'] : 'HTTP ' . $code;
				$map = array(
					'unknown_site'  => 'Website ini tidak terdaftar di panel (mungkin sudah dihapus).',
					'bad_signature' => 'Kode koneksi tidak valid (kunci mungkin sudah dibuat ulang).',
					'clock_skew'    => 'Jam server website ini berbeda jauh dengan panel.',
				);
				$err = isset( $map[ $e ] ) ? $map[ $e ] : 'Panel menolak permintaan (' . $e . ').';
			} elseif ( ! is_array( $body ) || empty( $body['payload'] ) || empty( $body['sig'] ) ) {
				$err = 'Respons panel tidak dikenali.';
			} elseif ( ! hash_equals( hash_hmac( 'sha256', $body['payload'], $c['k'] ), (string) $body['sig'] ) ) {
				$err = 'Tanda tangan respons panel tidak cocok.';
			} else {
				$p = json_decode( $body['payload'], true );
				if ( ! is_array( $p ) || ( $p['id'] ?? '' ) !== $c['i'] || abs( time() - (int) ( $p['ts'] ?? 0 ) ) > 3600 ) {
					$err = 'Data status dari panel tidak valid.';
				} else {
					$allowed          = array( 'active', 'warning', 'overdue', 'suspended' );
					$state['status']  = in_array( $p['status'], $allowed, true ) ? $p['status'] : 'active';
					$state['message'] = sanitize_textarea_field( (string) ( $p['message'] ?? '' ) );
					$state['contact'] = sanitize_text_field( (string) ( $p['contact'] ?? '' ) );
					$state['due']     = sanitize_text_field( (string) ( $p['due'] ?? '' ) );
					$state['days']    = isset( $p['days'] ) ? (int) $p['days'] : null;
					$state['last_ok'] = time();
				}
			}
		}

		$state['last_error'] = $err;
		update_option( self::STATE, $state, true );

		if ( ( 'suspended' === $old ) !== ( 'suspended' === $state['status'] ) ) {
			self::purge_cache();
		}

		return $err ? $err : true;
	}

	/** Bersihkan cache halaman supaya perubahan status langsung terlihat. */
	public static function purge_cache() {
		if ( function_exists( 'wp_cache_flush' ) ) {
			wp_cache_flush();
		}
		do_action( 'litespeed_purge_all' );                                   // LiteSpeed Cache.
		if ( function_exists( 'rocket_clean_domain' ) ) {
			rocket_clean_domain();                                            // WP Rocket.
		}
		if ( function_exists( 'w3tc_flush_all' ) ) {
			w3tc_flush_all();                                                 // W3 Total Cache.
		}
		if ( function_exists( 'wp_cache_clear_cache' ) ) {
			wp_cache_clear_cache();                                           // WP Super Cache.
		}
		if ( isset( $GLOBALS['wp_fastest_cache'] ) && method_exists( $GLOBALS['wp_fastest_cache'], 'deleteCache' ) ) {
			$GLOBALS['wp_fastest_cache']->deleteCache( true );                // WP Fastest Cache.
		}
		do_action( 'breeze_clear_all_cache' );                                // Breeze.
		if ( class_exists( 'autoptimizeCache' ) && method_exists( 'autoptimizeCache', 'clearall' ) ) {
			autoptimizeCache::clearall();                                     // Autoptimize.
		}
		do_action( 'txsl_purge_cache' );
	}

	/* ------------------------------------------------------------------ front-end */

	public static function is_suspended() {
		return self::conn() && 'suspended' === self::state()['status'];
	}

	public static function maybe_lock() {
		if ( ! self::is_suspended() ) {
			return;
		}
		if ( current_user_can( 'manage_options' ) ) {
			add_action( 'wp_footer', array( __CLASS__, 'admin_front_banner' ) );
			return;
		}
		self::render_suspend_page();
	}

	public static function render_suspend_page() {
		$st      = self::state();
		$name    = get_bloginfo( 'name' );
		$message = $st['message'] ? $st['message'] : 'Layanan website ini sedang ditangguhkan sementara. Silakan hubungi pengelola website untuk informasi lebih lanjut.';
		$contact = $st['contact'];
		$icon    = get_site_icon_url( 128 );

		nocache_headers();
		status_header( 503 );
		header( 'Retry-After: 3600' );
		header( 'X-Robots-Tag: noindex' );
		header( 'X-LiteSpeed-Cache-Control: no-cache' );
		header( 'Content-Type: text/html; charset=utf-8' );
		if ( ! defined( 'DONOTCACHEPAGE' ) ) {
			define( 'DONOTCACHEPAGE', true );
		}
		?><!doctype html>
<html lang="<?php echo esc_attr( get_bloginfo( 'language' ) ); ?>">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<meta name="robots" content="noindex">
<title><?php echo esc_html( $name ); ?> — Ditangguhkan sementara</title>
<style>
*{box-sizing:border-box}
body{margin:0;min-height:100vh;display:flex;align-items:center;justify-content:center;padding:24px;
font-family:-apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,"Helvetica Neue",Arial,sans-serif;
background:#f4f5f7;color:#1f2328}
.card{max-width:520px;width:100%;background:#fff;border-radius:16px;padding:40px 32px;text-align:center;
box-shadow:0 1px 3px rgba(0,0,0,.06),0 8px 24px rgba(0,0,0,.06)}
.icon{width:64px;height:64px;margin:0 auto 20px;border-radius:50%;background:#fff4e5;display:flex;align-items:center;justify-content:center}
.logo{width:64px;height:64px;border-radius:12px;margin:0 auto 20px;display:block}
.site{font-size:14px;color:#656d76;margin:0 0 6px;letter-spacing:.02em}
h1{font-size:22px;margin:0 0 14px;line-height:1.3}
p.msg{font-size:15px;line-height:1.65;color:#424a53;margin:0}
.contact{margin-top:24px;padding-top:20px;border-top:1px solid #eaeef2;font-size:14px;color:#424a53}
.contact strong{display:block;font-size:15px;margin-top:4px;color:#1f2328}
@media (prefers-color-scheme:dark){body{background:#0d1117;color:#e6edf3}.card{background:#161b22;box-shadow:none;border:1px solid #30363d}
p.msg,.contact{color:#c9d1d9}.contact strong{color:#e6edf3}.contact{border-color:#30363d}.icon{background:#3d2a12}}
</style>
</head>
<body>
<main class="card">
<?php if ( $icon ) : ?>
	<img class="logo" src="<?php echo esc_url( $icon ); ?>" alt="">
<?php else : ?>
	<div class="icon"><svg width="28" height="28" viewBox="0 0 24 24" fill="none" stroke="#bc4c00" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="4" y="11" width="16" height="10" rx="2"/><path d="M8 11V7a4 4 0 0 1 8 0v4"/></svg></div>
<?php endif; ?>
	<p class="site"><?php echo esc_html( $name ); ?></p>
	<h1>Website sedang ditangguhkan sementara</h1>
	<p class="msg"><?php echo nl2br( esc_html( $message ) ); ?></p>
<?php if ( $contact ) : ?>
	<div class="contact">Informasi lebih lanjut:<strong><?php echo esc_html( $contact ); ?></strong></div>
<?php endif; ?>
</main>
</body>
</html>
		<?php
		exit;
	}

	public static function admin_front_banner() {
		echo '<div style="position:fixed;left:0;right:0;bottom:0;z-index:999999;background:#cf222e;color:#fff;padding:10px 16px;font:600 14px/1.4 sans-serif;text-align:center">'
			. 'Website ini sedang DITANGGUHKAN untuk pengunjung. Anda melihatnya karena login sebagai admin. '
			. '<a style="color:#fff;text-decoration:underline" href="' . esc_url( admin_url( 'options-general.php?page=' . self::SLUG ) ) . '">Detail</a></div>';
	}

	/* ------------------------------------------------------------------ admin */

	public static function admin_notice() {
		if ( ! current_user_can( 'manage_options' ) || ! self::conn() ) {
			return;
		}
		$st = self::state();
		$cls = array(
			'warning'   => 'notice-warning',
			'overdue'   => 'notice-warning',
			'suspended' => 'notice-error',
		);
		if ( ! isset( $cls[ $st['status'] ] ) ) {
			return;
		}
		$title = 'suspended' === $st['status'] ? 'Website ditangguhkan untuk pengunjung.' : 'Pemberitahuan layanan website.';
		$extra = $st['contact'] ? ' Hubungi: ' . $st['contact'] . '.' : '';
		printf(
			'<div class="notice %s"><p><strong>%s</strong> %s%s</p></div>',
			esc_attr( $cls[ $st['status'] ] ),
			esc_html( $title ),
			esc_html( $st['message'] ),
			esc_html( $extra )
		);
	}

	public static function admin_bar( $bar ) {
		if ( ! current_user_can( 'manage_options' ) || ! self::is_suspended() ) {
			return;
		}
		$bar->add_node(
			array(
				'id'    => 'txsl-suspended',
				'title' => '<span style="background:#cf222e;color:#fff;padding:2px 8px;border-radius:3px">⏸ Ditangguhkan</span>',
				'href'  => admin_url( 'options-general.php?page=' . self::SLUG ),
			)
		);
	}

	public static function menu() {
		add_options_page( 'Status Layanan', 'Status Layanan', 'manage_options', self::SLUG, array( __CLASS__, 'page' ) );
	}

	public static function action_links( $links ) {
		array_unshift( $links, '<a href="' . esc_url( admin_url( 'options-general.php?page=' . self::SLUG ) ) . '">Pengaturan</a>' );
		return $links;
	}

	private static function back( $msg ) {
		wp_safe_redirect( admin_url( 'options-general.php?page=' . self::SLUG . '&msg=' . rawurlencode( $msg ) ) );
		exit;
	}

	public static function handle_save() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'Tidak diizinkan.' );
		}
		check_admin_referer( 'txsl_save' );
		$c = self::parse_code( isset( $_POST['code'] ) ? wp_unslash( $_POST['code'] ) : '' );
		if ( ! $c ) {
			self::back( 'badcode' );
		}
		update_option( self::CONN, $c, true );
		self::activate();
		$r = self::check();
		self::back( true === $r ? 'connected' : 'connerr' );
	}

	public static function handle_check() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'Tidak diizinkan.' );
		}
		check_admin_referer( 'txsl_check' );
		$r = self::check();
		self::back( true === $r ? 'checked' : 'connerr' );
	}

	public static function handle_disconnect() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'Tidak diizinkan.' );
		}
		check_admin_referer( 'txsl_disconnect' );
		$was = self::is_suspended();
		delete_option( self::CONN );
		delete_option( self::STATE );
		self::deactivate();
		if ( $was ) {
			self::purge_cache();
		}
		self::back( 'disconnected' );
	}

	public static function page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$c  = self::conn();
		$st = self::state();

		$labels = array(
			'active'    => array( '#1a7f37', '#e6f4ea', 'Aktif' ),
			'warning'   => array( '#9a6700', '#fff8c5', 'Segera jatuh tempo' ),
			'overdue'   => array( '#bc4c00', '#fff1e5', 'Lewat jatuh tempo (masa tenggang)' ),
			'suspended' => array( '#cf222e', '#ffebe9', 'Ditangguhkan' ),
		);
		$l = isset( $labels[ $st['status'] ] ) ? $labels[ $st['status'] ] : $labels['active'];

		$msgs = array(
			'connected'    => array( 'success', 'Terhubung ke panel dan status berhasil diambil.' ),
			'checked'      => array( 'success', 'Status diperbarui.' ),
			'connerr'      => array( 'error', 'Gagal mengambil status: ' . $st['last_error'] ),
			'badcode'      => array( 'error', 'Kode koneksi tidak valid. Pastikan disalin utuh dari panel (diawali TXSL1.).' ),
			'disconnected' => array( 'success', 'Koneksi diputus. Website tidak lagi mengikuti status dari panel.' ),
		);
		$m = isset( $_GET['msg'] ) ? sanitize_key( wp_unslash( $_GET['msg'] ) ) : '';

		echo '<div class="wrap"><h1>Status Layanan</h1>';
		if ( isset( $msgs[ $m ] ) ) {
			printf( '<div class="notice notice-%s is-dismissible"><p>%s</p></div>', esc_attr( $msgs[ $m ][0] ), esc_html( $msgs[ $m ][1] ) );
		}

		echo '<p>Plugin ini menghubungkan website dengan panel pengelola untuk status kontrak layanan. Bila tagihan perpanjangan belum diselesaikan hingga masa tenggang berakhir, pengunjung akan melihat halaman "ditangguhkan sementara". Konten dan data website tidak diubah atau dihapus, dan website kembali normal setelah pelunasan.</p>';

		if ( $c ) {
			echo '<table class="form-table" role="presentation">';
			printf(
				'<tr><th>Status</th><td><span style="display:inline-block;padding:3px 12px;border-radius:999px;font-weight:600;color:%s;background:%s">%s</span></td></tr>',
				esc_attr( $l[0] ),
				esc_attr( $l[1] ),
				esc_html( $l[2] )
			);
			if ( $st['due'] ) {
				printf( '<tr><th>Jatuh tempo</th><td>%s</td></tr>', esc_html( date_i18n( 'j F Y', strtotime( $st['due'] . ' 12:00:00' ) ) ) );
			}
			if ( $st['message'] ) {
				printf( '<tr><th>Pesan</th><td>%s</td></tr>', esc_html( $st['message'] ) );
			}
			if ( $st['contact'] ) {
				printf( '<tr><th>Kontak pengelola</th><td>%s</td></tr>', esc_html( $st['contact'] ) );
			}
			printf( '<tr><th>Cek terakhir</th><td>%s</td></tr>', $st['checked'] ? esc_html( human_time_diff( $st['checked'] ) . ' lalu' ) : 'belum pernah' );
			if ( $st['last_error'] ) {
				printf( '<tr><th>Kendala</th><td style="color:#cf222e">%s<br><span class="description">Status terakhir yang berhasil tetap dipakai.</span></td></tr>', esc_html( $st['last_error'] ) );
			}
			$next = wp_next_scheduled( self::HOOK );
			printf( '<tr><th>Cek berikutnya</th><td>%s</td></tr>', $next ? esc_html( 'sekitar ' . human_time_diff( $next ) . ' lagi' ) : '–' );
			echo '</table>';

			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="display:inline-block;margin-right:8px">';
			wp_nonce_field( 'txsl_check' );
			echo '<input type="hidden" name="action" value="txsl_check">';
			submit_button( 'Cek sekarang', 'primary', 'submit', false );
			echo '</form>';
		}

		echo '<h2>' . ( $c ? 'Ganti kode koneksi' : 'Hubungkan ke panel' ) . '</h2>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( 'txsl_save' );
		echo '<input type="hidden" name="action" value="txsl_save">';
		echo '<textarea name="code" rows="3" class="large-text code" placeholder="TXSL1.xxxxxxxx" required></textarea>';
		submit_button( $c ? 'Simpan & cek' : 'Hubungkan' );
		echo '</form>';

		if ( $c ) {
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" onsubmit="return confirm(\'Putuskan koneksi ke panel?\')">';
			wp_nonce_field( 'txsl_disconnect' );
			echo '<input type="hidden" name="action" value="txsl_disconnect">';
			submit_button( 'Putuskan koneksi', 'delete', 'submit', false );
			echo '</form>';
		}
		echo '</div>';
	}
}

register_activation_hook( __FILE__, array( 'TXSL_Client', 'activate' ) );
register_deactivation_hook( __FILE__, array( 'TXSL_Client', 'deactivate' ) );
TXSL_Client::init();
