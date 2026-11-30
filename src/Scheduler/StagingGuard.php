<?php
/**
 * Staging & Clone Site Guard (prevents double-charging real customers on staging sites).
 *
 * Stores a normalized hash of the live site URL. If the WordPress URL changes
 * (e.g., cloned to staging/localhost), automatic gateway charges pause safely
 * until an administrator explicitly acknowledges the domain move or switches modes.
 *
 * @package VeloX\Subscriptions\Scheduler
 */

namespace VeloX\Subscriptions\Scheduler;

defined( 'ABSPATH' ) || exit;

/**
 * StagingGuard class.
 */
class StagingGuard {

	protected const OPTION_LIVE_HASH = 'velox_sub_live_url_hash';
	protected const OPTION_OVERRIDE  = 'velox_sub_staging_override';

	/**
	 * Register staging detection hooks and admin notice.
	 */
	public function init(): void {
		add_action( 'admin_init', array( $this, 'ensure_fingerprint_initialized' ) );
		add_action( 'admin_notices', array( $this, 'render_staging_notice' ) );
		add_action( 'admin_init', array( $this, 'handle_staging_actions' ) );
	}

	/**
	 * Compute normalized hash of current site URL (scheme-agnostic host + path).
	 *
	 * @return string
	 */
	public static function current_url_hash(): string {
		$url   = function_exists( 'get_site_url' ) ? get_site_url() : '';
		$parts = wp_parse_url( $url );
		$host  = strtolower( (string) ( $parts['host'] ?? '' ) );
		$path  = untrailingslashit( (string) ( $parts['path'] ?? '' ) );
		return hash( 'sha256', $host . $path );
	}

	/**
	 * Initialize stored live fingerprint on first admin visit if empty.
	 */
	public function ensure_fingerprint_initialized(): void {
		if ( '' === (string) get_option( self::OPTION_LIVE_HASH, '' ) ) {
			update_option( self::OPTION_LIVE_HASH, self::current_url_hash(), false );
		}
	}

	/**
	 * Determine whether automatic renewal billing is currently suppressed for safety.
	 *
	 * @return bool
	 */
	public static function is_staging_active(): bool {
		if ( defined( 'VELOX_SUB_STAGING_MODE' ) && VELOX_SUB_STAGING_MODE ) {
			return true;
		}
		if ( '1' === (string) get_option( self::OPTION_OVERRIDE, '' ) ) {
			return false;
		}
		$stored = (string) get_option( self::OPTION_LIVE_HASH, '' );
		if ( '' === $stored ) {
			return false;
		}
		return ! hash_equals( $stored, self::current_url_hash() );
	}

	/**
	 * Display prominent dismissible warning if staging mismatch is detected.
	 */
	public function render_staging_notice(): void {
		if ( ! current_user_can( 'manage_woocommerce' ) || ! self::is_staging_active() ) {
			return;
		}

		$promote_url = wp_nonce_url(
			admin_url( 'admin.php?page=velox-subscriptions&velox_sub_staging_op=promote_live' ),
			'velox_sub_staging_op'
		);
		?>
		<div class="notice notice-warning">
			<p>
				<strong><?php esc_html_e( 'VeloX Subscriptions — Staging Mode Active:', 'velox-subscriptions-for-woocommerce' ); ?></strong>
				<?php esc_html_e( 'Site URL changed since activation. Automatic recurring payment charges are paused to prevent double-charging live customers.', 'velox-subscriptions-for-woocommerce' ); ?>
				<a href="<?php echo esc_url( $promote_url ); ?>" class="button button-small" style="margin-left:8px;">
					<?php esc_html_e( 'This is my new live domain — Enable Billing', 'velox-subscriptions-for-woocommerce' ); ?>
				</a>
			</p>
		</div>
		<?php
	}

	/**
	 * Handle admin acknowledgement of live domain migration.
	 */
	public function handle_staging_actions(): void {
		if ( ! isset( $_GET['velox_sub_staging_op'] ) ) {
			return;
		}
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}
		check_admin_referer( 'velox_sub_staging_op' );

		$op = sanitize_key( wp_unslash( $_GET['velox_sub_staging_op'] ) );
		if ( 'promote_live' === $op ) {
			update_option( self::OPTION_LIVE_HASH, self::current_url_hash(), false );
			delete_option( self::OPTION_OVERRIDE );
			wp_safe_redirect( admin_url( 'admin.php?page=velox-subscriptions&tab=health&velox_notice=updated' ) );
			exit;
		}
	}
}
