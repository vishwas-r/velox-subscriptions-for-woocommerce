<?php
/**
 * WordPress Admin dashboard for VeloX - Subscriptions for WooCommerce.
 *
 * Provides Subscriptions table, detail + timeline view, Dry-Run Renewal Simulator,
 * Health Monitor, Importer, and Settings. Exposes clean hooks for Pro tabs.
 *
 * @package VeloX\Subscriptions\Admin
 */

namespace VeloX\Subscriptions\Admin;

use VeloX\Subscriptions\Data\SubscriptionRepository;
use VeloX\Subscriptions\Domain\BillingSchedule;
use VeloX\Subscriptions\Domain\Money;
use VeloX\Subscriptions\Domain\Subscription;
use VeloX\Subscriptions\Domain\SubscriptionStatus;
use VeloX\Subscriptions\Products\ProductTypeRegistrar;
use VeloX\Subscriptions\Scheduler\ActionSchedulerRunner;
use VeloX\Subscriptions\Scheduler\HealthMonitor;
use VeloX\Subscriptions\Scheduler\RenewalProcessor;
use VeloX\Subscriptions\Scheduler\StagingGuard;

defined( 'ABSPATH' ) || exit;

/**
 * AdminMenu class.
 */
class AdminMenu {

	public const MENU_SLUG = 'velox-subscriptions';

	protected SubscriptionRepository $repository;
	protected RenewalProcessor $processor;
	protected ActionSchedulerRunner $scheduler;
	protected HealthMonitor $health_monitor;
	protected MigrationImporter $importer;

	/**
	 * Constructor.
	 *
	 * @param SubscriptionRepository $repository     Repository.
	 * @param RenewalProcessor       $processor      Renewal processor.
	 * @param ActionSchedulerRunner  $scheduler      Scheduler.
	 * @param HealthMonitor          $health_monitor Health monitor.
	 * @param MigrationImporter      $importer       Importer.
	 */
	public function __construct(
		SubscriptionRepository $repository,
		RenewalProcessor $processor,
		ActionSchedulerRunner $scheduler,
		HealthMonitor $health_monitor,
		MigrationImporter $importer
	) {
		$this->repository     = $repository;
		$this->processor      = $processor;
		$this->scheduler      = $scheduler;
		$this->health_monitor = $health_monitor;
		$this->importer       = $importer;
	}

	/**
	 * Register admin menus, asset loading, and form action handlers.
	 */
	public function init(): void {
		add_action( 'admin_menu', array( $this, 'register_menu' ) );
		add_action( 'admin_init', array( $this, 'handle_admin_actions' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_assets' ) );
		add_filter( 'plugin_action_links_' . VELOX_SUB_PLUGIN_BASENAME, array( $this, 'add_plugin_action_links' ) );
	}

	/**
	 * Add submenu under WooCommerce.
	 */
	public function register_menu(): void {
		add_submenu_page(
			'woocommerce',
			__( 'VeloX Subscriptions', 'velox-subscriptions-for-woocommerce' ),
			__( 'VeloX Subscriptions', 'velox-subscriptions-for-woocommerce' ),
			'manage_woocommerce',
			self::MENU_SLUG,
			array( $this, 'render_page' )
		);
	}

	/**
	 * Enqueue admin stylesheet only on VeloX pages.
	 *
	 * @param string $hook_suffix Current admin screen hook.
	 */
	public function enqueue_assets( string $hook_suffix ): void {
		if ( false === strpos( $hook_suffix, self::MENU_SLUG ) && 'post.php' !== $hook_suffix && 'post-new.php' !== $hook_suffix ) {
			return;
		}
		$css_path = VELOX_SUB_PLUGIN_DIR . 'assets/css/admin.css';
		$css_ver  = file_exists( $css_path ) ? (string) filemtime( $css_path ) : VELOX_SUB_VERSION;
		wp_enqueue_style(
			'velox-sub-admin',
			VELOX_SUB_PLUGIN_URL . 'assets/css/admin.css',
			array(),
			$css_ver
		);
		wp_enqueue_script(
			'velox-sub-admin',
			VELOX_SUB_PLUGIN_URL . 'assets/js/admin.js',
			array( 'jquery' ),
			VELOX_SUB_VERSION,
			true
		);
	}

	/**
	 * Add shortcut links on the Plugins directory screen.
	 *
	 * @param string[] $links Existing links.
	 * @return string[]
	 */
	public function add_plugin_action_links( array $links ): array {
		$url   = admin_url( 'admin.php?page=' . self::MENU_SLUG );
		$first = '<a href="' . esc_url( $url ) . '">' . esc_html__( 'Subscriptions', 'velox-subscriptions-for-woocommerce' ) . '</a>';
		array_unshift( $links, $first );
		return $links;
	}

	/**
	 * Process state-changing admin POST actions safely.
	 */
	public function handle_admin_actions(): void {
		if ( ! isset( $_POST['velox_sub_admin_action'] ) ) {
			return;
		}
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'Unauthorized.', 'velox-subscriptions-for-woocommerce' ) );
		}

		check_admin_referer( 'velox_sub_admin_action', '_velox_sub_admin_nonce' );
		$action = sanitize_key( wp_unslash( $_POST['velox_sub_admin_action'] ) );

		if ( 'save_settings' === $action ) {
			$settings = array(
				'allow_manual_renewals'    => ! empty( $_POST['allow_manual_renewals'] ) ? 1 : 0,
				'customer_can_pause'       => ! empty( $_POST['customer_can_pause'] ) ? 1 : 0,
				'customer_can_cancel'      => ! empty( $_POST['customer_can_cancel'] ) ? 1 : 0,
				'max_pauses'               => isset( $_POST['max_pauses'] ) ? absint( wp_unslash( $_POST['max_pauses'] ) ) : 0,
				'max_pause_days'           => isset( $_POST['max_pause_days'] ) ? absint( wp_unslash( $_POST['max_pause_days'] ) ) : 0,
				'reduce_renewal_stock'     => ! empty( $_POST['reduce_renewal_stock'] ) ? 1 : 0,
				'add_to_cart_label'        => isset( $_POST['add_to_cart_label'] ) ? sanitize_text_field( wp_unslash( $_POST['add_to_cart_label'] ) ) : '',
				'auto_repair_overdue'      => ! empty( $_POST['auto_repair_overdue'] ) ? 1 : 0,
				'delete_data_on_uninstall' => ! empty( $_POST['delete_data_on_uninstall'] ) ? 1 : 0,
			);
			update_option( 'velox_sub_settings', $settings );
			wp_safe_redirect( admin_url( 'admin.php?page=' . self::MENU_SLUG . '&tab=settings&velox_notice=saved' ) );
			exit;
		}

		if ( 'edit_subscription' === $action && isset( $_POST['sub_id'] ) ) {
			$sub_id = absint( wp_unslash( $_POST['sub_id'] ) );
			$sub    = $this->repository->find( $sub_id );
			if ( $sub instanceof Subscription ) {
				$new_status = isset( $_POST['status'] ) ? sanitize_key( wp_unslash( $_POST['status'] ) ) : $sub->status;
				if ( SubscriptionStatus::is_valid( $new_status ) ) {
					$sub->status = $new_status;
				}
				if ( isset( $_POST['billing_interval'] ) ) {
					$sub->billing_interval = max( 1, absint( wp_unslash( $_POST['billing_interval'] ) ) );
				}
				if ( isset( $_POST['billing_period'] ) ) {
					$sub->billing_period = BillingSchedule::normalize_period( sanitize_key( wp_unslash( $_POST['billing_period'] ) ) );
				}
				if ( isset( $_POST['total_major'] ) ) {
					$sub->total_minor    = Money::from_major( sanitize_text_field( wp_unslash( $_POST['total_major'] ) ), $sub->currency )->get_minor();
					$sub->subtotal_minor = $sub->total_minor;
				}
				if ( isset( $_POST['next_payment_gmt'] ) ) {
					$raw_next              = sanitize_text_field( wp_unslash( $_POST['next_payment_gmt'] ) );
					$sub->next_payment_gmt = '' !== $raw_next ? $raw_next : null;
				}
				if ( isset( $_POST['end_gmt'] ) ) {
					$raw_end      = sanitize_text_field( wp_unslash( $_POST['end_gmt'] ) );
					$sub->end_gmt = '' !== $raw_end ? $raw_end : null;
				}
				$sub->is_manual = ! empty( $_POST['is_manual'] );

				$this->repository->update( $sub );
				$this->scheduler->schedule_subscription_events( $sub );
				$this->repository->log_event( $sub->id, 'edited', __( 'Subscription schedule/details updated by admin.', 'velox-subscriptions-for-woocommerce' ), 'admin' );
			}
			wp_safe_redirect( admin_url( 'admin.php?page=' . self::MENU_SLUG . '&view_sub=' . $sub_id . '&velox_notice=updated' ) );
			exit;
		}

		if ( 'subscription_op' === $action && isset( $_POST['sub_id'], $_POST['op'] ) ) {
			$sub_id = absint( wp_unslash( $_POST['sub_id'] ) );
			$op     = sanitize_key( wp_unslash( $_POST['op'] ) );
			$sub    = $this->repository->find( $sub_id );

			if ( $sub instanceof Subscription ) {
				if ( 'pause' === $op && SubscriptionStatus::can_pause( $sub->status ) ) {
					$sub->status     = SubscriptionStatus::PAUSED;
					$sub->paused_gmt = gmdate( 'Y-m-d H:i:s' );
					$this->repository->update( $sub );
					$this->scheduler->clear_subscription_events( $sub->id );
					$this->repository->log_event( $sub->id, 'paused', __( 'Paused by store admin.', 'velox-subscriptions-for-woocommerce' ), 'admin' );
				} elseif ( 'resume' === $op && SubscriptionStatus::can_resume( $sub->status ) ) {
					$sub->status           = SubscriptionStatus::ACTIVE;
					$sub->paused_gmt       = null;
					$sub->next_payment_gmt = $sub->get_schedule()->calculate_next_payment_gmt( gmdate( 'Y-m-d H:i:s' ) );
					$this->repository->update( $sub );
					$this->scheduler->schedule_subscription_events( $sub );
					$this->repository->log_event( $sub->id, 'resumed', __( 'Resumed by store admin.', 'velox-subscriptions-for-woocommerce' ), 'admin' );
				} elseif ( 'cancel' === $op && SubscriptionStatus::can_cancel( $sub->status ) ) {
					$sub->status           = SubscriptionStatus::CANCELLED;
					$sub->cancelled_gmt    = gmdate( 'Y-m-d H:i:s' );
					$sub->next_payment_gmt = null;
					$this->repository->update( $sub );
					$this->scheduler->clear_subscription_events( $sub->id );
					$this->repository->log_event( $sub->id, 'cancelled', __( 'Cancelled by store admin.', 'velox-subscriptions-for-woocommerce' ), 'admin' );
				} elseif ( 'trigger_renewal' === $op ) {
					$this->processor->process_renewal( $sub->id );
				}
			}

			wp_safe_redirect( admin_url( 'admin.php?page=' . self::MENU_SLUG . '&view_sub=' . $sub_id . '&velox_notice=updated' ) );
			exit;
		}

		if ( 'run_import_yith' === $action ) {
			$res = $this->importer->import_from_yith( 100 );
			wp_safe_redirect(
				admin_url(
					'admin.php?page=' . self::MENU_SLUG . '&tab=tools&imported=' . absint( $res['imported'] ) . '&skipped=' . absint( $res['skipped'] )
				)
			);
			exit;
		}

		if ( 'convert_legacy_products' === $action ) {
			$count = $this->importer->convert_legacy_subscription_products( 100 );
			wp_safe_redirect( admin_url( 'admin.php?page=' . self::MENU_SLUG . '&tab=tools&converted=' . absint( $count ) ) );
			exit;
		}
	}

	/**
	 * Render top-level admin page router.
	 */
	public function render_page(): void {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only admin tab navigation.
		$view_sub_id = isset( $_GET['view_sub'] ) ? absint( wp_unslash( $_GET['view_sub'] ) ) : 0;
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only admin tab navigation.
		$tab = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'subscriptions';

		$tabs = array(
			'subscriptions' => __( 'Subscriptions', 'velox-subscriptions-for-woocommerce' ),
			'health'        => __( 'Health & Simulator', 'velox-subscriptions-for-woocommerce' ),
			'tools'         => __( 'Migration Tools', 'velox-subscriptions-for-woocommerce' ),
			'settings'      => __( 'Settings', 'velox-subscriptions-for-woocommerce' ),
		);

		/**
		 * Allow Pro add-on to inject additional admin tabs (e.g. Analytics, Smart Dunning, WCS Migrator).
		 *
		 * @param array<string, string> $tabs Tab map.
		 */
		$tabs = (array) apply_filters( 'velox_sub_admin_tabs', $tabs );
		$logo_url   = (string) apply_filters( 'velox_sub_admin_logo_url', VELOX_SUB_PLUGIN_URL . 'assets/images/logo.png' );
		$is_pro     = (bool) apply_filters( 'velox_sub_is_pro_active', false );
		$is_staging = StagingGuard::is_staging_active();
		$tab_icons  = array(
			'subscriptions'  => 'dashicons-list-view',
			'health'         => 'dashicons-heart',
			'tools'          => 'dashicons-migrate',
			'settings'       => 'dashicons-admin-settings',
			'fulfillment'    => 'dashicons-car',
			'analytics'      => 'dashicons-chart-area',
			'manual_builder' => 'dashicons-plus-alt2',
			'pro_settings'   => 'dashicons-admin-tools',
		);
		?>
		<div class="wrap velox-sub-admin-wrap">
			<div class="velox-sub-header">
				<div class="velox-sub-header-left">
					<img src="<?php echo esc_url( $logo_url ); ?>" alt="<?php esc_attr_e( 'VeloX Subscriptions', 'velox-subscriptions-for-woocommerce' ); ?>" class="velox-sub-header-logo" width="48" height="48" />
					<div class="velox-sub-header-title-wrap">
						<h1>
							<?php esc_html_e( 'VeloX Subscriptions', 'velox-subscriptions-for-woocommerce' ); ?>
							<span class="velox-sub-version-pill">v<?php echo esc_html( VELOX_SUB_VERSION ); ?></span>
							<?php if ( $is_pro ) : ?>
								<span class="velox-sub-version-pill velox-sub-pro-badge"><?php esc_html_e( 'PRO', 'velox-subscriptions-for-woocommerce' ); ?></span>
							<?php else : ?>
								<span class="velox-sub-version-pill"><?php esc_html_e( 'Free Core', 'velox-subscriptions-for-woocommerce' ); ?></span>
							<?php endif; ?>
						</h1>
						<p class="velox-sub-header-subtitle">
							<?php esc_html_e( 'Recurring billing engine, customer lifecycle management, Action Scheduler renewals & HPOS analytics.', 'velox-subscriptions-for-woocommerce' ); ?>
						</p>
					</div>
				</div>
				<div class="velox-sub-header-actions">
					<span class="velox-sub-env-pill<?php echo $is_staging ? ' is-staging' : ''; ?>">
						<span class="velox-sub-env-dot"></span>
						<?php echo $is_staging ? esc_html__( 'Staging Guard Active', 'velox-subscriptions-for-woocommerce' ) : esc_html__( 'Live Billing Engine', 'velox-subscriptions-for-woocommerce' ); ?>
					</span>
					<?php if ( $is_pro ) : ?>
						<a class="velox-sub-btn velox-sub-btn-primary" href="<?php echo esc_url( admin_url( 'admin.php?page=' . self::MENU_SLUG . '&tab=manual_builder' ) ); ?>">
							<span class="dashicons dashicons-plus-alt2" aria-hidden="true"></span>
							<span><?php esc_html_e( 'Create Subscription', 'velox-subscriptions-for-woocommerce' ); ?></span>
						</a>
					<?php else : ?>
						<a class="velox-sub-pro-pill" href="https://veloxsoft.net/products/subscriptions/" target="_blank" rel="noopener noreferrer">
							<span><?php esc_html_e( 'Upgrade to Pro', 'velox-subscriptions-for-woocommerce' ); ?></span>
						</a>
					<?php endif; ?>
				</div>
			</div>

			<nav class="velox-sub-nav" aria-label="<?php esc_attr_e( 'VeloX Subscriptions navigation', 'velox-subscriptions-for-woocommerce' ); ?>">
				<?php foreach ( $tabs as $slug => $label ) : ?>
					<?php
					$url        = admin_url( 'admin.php?page=' . self::MENU_SLUG . '&tab=' . $slug );
					$active     = ( 0 === $view_sub_id && $tab === $slug ) ? ' is-active' : '';
					$icon_class = $tab_icons[ $slug ] ?? 'dashicons-admin-generic';
					?>
					<a href="<?php echo esc_url( $url ); ?>" class="velox-sub-nav-link<?php echo esc_attr( $active ); ?>">
						<span class="dashicons <?php echo esc_attr( $icon_class ); ?>" aria-hidden="true"></span>
						<span><?php echo esc_html( $label ); ?></span>
					</a>
				<?php endforeach; ?>
			</nav>

			<div class="velox-sub-tab-content">
				<?php $this->render_admin_notices(); ?>
				<?php
				if ( $view_sub_id > 0 ) {
					$this->render_subscription_detail( $view_sub_id );
				} elseif ( 'health' === $tab ) {
					$this->render_health_and_simulator();
				} elseif ( 'tools' === $tab ) {
					$this->render_tools_tab();
				} elseif ( 'settings' === $tab ) {
					$this->render_settings_tab();
				} elseif ( 'subscriptions' === $tab ) {
					$this->render_subscriptions_list();
				} else {
					do_action( 'velox_sub_admin_render_tab_' . $tab );
				}
				?>
			</div>
		</div>
		<?php
	}

	/**
	 * Display admin confirmation banners from sanitized query flags.
	 */
	protected function render_admin_notices(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Read-only status notice banner.
		if ( isset( $_GET['velox_notice'] ) ) {
			$notice = sanitize_key( wp_unslash( $_GET['velox_notice'] ) );
			if ( 'saved' === $notice ) {
				echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__( 'Settings saved.', 'velox-subscriptions-for-woocommerce' ) . '</p></div>';
			} elseif ( 'updated' === $notice ) {
				echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__( 'Subscription updated.', 'velox-subscriptions-for-woocommerce' ) . '</p></div>';
			}
		}
		if ( isset( $_GET['imported'], $_GET['skipped'] ) ) {
			echo '<div class="notice notice-success is-dismissible"><p>' . esc_html(
				sprintf(
					/* translators: 1: imported count, 2: skipped count */
					__( 'Import finished: %1$d imported, %2$d skipped.', 'velox-subscriptions-for-woocommerce' ),
					absint( wp_unslash( $_GET['imported'] ) ),
					absint( wp_unslash( $_GET['skipped'] ) )
				)
			) . '</p></div>';
		}
		if ( isset( $_GET['converted'] ) ) {
			echo '<div class="notice notice-success is-dismissible"><p>' . esc_html(
				sprintf(
					/* translators: %d: converted products count */
					__( 'Converted %d legacy subscription products.', 'velox-subscriptions-for-woocommerce' ),
					absint( wp_unslash( $_GET['converted'] ) )
				)
			) . '</p></div>';
		}
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		/**
		 * Allow Pro add-on to print confirmation notices cleanly inside the admin header.
		 */
		do_action( 'velox_sub_admin_notices' );
	}

	/**
	 * Render summary cards and subscriptions list table.
	 */
	protected function render_subscriptions_list(): void {
		$metrics = $this->repository->get_summary_metrics();
		$counts  = $metrics['counts'] ?? array();
		$curr    = get_woocommerce_currency();
		$is_pro  = (bool) apply_filters( 'velox_sub_is_pro_active', false );

		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Read-only filter/search params.
		$status = isset( $_GET['status'] ) ? sanitize_key( wp_unslash( $_GET['status'] ) ) : '';
		$search = isset( $_GET['s'] ) ? sanitize_text_field( wp_unslash( $_GET['s'] ) ) : '';
		$paged  = isset( $_GET['paged'] ) ? max( 1, absint( wp_unslash( $_GET['paged'] ) ) ) : 1;
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		$limit  = 20;
		$result = $this->repository->query(
			array(
				'status' => $status,
				'search' => $search,
				'limit'  => $limit,
				'offset' => ( $paged - 1 ) * $limit,
			)
		);
		$total_pages = max( 1, (int) ceil( (int) $result['total'] / $limit ) );
		?>
		<div class="velox-sub-kpi-grid">
			<div class="velox-sub-kpi-card is-emerald">
				<div class="velox-sub-kpi-meta">
					<span class="velox-sub-kpi-label"><?php esc_html_e( 'Active', 'velox-subscriptions-for-woocommerce' ); ?></span>
					<strong class="velox-sub-kpi-value"><?php echo absint( $counts[ SubscriptionStatus::ACTIVE ] ?? 0 ); ?></strong>
				</div>
				<span class="velox-sub-kpi-icon" aria-hidden="true"><span class="dashicons dashicons-yes-alt"></span></span>
			</div>
			<div class="velox-sub-kpi-card is-cobalt">
				<div class="velox-sub-kpi-meta">
					<span class="velox-sub-kpi-label"><?php esc_html_e( 'Trialing', 'velox-subscriptions-for-woocommerce' ); ?></span>
					<strong class="velox-sub-kpi-value"><?php echo absint( $counts[ SubscriptionStatus::TRIAL ] ?? 0 ); ?></strong>
				</div>
				<span class="velox-sub-kpi-icon" aria-hidden="true"><span class="dashicons dashicons-clock"></span></span>
			</div>
			<div class="velox-sub-kpi-card is-amber">
				<div class="velox-sub-kpi-meta">
					<span class="velox-sub-kpi-label"><?php esc_html_e( 'On Hold / Paused', 'velox-subscriptions-for-woocommerce' ); ?></span>
					<strong class="velox-sub-kpi-value"><?php echo absint( ( $counts[ SubscriptionStatus::ON_HOLD ] ?? 0 ) + ( $counts[ SubscriptionStatus::PAUSED ] ?? 0 ) ); ?></strong>
				</div>
				<span class="velox-sub-kpi-icon" aria-hidden="true"><span class="dashicons dashicons-controls-pause"></span></span>
			</div>
			<div class="velox-sub-kpi-card is-navy">
				<div class="velox-sub-kpi-meta">
					<span class="velox-sub-kpi-label"><?php esc_html_e( 'Est. MRR', 'velox-subscriptions-for-woocommerce' ); ?></span>
					<strong class="velox-sub-kpi-value"><?php echo wp_kses_post( Money::from_minor( (int) ( $metrics['mrr_minor'] ?? 0 ), $curr )->format() ); ?></strong>
				</div>
				<span class="velox-sub-kpi-icon" aria-hidden="true"><span class="dashicons dashicons-chart-line"></span></span>
			</div>
		</div>

		<div class="velox-sub-card">
			<div class="velox-sub-card-header">
				<div>
					<h2>
						<?php esc_html_e( 'Subscriptions Directory', 'velox-subscriptions-for-woocommerce' ); ?>
						<span class="velox-sub-count-pill"><?php echo absint( $result['total'] ); ?></span>
					</h2>
					<p class="velox-sub-card-sub"><?php esc_html_e( 'Search, inspect billing schedules, or manage renewal lifecycles.', 'velox-subscriptions-for-woocommerce' ); ?></p>
				</div>
				<form method="get" class="velox-sub-filter-bar">
					<input type="hidden" name="page" value="<?php echo esc_attr( self::MENU_SLUG ); ?>" />
					<select name="status" aria-label="<?php esc_attr_e( 'Filter by status', 'velox-subscriptions-for-woocommerce' ); ?>">
						<option value=""><?php esc_html_e( 'All statuses', 'velox-subscriptions-for-woocommerce' ); ?></option>
						<?php foreach ( SubscriptionStatus::ALL as $st ) : ?>
							<option value="<?php echo esc_attr( $st ); ?>" <?php selected( $status, $st ); ?>>
								<?php echo esc_html( SubscriptionStatus::label( $st ) ); ?>
							</option>
						<?php endforeach; ?>
					</select>
					<input type="search" class="velox-sub-search-input" name="s" value="<?php echo esc_attr( $search ); ?>" placeholder="<?php esc_attr_e( 'Search ID, order ID, gateway...', 'velox-subscriptions-for-woocommerce' ); ?>" />
					<button type="submit" class="button button-primary"><?php esc_html_e( 'Filter', 'velox-subscriptions-for-woocommerce' ); ?></button>
					<?php if ( '' !== $status || '' !== $search ) : ?>
						<a class="velox-sub-btn velox-sub-btn-outline" href="<?php echo esc_url( admin_url( 'admin.php?page=' . self::MENU_SLUG ) ); ?>">
							<?php esc_html_e( 'Reset', 'velox-subscriptions-for-woocommerce' ); ?>
						</a>
					<?php endif; ?>
				</form>
			</div>

			<div class="velox-sub-table-wrap">
				<table class="velox-sub-table">
					<thead>
						<tr>
							<th><?php esc_html_e( 'ID', 'velox-subscriptions-for-woocommerce' ); ?></th>
							<th><?php esc_html_e( 'Status', 'velox-subscriptions-for-woocommerce' ); ?></th>
							<th><?php esc_html_e( 'Items', 'velox-subscriptions-for-woocommerce' ); ?></th>
							<th><?php esc_html_e( 'Recurring Total', 'velox-subscriptions-for-woocommerce' ); ?></th>
							<th><?php esc_html_e( 'Next Billing (Local)', 'velox-subscriptions-for-woocommerce' ); ?></th>
							<th><?php esc_html_e( 'Gateway', 'velox-subscriptions-for-woocommerce' ); ?></th>
						</tr>
					</thead>
					<tbody>
						<?php if ( empty( $result['items'] ) ) : ?>
							<tr>
								<td colspan="6">
									<div class="velox-sub-empty-state">
										<span class="velox-sub-empty-icon" aria-hidden="true"><span class="dashicons dashicons-update-alt"></span></span>
										<h3><?php esc_html_e( 'No subscriptions found', 'velox-subscriptions-for-woocommerce' ); ?></h3>
										<p><?php esc_html_e( 'Once customers subscribe to a recurring product—or you import or manually create one—subscriptions will appear here with live renewal schedules.', 'velox-subscriptions-for-woocommerce' ); ?></p>
										<div class="velox-sub-empty-actions">
											<a class="velox-sub-btn velox-sub-btn-primary" href="<?php echo esc_url( admin_url( 'post-new.php?post_type=product' ) ); ?>">
												<?php esc_html_e( 'Create Subscription Product', 'velox-subscriptions-for-woocommerce' ); ?>
											</a>
											<?php if ( $is_pro ) : ?>
												<a class="velox-sub-btn velox-sub-btn-outline" href="<?php echo esc_url( admin_url( 'admin.php?page=' . self::MENU_SLUG . '&tab=manual_builder' ) ); ?>">
													<?php esc_html_e( 'Manual Subscription Builder', 'velox-subscriptions-for-woocommerce' ); ?>
												</a>
											<?php endif; ?>
											<a class="velox-sub-btn velox-sub-btn-outline" href="<?php echo esc_url( admin_url( 'admin.php?page=' . self::MENU_SLUG . '&tab=tools' ) ); ?>">
												<?php esc_html_e( 'Import Legacy Plans', 'velox-subscriptions-for-woocommerce' ); ?>
											</a>
										</div>
									</div>
								</td>
							</tr>
						<?php else : ?>
							<?php foreach ( $result['items'] as $sub ) : ?>
								<?php
								$detail_url = admin_url( 'admin.php?page=' . self::MENU_SLUG . '&view_sub=' . $sub->id );
								$next_ts    = ! empty( $sub->next_payment_gmt ) ? strtotime( $sub->next_payment_gmt . ' UTC' ) : false;
								$next_str   = false !== $next_ts ? wp_date( 'Y-m-d H:i', $next_ts ) : '-';
								?>
								<tr>
									<td><a href="<?php echo esc_url( $detail_url ); ?>"><strong>#<?php echo absint( $sub->id ); ?></strong></a></td>
									<td><span class="velox-sub-badge velox-sub-status-<?php echo esc_attr( $sub->status ); ?>"><?php echo esc_html( SubscriptionStatus::label( $sub->status ) ); ?></span></td>
									<td><?php echo esc_html( $sub->get_items_summary() ); ?></td>
									<td><?php echo wp_kses_post( $sub->get_total_money()->format() ); ?> / <?php echo esc_html( ProductTypeRegistrar::human_cycle_text( $sub->get_schedule() ) ); ?></td>
									<td><?php echo esc_html( $next_str ); ?></td>
									<td><?php echo esc_html( $sub->payment_method_title ?: $sub->payment_method ); ?></td>
								</tr>
							<?php endforeach; ?>
						<?php endif; ?>
					</tbody>
				</table>
			</div>

			<?php if ( $total_pages > 1 ) : ?>
				<div class="velox-sub-card-footer">
					<span>
						<?php
						echo esc_html(
							sprintf(
								/* translators: 1: current page, 2: total pages */
								__( 'Page %1$d of %2$d', 'velox-subscriptions-for-woocommerce' ),
								$paged,
								$total_pages
							)
						);
						?>
					</span>
					<div class="velox-sub-filter-bar">
						<?php if ( $paged > 1 ) : ?>
							<a class="velox-sub-btn velox-sub-btn-outline" href="<?php echo esc_url( add_query_arg( 'paged', $paged - 1 ) ); ?>"><?php esc_html_e( 'Previous', 'velox-subscriptions-for-woocommerce' ); ?></a>
						<?php endif; ?>
						<?php if ( $paged < $total_pages ) : ?>
							<a class="velox-sub-btn velox-sub-btn-outline" href="<?php echo esc_url( add_query_arg( 'paged', $paged + 1 ) ); ?>"><?php esc_html_e( 'Next', 'velox-subscriptions-for-woocommerce' ); ?></a>
						<?php endif; ?>
					</div>
				</div>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * Render individual subscription detail, admin operations, and immutable event timeline.
	 *
	 * @param int $sub_id Subscription ID.
	 */
	protected function render_subscription_detail( int $sub_id ): void {
		$sub = $this->repository->find( $sub_id );
		if ( null === $sub ) {
			echo '<div class="velox-sub-card"><div class="velox-sub-panel-body"><p>' . esc_html__( 'Subscription not found.', 'velox-subscriptions-for-woocommerce' ) . '</p></div></div>';
			return;
		}
		$events   = $this->repository->get_events( $sub->id, 100 );
		$back_url = admin_url( 'admin.php?page=' . self::MENU_SLUG );
		$sim      = $this->processor->simulate_renewal( $sub );
		?>
		<a class="velox-sub-back-link" href="<?php echo esc_url( $back_url ); ?>">
			<span class="dashicons dashicons-arrow-left-alt2" aria-hidden="true"></span>
			<span><?php esc_html_e( 'Back to Subscriptions', 'velox-subscriptions-for-woocommerce' ); ?></span>
		</a>

		<div class="velox-sub-detail-grid">
			<div>
				<div class="velox-sub-card">
					<div class="velox-sub-card-header">
						<div>
							<h2>
								<?php echo esc_html( sprintf( '#%d', $sub->id ) ); ?>
								<span class="velox-sub-badge velox-sub-status-<?php echo esc_attr( $sub->status ); ?>"><?php echo esc_html( SubscriptionStatus::label( $sub->status ) ); ?></span>
							</h2>
							<p class="velox-sub-card-sub">
								<?php
								echo esc_html(
									sprintf(
										/* translators: 1: customer ID, 2: parent order ID, 3: completed cycles */
										__( 'Customer #%1$d · Parent Order #%2$d · %3$d Completed Cycles', 'velox-subscriptions-for-woocommerce' ),
										absint( $sub->customer_id ),
										absint( $sub->parent_order_id ),
										absint( $sub->cycles_completed )
									)
								);
								?>
							</p>
						</div>
					</div>
					<div class="velox-sub-panel-body">
						<form method="post" class="velox-sub-admin-ops" style="margin-top:0;">
							<?php wp_nonce_field( 'velox_sub_admin_action', '_velox_sub_admin_nonce' ); ?>
							<input type="hidden" name="velox_sub_admin_action" value="subscription_op" />
							<input type="hidden" name="sub_id" value="<?php echo absint( $sub->id ); ?>" />

							<?php if ( SubscriptionStatus::can_pause( $sub->status ) ) : ?>
								<button type="submit" name="op" value="pause" class="button"><?php esc_html_e( 'Pause', 'velox-subscriptions-for-woocommerce' ); ?></button>
							<?php endif; ?>
							<?php if ( SubscriptionStatus::can_resume( $sub->status ) ) : ?>
								<button type="submit" name="op" value="resume" class="button button-primary"><?php esc_html_e( 'Resume', 'velox-subscriptions-for-woocommerce' ); ?></button>
							<?php endif; ?>
							<?php if ( SubscriptionStatus::can_cancel( $sub->status ) ) : ?>
								<button type="submit" name="op" value="cancel" class="button velox-sub-btn-danger"><?php esc_html_e( 'Cancel', 'velox-subscriptions-for-woocommerce' ); ?></button>
							<?php endif; ?>
							<button type="submit" name="op" value="trigger_renewal" class="button button-primary"><?php esc_html_e( 'Process Renewal Now', 'velox-subscriptions-for-woocommerce' ); ?></button>
						</form>
					</div>

					<form method="post" class="velox-sub-edit-form">
						<?php wp_nonce_field( 'velox_sub_admin_action', '_velox_sub_admin_nonce' ); ?>
						<input type="hidden" name="velox_sub_admin_action" value="edit_subscription" />
						<input type="hidden" name="sub_id" value="<?php echo absint( $sub->id ); ?>" />

						<div class="velox-sub-field-list">
							<div class="velox-sub-field-row">
								<div class="velox-sub-field-info">
									<label class="velox-sub-field-label"><?php esc_html_e( 'Status', 'velox-subscriptions-for-woocommerce' ); ?></label>
								</div>
								<div class="velox-sub-field-control">
									<select name="status">
										<?php foreach ( SubscriptionStatus::ALL as $st ) : ?>
											<option value="<?php echo esc_attr( $st ); ?>" <?php selected( $sub->status, $st ); ?>>
												<?php echo esc_html( SubscriptionStatus::label( $st ) ); ?>
											</option>
										<?php endforeach; ?>
									</select>
								</div>
							</div>
							<div class="velox-sub-field-row">
								<div class="velox-sub-field-info">
									<label class="velox-sub-field-label"><?php esc_html_e( 'Recurring Total', 'velox-subscriptions-for-woocommerce' ); ?></label>
								</div>
								<div class="velox-sub-field-control">
									<input type="text" name="total_major" value="<?php echo esc_attr( $sub->get_total_money()->to_major_string() ); ?>" style="width:120px;" />
									<span><?php echo esc_html( $sub->currency ); ?></span>
								</div>
							</div>
							<div class="velox-sub-field-row">
								<div class="velox-sub-field-info">
									<label class="velox-sub-field-label"><?php esc_html_e( 'Billing Cadence', 'velox-subscriptions-for-woocommerce' ); ?></label>
								</div>
								<div class="velox-sub-field-control">
									<input type="number" name="billing_interval" min="1" value="<?php echo absint( $sub->billing_interval ); ?>" style="width:74px;" />
									<select name="billing_period">
										<?php foreach ( BillingSchedule::VALID_PERIODS as $unit ) : ?>
											<option value="<?php echo esc_attr( $unit ); ?>" <?php selected( $sub->billing_period, $unit ); ?>>
												<?php echo esc_html( ucfirst( $unit ) ); ?>
											</option>
										<?php endforeach; ?>
									</select>
								</div>
							</div>
							<div class="velox-sub-field-row">
								<div class="velox-sub-field-info">
									<label class="velox-sub-field-label"><?php esc_html_e( 'Next Billing (UTC)', 'velox-subscriptions-for-woocommerce' ); ?></label>
								</div>
								<div class="velox-sub-field-control">
									<input type="text" name="next_payment_gmt" value="<?php echo esc_attr( (string) $sub->next_payment_gmt ); ?>" placeholder="YYYY-MM-DD HH:MM:SS" />
								</div>
							</div>
							<div class="velox-sub-field-row">
								<div class="velox-sub-field-info">
									<label class="velox-sub-field-label"><?php esc_html_e( 'Expiration (UTC)', 'velox-subscriptions-for-woocommerce' ); ?></label>
								</div>
								<div class="velox-sub-field-control">
									<input type="text" name="end_gmt" value="<?php echo esc_attr( (string) $sub->end_gmt ); ?>" placeholder="YYYY-MM-DD HH:MM:SS" />
								</div>
							</div>
							<?php
							$this->render_toggle_row(
								'is_manual',
								__( 'Manual Renewals Only', 'velox-subscriptions-for-woocommerce' ),
								__( 'Send renewal invoice link instead of auto-charging stored tokens.', 'velox-subscriptions-for-woocommerce' ),
								$sub->is_manual
							);
							?>
						</div>

						<div class="velox-sub-card-footer">
							<span></span>
							<?php submit_button( __( 'Save Subscription Changes', 'velox-subscriptions-for-woocommerce' ), 'primary', 'submit', false ); ?>
						</div>
					</form>
				</div>

				<div class="velox-sub-card">
					<div class="velox-sub-card-header">
						<h3><?php esc_html_e( 'Dry-Run Next Renewal Preview', 'velox-subscriptions-for-woocommerce' ); ?></h3>
					</div>
					<div class="velox-sub-panel-body">
						<pre class="velox-sub-sim-box"><?php echo esc_html( wp_json_encode( $sim, JSON_PRETTY_PRINT ) ); ?></pre>
					</div>
				</div>
			</div>

			<div class="velox-sub-card">
				<div class="velox-sub-card-header">
					<h3><?php esc_html_e( 'Event Timeline', 'velox-subscriptions-for-woocommerce' ); ?></h3>
					<span class="velox-sub-count-pill"><?php echo absint( count( $events ) ); ?></span>
				</div>
				<div class="velox-sub-panel-body">
					<?php if ( empty( $events ) ) : ?>
						<p><?php esc_html_e( 'No events logged yet.', 'velox-subscriptions-for-woocommerce' ); ?></p>
					<?php else : ?>
						<ul class="velox-sub-timeline">
							<?php foreach ( $events as $ev ) : ?>
								<?php $ev_ts = strtotime( (string) $ev['created_gmt'] . ' UTC' ); ?>
								<li>
									<span class="velox-sub-ev-time"><?php echo esc_html( false !== $ev_ts ? wp_date( 'Y-m-d H:i:s', $ev_ts ) : (string) $ev['created_gmt'] ); ?></span>
									<strong>[<?php echo esc_html( (string) $ev['event_type'] ); ?>]</strong>
									<?php echo esc_html( (string) $ev['message'] ); ?>
								</li>
							<?php endforeach; ?>
						</ul>
					<?php endif; ?>
				</div>
			</div>
		</div>
		<?php
	}

	/**
	 * Render Health Monitor & Renewal Simulator diagnostics.
	 */
	protected function render_health_and_simulator(): void {
		$diag = $this->health_monitor->collect_diagnostics();
		?>
		<div class="velox-sub-card">
			<div class="velox-sub-card-header">
				<div>
					<h2><?php esc_html_e( 'Store & Scheduler Diagnostics', 'velox-subscriptions-for-woocommerce' ); ?></h2>
					<p class="velox-sub-card-sub"><?php esc_html_e( 'Live infrastructure verification for HPOS, Action Scheduler queues, and clone protection.', 'velox-subscriptions-for-woocommerce' ); ?></p>
				</div>
			</div>
			<div class="velox-sub-table-wrap">
				<table class="velox-sub-table">
					<tbody>
						<tr>
							<td><strong><?php esc_html_e( 'Action Scheduler Available', 'velox-subscriptions-for-woocommerce' ); ?></strong></td>
							<td>
								<span class="velox-sub-badge <?php echo $diag['action_scheduler'] ? 'velox-sub-status-active' : 'velox-sub-status-cancelled'; ?>">
									<?php echo $diag['action_scheduler'] ? esc_html__( 'Healthy & Ready', 'velox-subscriptions-for-woocommerce' ) : esc_html__( 'Missing', 'velox-subscriptions-for-woocommerce' ); ?>
								</span>
							</td>
						</tr>
						<tr>
							<td><strong><?php esc_html_e( 'WooCommerce HPOS Storage', 'velox-subscriptions-for-woocommerce' ); ?></strong></td>
							<td>
								<span class="velox-sub-badge <?php echo $diag['hpos_enabled'] ? 'velox-sub-status-active' : 'velox-sub-status-trial'; ?>">
									<?php echo $diag['hpos_enabled'] ? esc_html__( 'HPOS Enabled', 'velox-subscriptions-for-woocommerce' ) : esc_html__( 'Legacy CPT Compatible', 'velox-subscriptions-for-woocommerce' ); ?>
								</span>
							</td>
						</tr>
						<tr>
							<td><strong><?php esc_html_e( 'WP-Cron Mode', 'velox-subscriptions-for-woocommerce' ); ?></strong></td>
							<td>
								<span class="velox-sub-badge <?php echo $diag['wp_cron_disabled'] ? 'velox-sub-status-paused' : 'velox-sub-status-active'; ?>">
									<?php echo $diag['wp_cron_disabled'] ? esc_html__( 'DISABLE_WP_CRON = true (Ensure server cron runs)', 'velox-subscriptions-for-woocommerce' ) : esc_html__( 'Active', 'velox-subscriptions-for-woocommerce' ); ?>
								</span>
							</td>
						</tr>
						<tr>
							<td><strong><?php esc_html_e( 'Staging Double-Charge Guard', 'velox-subscriptions-for-woocommerce' ); ?></strong></td>
							<td>
								<span class="velox-sub-badge <?php echo ! empty( $diag['staging_active'] ) ? 'velox-sub-status-paused' : 'velox-sub-status-active'; ?>">
									<?php echo ! empty( $diag['staging_active'] ) ? esc_html__( 'Staging Mode Active (Auto-charges paused)', 'velox-subscriptions-for-woocommerce' ) : esc_html__( 'Live Mode', 'velox-subscriptions-for-woocommerce' ); ?>
								</span>
							</td>
						</tr>
						<tr>
							<td><strong><?php esc_html_e( 'Overdue Renewals (>15 min past due)', 'velox-subscriptions-for-woocommerce' ); ?></strong></td>
							<td><strong><?php echo absint( $diag['overdue_count'] ); ?></strong></td>
						</tr>
					</tbody>
				</table>
			</div>
		</div>
		<?php
	}

	/**
	 * Render non-destructive migration tools tab.
	 */
	protected function render_tools_tab(): void {
		?>
		<div class="velox-sub-grid-2">
			<div class="velox-sub-card">
				<div class="velox-sub-card-header">
					<div>
						<h2><?php esc_html_e( 'Import YITH Subscriptions', 'velox-subscriptions-for-woocommerce' ); ?></h2>
						<p class="velox-sub-card-sub"><?php esc_html_e( 'Safe, non-destructive customer subscription records import.', 'velox-subscriptions-for-woocommerce' ); ?></p>
					</div>
					<span class="velox-sub-badge velox-sub-status-active"><?php esc_html_e( 'Read-Only Source', 'velox-subscriptions-for-woocommerce' ); ?></span>
				</div>
				<div class="velox-sub-panel-body">
					<p><?php esc_html_e( 'Copies existing YITH WooCommerce Subscription records, next billing timestamps, and statuses into VeloX custom HPOS-ready tables without deleting or modifying your original YITH rows.', 'velox-subscriptions-for-woocommerce' ); ?></p>
					<form method="post">
						<?php wp_nonce_field( 'velox_sub_admin_action', '_velox_sub_admin_nonce' ); ?>
						<input type="hidden" name="velox_sub_admin_action" value="run_import_yith" />
						<button type="submit" class="button button-primary"><?php esc_html_e( 'Import YITH Subscriptions', 'velox-subscriptions-for-woocommerce' ); ?></button>
					</form>
				</div>
			</div>

			<div class="velox-sub-card">
				<div class="velox-sub-card-header">
					<div>
						<h2><?php esc_html_e( 'Convert Legacy Product Plans', 'velox-subscriptions-for-woocommerce' ); ?></h2>
						<p class="velox-sub-card-sub"><?php esc_html_e( 'Migrate YITH & WP Swings product schedules in 1 click.', 'velox-subscriptions-for-woocommerce' ); ?></p>
					</div>
					<span class="velox-sub-badge velox-sub-status-trial"><?php esc_html_e( 'Batch Converter', 'velox-subscriptions-for-woocommerce' ); ?></span>
				</div>
				<div class="velox-sub-panel-body">
					<p><?php esc_html_e( 'Maps billing periods, intervals, trials, and sign-up fees from YITH or WP Swings product metadata onto native VeloX subscription fields.', 'velox-subscriptions-for-woocommerce' ); ?></p>
					<form method="post">
						<?php wp_nonce_field( 'velox_sub_admin_action', '_velox_sub_admin_nonce' ); ?>
						<input type="hidden" name="velox_sub_admin_action" value="convert_legacy_products" />
						<button type="submit" class="button"><?php esc_html_e( 'Convert Legacy Subscription Products', 'velox-subscriptions-for-woocommerce' ); ?></button>
					</form>
				</div>
			</div>
		</div>
		<?php
	}

	/**
	 * Render a clean modern toggle switch row.
	 *
	 * @param string $name        Checkbox field name.
	 * @param string $label       Row title.
	 * @param string $description Helper caption.
	 * @param bool   $checked     Checked state.
	 */
	protected function render_toggle_row( string $name, string $label, string $description, bool $checked ): void {
		$field_id = 'velox-sub-' . sanitize_key( $name );
		?>
		<div class="velox-sub-field-row">
			<div class="velox-sub-field-info">
				<label class="velox-sub-field-label" for="<?php echo esc_attr( $field_id ); ?>"><?php echo esc_html( $label ); ?></label>
				<?php if ( '' !== $description ) : ?>
					<p class="velox-sub-field-desc"><?php echo esc_html( $description ); ?></p>
				<?php endif; ?>
			</div>
			<div class="velox-sub-field-control">
				<label class="velox-sub-switch" for="<?php echo esc_attr( $field_id ); ?>">
					<input id="<?php echo esc_attr( $field_id ); ?>" type="checkbox" name="<?php echo esc_attr( $name ); ?>" value="1" <?php checked( $checked ); ?> />
					<span class="velox-sub-switch-track"></span>
				</label>
			</div>
		</div>
		<?php
	}

	/**
	 * Render plugin settings form.
	 */
	protected function render_settings_tab(): void {
		$settings = get_option( 'velox_sub_settings', array() );
		?>
		<form method="post">
			<?php wp_nonce_field( 'velox_sub_admin_action', '_velox_sub_admin_nonce' ); ?>
			<input type="hidden" name="velox_sub_admin_action" value="save_settings" />

			<div class="velox-sub-grid-2">
				<div class="velox-sub-card">
					<div class="velox-sub-card-header">
						<div>
							<h2><?php esc_html_e( 'Billing & Customer Self-Service', 'velox-subscriptions-for-woocommerce' ); ?></h2>
							<p class="velox-sub-card-sub"><?php esc_html_e( 'Control renewal modes and My Account subscriber actions.', 'velox-subscriptions-for-woocommerce' ); ?></p>
						</div>
					</div>
					<div class="velox-sub-field-list">
						<?php
						$this->render_toggle_row(
							'allow_manual_renewals',
							__( 'Allow Manual Renewals', 'velox-subscriptions-for-woocommerce' ),
							__( 'Allow checkout via BACS, COD, or offline gateways with email invoice pay-links.', 'velox-subscriptions-for-woocommerce' ),
							! isset( $settings['allow_manual_renewals'] ) || ! empty( $settings['allow_manual_renewals'] )
						);
						$this->render_toggle_row(
							'customer_can_pause',
							__( 'Customer Pause & Resume', 'velox-subscriptions-for-woocommerce' ),
							__( 'Let customers pause and reactivate active subscriptions from My Account.', 'velox-subscriptions-for-woocommerce' ),
							! isset( $settings['customer_can_pause'] ) || ! empty( $settings['customer_can_pause'] )
						);
						$this->render_toggle_row(
							'customer_can_cancel',
							__( 'Customer Cancellation', 'velox-subscriptions-for-woocommerce' ),
							__( 'Allow self-service subscription cancellations from the customer portal.', 'velox-subscriptions-for-woocommerce' ),
							! isset( $settings['customer_can_cancel'] ) || ! empty( $settings['customer_can_cancel'] )
						);
						?>
						<div class="velox-sub-field-row">
							<div class="velox-sub-field-info">
								<label class="velox-sub-field-label" for="velox-sub-max-pauses"><?php esc_html_e( 'Max Customer Pauses', 'velox-subscriptions-for-woocommerce' ); ?></label>
								<p class="velox-sub-field-desc"><?php esc_html_e( 'Set 0 for unlimited customer pauses.', 'velox-subscriptions-for-woocommerce' ); ?></p>
							</div>
							<div class="velox-sub-field-control">
								<input id="velox-sub-max-pauses" type="number" name="max_pauses" min="0" value="<?php echo absint( $settings['max_pauses'] ?? 0 ); ?>" style="width:90px;" />
							</div>
						</div>
						<div class="velox-sub-field-row">
							<div class="velox-sub-field-info">
								<label class="velox-sub-field-label" for="velox-sub-max-pause-days"><?php esc_html_e( 'Auto-Resume After Days', 'velox-subscriptions-for-woocommerce' ); ?></label>
								<p class="velox-sub-field-desc"><?php esc_html_e( 'Automatically resume paused plans after N days (0 = manual resume).', 'velox-subscriptions-for-woocommerce' ); ?></p>
							</div>
							<div class="velox-sub-field-control">
								<input id="velox-sub-max-pause-days" type="number" name="max_pause_days" min="0" value="<?php echo absint( $settings['max_pause_days'] ?? 0 ); ?>" style="width:90px;" />
							</div>
						</div>
					</div>
				</div>

				<div class="velox-sub-card">
					<div class="velox-sub-card-header">
						<div>
							<h2><?php esc_html_e( 'Storefront, Stock & Watchdog', 'velox-subscriptions-for-woocommerce' ); ?></h2>
							<p class="velox-sub-card-sub"><?php esc_html_e( 'Inventory handling, CTA copy, queue recovery & uninstall behavior.', 'velox-subscriptions-for-woocommerce' ); ?></p>
						</div>
					</div>
					<div class="velox-sub-field-list">
						<div class="velox-sub-field-stack">
							<label class="velox-sub-field-label" for="velox-sub-cta-label"><?php esc_html_e( 'Subscribe Button Text', 'velox-subscriptions-for-woocommerce' ); ?></label>
							<input id="velox-sub-cta-label" type="text" name="add_to_cart_label" value="<?php echo esc_attr( (string) ( $settings['add_to_cart_label'] ?? '' ) ); ?>" placeholder="<?php esc_attr_e( 'Subscribe now', 'velox-subscriptions-for-woocommerce' ); ?>" />
							<p class="velox-sub-field-desc"><?php esc_html_e( 'Customizes the Add to Cart label on subscription product pages.', 'velox-subscriptions-for-woocommerce' ); ?></p>
						</div>
						<?php
						$this->render_toggle_row(
							'reduce_renewal_stock',
							__( 'Reduce Product Stock on Renewals', 'velox-subscriptions-for-woocommerce' ),
							__( 'Enable only for physical inventory items where every renewal ships stock.', 'velox-subscriptions-for-woocommerce' ),
							! empty( $settings['reduce_renewal_stock'] )
						);
						$this->render_toggle_row(
							'auto_repair_overdue',
							__( 'Auto-Repair Overdue Renewals', 'velox-subscriptions-for-woocommerce' ),
							__( 'Automatically process up to 10 overdue subscriptions per hourly watchdog run.', 'velox-subscriptions-for-woocommerce' ),
							! empty( $settings['auto_repair_overdue'] )
						);
						$this->render_toggle_row(
							'delete_data_on_uninstall',
							__( 'Delete Data on Uninstall', 'velox-subscriptions-for-woocommerce' ),
							__( 'Remove VeloX custom tables and options when the plugin is deleted.', 'velox-subscriptions-for-woocommerce' ),
							! empty( $settings['delete_data_on_uninstall'] )
						);
						?>
					</div>
				</div>
			</div>

			<div class="velox-sub-card">
				<div class="velox-sub-card-footer">
					<span class="velox-sub-field-desc"><?php esc_html_e( 'Changes take effect immediately across checkout and Action Scheduler renewals.', 'velox-subscriptions-for-woocommerce' ); ?></span>
					<?php submit_button( __( 'Save Settings', 'velox-subscriptions-for-woocommerce' ), 'primary', 'submit', false ); ?>
				</div>
			</div>
		</form>
		<?php
	}
}
