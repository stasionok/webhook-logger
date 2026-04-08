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
		if ( ! isset( $_GET['page'] ) || 'webhook-logger' !== $_GET['page'] ) {
			return;
		}

		if ( isset( $_POST['wl_delete_all'] ) ) {
			check_admin_referer( 'wl_delete_logs_action', 'wl_delete_logs_nonce' );
			if ( current_user_can( 'manage_options' ) ) {
				global $wpdb;
				$wpdb->query( "TRUNCATE TABLE $this->table_name" );
				wp_redirect( admin_url( 'admin.php?page=webhook-logger&tab=logs&deleted=1' ) );
				exit;
			}
		}
	}

	/**
	 * Plugin activation: create table.
	 */
	public static function activate() {
		global $wpdb;
		$table_name = $wpdb->prefix . 'webhook_logs';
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

		$full_current_url = home_url( $_SERVER['REQUEST_URI'] );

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
			if ( strpos( $key, 'HTTP_' ) === 0 ) {
				$headers[ str_replace( 'HTTP_', '', $key ) ] = $value;
			} elseif ( in_array( $key, array( 'CONTENT_TYPE', 'CONTENT_LENGTH' ), true ) ) {
				$headers[ $key ] = $value;
			}
		}

		$body = file_get_contents( 'php://input' );
		$ip   = $this->get_ip();

		$wpdb->insert(
			$this->table_name,
			array(
				'time'    => current_time( 'mysql' ),
				'url'     => $url,
				'method'  => $_SERVER['REQUEST_METHOD'],
				'headers' => wp_json_encode( $headers ),
				'body'    => $body,
				'ip'      => $ip,
			)
		);
	}

	/**
	 * Get IP address.
	 */
	private function get_ip() {
		$ip = $_SERVER['REMOTE_ADDR'];
		if ( ! empty( $_SERVER['HTTP_X_FORWARDED_FOR'] ) ) {
			$ip = explode( ',', $_SERVER['HTTP_X_FORWARDED_FOR'] )[0];
		} elseif ( ! empty( $_SERVER['HTTP_X_REAL_IP'] ) ) {
			$ip = $_SERVER['HTTP_X_REAL_IP'];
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
		register_setting( 'wl_settings_group', 'wl_logged_urls', array(
			'sanitize_callback' => array( $this, 'sanitize_urls' ),
			'default'           => array(),
		) );
	}

	/**
	 * Sanitize URL input.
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
		$active_tab = isset( $_GET['tab'] ) ? sanitize_text_field( $_GET['tab'] ) : 'settings';
		?>
		<div class="wrap">
			<h1>Webhook Logger</h1>
			<h2 class="nav-tab-wrapper">
				<a href="?page=webhook-logger&tab=settings" class="nav-tab <?php echo $active_tab === 'settings' ? 'nav-tab-active' : ''; ?>">Settings</a>
				<a href="?page=webhook-logger&tab=logs" class="nav-tab <?php echo $active_tab === 'logs' ? 'nav-tab-active' : ''; ?>">Logs</a>
			</h2>

			<?php if ( isset( $_GET['deleted'] ) ) : ?>
				<div class="updated notice is-dismissible">
					<p>Logs cleared successfully.</p>
				</div>
			<?php endif; ?>

			<?php
			if ( $active_tab === 'settings' ) {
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
		$urls = get_option( 'wl_logged_urls', array() );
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

		$search = isset( $_GET['s'] ) ? sanitize_text_field( $_GET['s'] ) : '';
		$filter_url = isset( $_GET['filter_url'] ) ? sanitize_text_field( $_GET['filter_url'] ) : '';

		$query = "SELECT * FROM $this->table_name WHERE 1=1";
		$params = array();

		if ( ! empty( $search ) ) {
			$query .= " AND (body LIKE %s OR headers LIKE %s OR url LIKE %s OR ip LIKE %s)";
			$s_param = '%' . $wpdb->esc_like( $search ) . '%';
			$params[] = $s_param;
			$params[] = $s_param;
			$params[] = $s_param;
			$params[] = $s_param;
		}

		if ( ! empty( $filter_url ) ) {
			$query .= " AND url LIKE %s";
			$params[] = '%' . $wpdb->esc_like( $filter_url ) . '%';
		}

		$query .= " ORDER BY time DESC LIMIT 100";

		if ( ! empty( $params ) ) {
			$logs = $wpdb->get_results( $wpdb->prepare( $query, $params ) );
		} else {
			$logs = $wpdb->get_results( $query );
		}

		$logged_urls = get_option( 'wl_logged_urls', array() );
		?>
		<div class="tablenav top">
			<div class="alignleft actions">
				<form method="get" style="display: flex; gap: 10px; align-items: center;">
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
					<?php if ( ! empty( $search ) || ! empty( $filter_url ) ) : ?>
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
										<pre style="white-space: pre-wrap; font-size: 11px;"><?php echo esc_html( print_r( json_decode( $log->headers, true ), true ) ); ?></pre>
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
