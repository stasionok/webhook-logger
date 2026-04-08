<?php
defined( 'ABSPATH' ) || exit;

/**
 * Webhook Logger Controller.
 */
class Webhook_Logger_Controller {

	/**
	 * Log table name.
	 *
	 * @var string
	 */
	private $table_name;

	/**
	 * Initialization.
	 */
	public function __construct() {
		global $wpdb;
		$this->table_name = $wpdb->prefix . 'webhook_logs';

		add_action( 'init', array( $this, 'capture_webhook' ), 1 );
		add_action( 'admin_menu', array( $this, 'add_admin_menu' ) );
		add_action( 'admin_init', array( $this, 'register_settings' ) );
		add_action( 'admin_init', array( $this, 'handle_log_actions' ) );
	}

	/**
	 * Handle log actions (e.g., deletion).
	 */
	public function handle_log_actions() {
		$page = isset( $_GET['page'] ) ? sanitize_text_field( wp_unslash( $_GET['page'] ) ) : '';
		if ( 'webhook-logger' !== $page ) {
			return;
		}

		if ( isset( $_POST['wl_delete_all'] ) ) {
			check_admin_referer( 'wl_delete_logs_action', 'wl_delete_logs_nonce' );
			if ( current_user_can( 'manage_options' ) ) {
				global $wpdb;
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Admin-only TRUNCATE via prepare( %i ).
				$wpdb->query( $wpdb->prepare( 'TRUNCATE TABLE %i', $this->table_name ) );
				wp_safe_redirect( admin_url( 'admin.php?page=webhook-logger&tab=logs&deleted=1' ) );
				exit;
			}
		}
	}

	/**
	 * Plugin activation: create table.
	 */
	public static function activate() {
		global $wpdb;
		$table_name      = $wpdb->prefix . 'webhook_logs';
		$charset_collate = $wpdb->get_charset_collate();

		$sql = "CREATE TABLE $table_name (
			id bigint(20) NOT NULL AUTO_INCREMENT,
			time datetime DEFAULT '0000-00-00 00:00:00' NOT NULL,
			url text NOT NULL,
			method varchar(10) NOT NULL,
			headers longtext NOT NULL,
			body longtext NOT NULL,
			ip varchar(45) NOT NULL,
			PRIMARY KEY  (id)
		) $charset_collate;";

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		dbDelta( $sql );
	}

	/**
	 * Read a string from $_SERVER (unslashed).
	 *
	 * @param string $key     Key in $_SERVER.
	 * @param string $default Default if missing or not a string.
	 * @return string
	 */
	private function get_server_string( $key, $default = '' ) {
		if ( ! isset( $_SERVER[ $key ] ) ) {
			return $default;
		}
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- $key is a literal from callers; unslashed value sanitized below.
		$raw = wp_unslash( $_SERVER[ $key ] );
		if ( ! is_string( $raw ) ) {
			return $default;
		}
		return sanitize_text_field( $raw );
	}

	/**
	 * Capture webhook.
	 */
	public function capture_webhook() {
		if ( is_admin() ) {
			return;
		}

		$logged_urls = get_option( 'wl_logged_urls', array() );
		if ( empty( $logged_urls ) ) {
			return;
		}

		$request_uri = $this->get_server_string( 'REQUEST_URI', '' );
		if ( '' === $request_uri ) {
			return;
		}

		$full_current_url = home_url( $request_uri );

		$should_log = false;
		foreach ( $logged_urls as $url ) {
			if ( strpos( $full_current_url, trim( $url ) ) !== false ) {
				$should_log = true;
				break;
			}
		}

		if ( $should_log ) {
			$this->log_request( $full_current_url );
		}
	}

	/**
	 * Log request data.
	 *
	 * @param string $url Request URL.
	 */
	private function log_request( $url ) {
		global $wpdb;

		$headers = array();
		foreach ( $_SERVER as $key => $value ) {
			if ( ! is_string( $key ) || ! is_string( $value ) ) {
				continue;
			}
			// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Full server snapshot for webhook debug; values escaped when displayed in admin.
			$value = wp_unslash( $value );
			if ( strpos( $key, 'HTTP_' ) === 0 ) {
				$headers[ str_replace( 'HTTP_', '', $key ) ] = $value;
			} elseif ( in_array( $key, array( 'CONTENT_TYPE', 'CONTENT_LENGTH' ), true ) ) {
				$headers[ $key ] = $value;
			}
		}

		$body = file_get_contents( 'php://input' );
		$ip   = $this->get_ip();

		$method = strtoupper( $this->get_server_string( 'REQUEST_METHOD', 'GET' ) );
		if ( ! preg_match( '/^[A-Z]{2,10}$/', $method ) ) {
			$method = 'GET';
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Webhook log row; caching not applicable.
		$wpdb->insert(
			$this->table_name,
			array(
				'time'    => current_time( 'mysql' ),
				'url'     => $url,
				'method'  => $method,
				'headers' => wp_json_encode( $headers ),
				'body'    => $body,
				'ip'      => $ip,
			)
		);
	}

	/**
	 * Get IP address.
	 *
	 * @return string
	 */
	private function get_ip() {
		$ip = $this->get_server_string( 'REMOTE_ADDR', '' );
		$xff = $this->get_server_string( 'HTTP_X_FORWARDED_FOR', '' );
		if ( '' !== $xff ) {
			$ip = trim( explode( ',', $xff )[0] );
		} else {
			$xri = $this->get_server_string( 'HTTP_X_REAL_IP', '' );
			if ( '' !== $xri ) {
				$ip = $xri;
			}
		}
		return sanitize_text_field( $ip );
	}

	/**
	 * Register admin menu.
	 */
	public function add_admin_menu() {
		add_menu_page(
			'Webhook Logger',
			'Webhook Logger',
			'manage_options',
			'webhook-logger',
			array( $this, 'render_admin_page' ),
			'dashicons-rest-api'
		);
	}

	/**
	 * Register settings.
	 */
	public function register_settings() {
		register_setting(
			'wl_settings_group',
			'wl_logged_urls',
			array(
				'sanitize_callback' => array( $this, 'sanitize_urls' ),
				'default'           => array(),
			)
		);
	}

	/**
	 * Sanitize URL input.
	 *
	 * @param mixed $input Settings value.
	 * @return array
	 */
	public function sanitize_urls( $input ) {
		if ( is_string( $input ) ) {
			$urls = explode( "\n", $input );
		} else {
			$urls = (array) $input;
		}
		return array_filter( array_map( 'trim', $urls ) );
	}

	/**
	 * Render admin page.
	 */
	public function render_admin_page() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Tab slug is display-only; capability checked via menu.
		$active_tab = isset( $_GET['tab'] ) ? sanitize_text_field( wp_unslash( $_GET['tab'] ) ) : 'settings';
		if ( ! in_array( $active_tab, array( 'settings', 'logs' ), true ) ) {
			$active_tab = 'settings';
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Flag after POST redirect; read-only notice.
		$show_deleted_notice = isset( $_GET['deleted'] ) && '1' === sanitize_text_field( wp_unslash( $_GET['deleted'] ) );
		?>
		<div class="wrap">
			<h1>Webhook Logger</h1>
			<h2 class="nav-tab-wrapper">
				<a href="?page=webhook-logger&tab=settings" class="nav-tab <?php echo $active_tab === 'settings' ? 'nav-tab-active' : ''; ?>">Settings</a>
				<a href="?page=webhook-logger&tab=logs" class="nav-tab <?php echo $active_tab === 'logs' ? 'nav-tab-active' : ''; ?>">Logs</a>
			</h2>

			<?php if ( $show_deleted_notice ) : ?>
				<div class="updated notice is-dismissible">
					<p>Logs cleared successfully.</p>
				</div>
			<?php endif; ?>

			<?php
			if ( 'settings' === $active_tab ) {
				$this->render_settings_tab();
			} else {
				$this->render_logs_tab();
			}
			?>
		</div>
		<?php
	}

	/**
	 * Settings tab.
	 */
	private function render_settings_tab() {
		$urls      = get_option( 'wl_logged_urls', array() );
		$urls_text = implode( "\n", $urls );
		?>
		<form method="post" action="options.php">
			<?php settings_fields( 'wl_settings_group' ); ?>
			<table class="form-table">
				<tr valign="top">
					<th scope="row">URLs to log (one per line)</th>
					<td>
						<textarea name="wl_logged_urls" rows="10" cols="50" class="large-text"><?php echo esc_textarea( $urls_text ); ?></textarea>
						<p class="description">Specify part of the URL or full webhook URL. Example: <code>/wc-api/</code> or <code>my-custom-webhook</code></p>
					</td>
				</tr>
			</table>
			<?php submit_button(); ?>
		</form>
		<?php
	}

	/**
	 * Logs tab.
	 */
	private function render_logs_tab() {
		global $wpdb;

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Values sanitized; nonce checked when filters active.
		$search = isset( $_GET['s'] ) ? sanitize_text_field( wp_unslash( $_GET['s'] ) ) : '';
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$filter_url = isset( $_GET['filter_url'] ) ? sanitize_text_field( wp_unslash( $_GET['filter_url'] ) ) : '';

		$has_filter = ( '' !== $search ) || ( '' !== $filter_url );

		if ( $has_filter ) {
			check_admin_referer( 'wl_logs_filter' );
		}

		$table = $this->table_name;

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Admin log list; each query is a literal passed to $wpdb->prepare().
		if ( '' !== $search && '' !== $filter_url ) {
			$s_like = '%' . $wpdb->esc_like( $search ) . '%';
			$f_like = '%' . $wpdb->esc_like( $filter_url ) . '%';
			$logs   = $wpdb->get_results(
				$wpdb->prepare(
					'SELECT * FROM %i WHERE 1=1 AND (body LIKE %s OR headers LIKE %s OR url LIKE %s OR ip LIKE %s) AND url LIKE %s ORDER BY time DESC LIMIT 100',
					$table,
					$s_like,
					$s_like,
					$s_like,
					$s_like,
					$f_like
				)
			);
		} elseif ( '' !== $search ) {
			$s_like = '%' . $wpdb->esc_like( $search ) . '%';
			$logs   = $wpdb->get_results(
				$wpdb->prepare(
					'SELECT * FROM %i WHERE 1=1 AND (body LIKE %s OR headers LIKE %s OR url LIKE %s OR ip LIKE %s) ORDER BY time DESC LIMIT 100',
					$table,
					$s_like,
					$s_like,
					$s_like,
					$s_like
				)
			);
		} elseif ( '' !== $filter_url ) {
			$f_like = '%' . $wpdb->esc_like( $filter_url ) . '%';
			$logs   = $wpdb->get_results(
				$wpdb->prepare(
					'SELECT * FROM %i WHERE 1=1 AND url LIKE %s ORDER BY time DESC LIMIT 100',
					$table,
					$f_like
				)
			);
		} else {
			$logs = $wpdb->get_results(
				$wpdb->prepare(
					'SELECT * FROM %i WHERE 1=1 ORDER BY time DESC LIMIT 100',
					$table
				)
			);
		}
		// phpcs:enable

		$logged_urls = get_option( 'wl_logged_urls', array() );
		?>
		<div class="tablenav top">
			<div class="alignleft actions">
				<form method="get" style="display: flex; gap: 10px; align-items: center;">
					<?php wp_nonce_field( 'wl_logs_filter' ); ?>
					<input type="hidden" name="page" value="webhook-logger">
					<input type="hidden" name="tab" value="logs">

					<select name="filter_url">
						<option value="">All URLs</option>
						<?php foreach ( $logged_urls as $url ) : ?>
							<option value="<?php echo esc_attr( $url ); ?>" <?php selected( $filter_url, $url ); ?>><?php echo esc_html( $url ); ?></option>
						<?php endforeach; ?>
					</select>

					<input type="search" name="s" value="<?php echo esc_attr( $search ); ?>" placeholder="Search in body/headers...">
					<input type="submit" class="button" value="Apply">
					<?php if ( '' !== $search || '' !== $filter_url ) : ?>
						<a href="?page=webhook-logger&tab=logs" class="button">Reset</a>
					<?php endif; ?>
					<button type="button" class="button wl-refresh-btn" onclick="location.reload();">
						<span class="dashicons dashicons-update" style="vertical-align: middle; margin-top: -3px;"></span> Refresh
					</button>
				</form>
			</div>
			<div class="alignright">
				<form method="post" onsubmit="return confirm('Are you sure you want to delete ALL logs?');">
					<?php wp_nonce_field( 'wl_delete_logs_action', 'wl_delete_logs_nonce' ); ?>
					<input type="submit" name="wl_delete_all" class="button button-link-delete" value="Clear all logs">
				</form>
			</div>
			<div class="clear"></div>
		</div>

		<table class="wp-list-table widefat fixed striped">
			<thead>
				<tr>
					<th style="width: 150px;">Date</th>
					<th style="width: 80px;">Method</th>
					<th>URL</th>
					<th style="width: 120px;">IP</th>
					<th>Data</th>
				</tr>
			</thead>
			<tbody>
				<?php if ( $logs ) : ?>
					<?php foreach ( $logs as $log ) : ?>
						<?php
						$headers_decoded = json_decode( $log->headers, true );
						$headers_text    = is_array( $headers_decoded )
							? wp_json_encode( $headers_decoded, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE )
							: '';
						?>
						<tr>
							<td><?php echo esc_html( $log->time ); ?></td>
							<td><strong><?php echo esc_html( $log->method ); ?></strong></td>
							<td style="word-break: break-all;"><?php echo esc_html( $log->url ); ?></td>
							<td><?php echo esc_html( $log->ip ); ?></td>
							<td>
								<details>
									<summary>Show details</summary>
									<div style="background: #f9f9f9; padding: 10px; border: 1px solid #ddd; margin-top: 5px;">
										<strong>Headers:</strong>
										<pre style="white-space: pre-wrap; font-size: 11px;"><?php echo esc_html( $headers_text ); ?></pre>
										<strong>Body:</strong>
										<pre style="white-space: pre-wrap; font-size: 11px;"><?php echo esc_html( $log->body ); ?></pre>
									</div>
								</details>
							</td>
						</tr>
					<?php endforeach; ?>
				<?php else : ?>
					<tr>
						<td colspan="5">Logs not found.</td>
					</tr>
				<?php endif; ?>
			</tbody>
		</table>
		<?php
	}
}
