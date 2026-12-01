<?php
/**
 * Main Plugin Orchestrator and Service Container for VeloX Subscriptions.
 *
 * @package VeloX\Subscriptions
 */

namespace VeloX\Subscriptions;

use VeloX\Subscriptions\Admin\AdminMenu;
use VeloX\Subscriptions\Admin\MigrationImporter;
use VeloX\Subscriptions\Api\RestSubscriptionsController;
use VeloX\Subscriptions\Api\WebhookManager;
use VeloX\Subscriptions\Blocks\PlanPricingBlock;
use VeloX\Subscriptions\Cart\BlocksIntegration;
use VeloX\Subscriptions\Cart\CartEngine;
use VeloX\Subscriptions\Cart\CouponManager;
use VeloX\Subscriptions\Checkout\GatewayFilter;
use VeloX\Subscriptions\Checkout\OrderLifecycle;
use VeloX\Subscriptions\Customer\MyAccountEndpoints;
use VeloX\Subscriptions\Customer\PrivacyHandler;
use VeloX\Subscriptions\Data\SubscriptionRepository;
use VeloX\Subscriptions\Domain\SubscriptionLifecycle;
use VeloX\Subscriptions\Emails\EmailDispatcher;
use VeloX\Subscriptions\Gateways\GatewayRegistry;
use VeloX\Subscriptions\Gateways\PayPalPaymentsDriver;
use VeloX\Subscriptions\Gateways\StripeDriver;
use VeloX\Subscriptions\Products\ProductAdminFields;
use VeloX\Subscriptions\Products\ProductTypeRegistrar;
use VeloX\Subscriptions\Scheduler\ActionSchedulerRunner;
use VeloX\Subscriptions\Scheduler\HealthMonitor;
use VeloX\Subscriptions\Scheduler\RenewalProcessor;
use VeloX\Subscriptions\Scheduler\StagingGuard;

defined( 'ABSPATH' ) || exit;

/**
 * Plugin singleton container.
 */
class Plugin {

	protected static ?self $instance = null;

	public SubscriptionRepository $repository;
	public SubscriptionLifecycle $lifecycle;
	public GatewayRegistry $gateway_registry;
	public ProductTypeRegistrar $product_types;
	public ProductAdminFields $product_fields;
	public CartEngine $cart_engine;
	public CouponManager $coupon_manager;
	public BlocksIntegration $blocks_integration;
	public GatewayFilter $gateway_filter;
	public RenewalProcessor $renewal_processor;
	public ActionSchedulerRunner $scheduler;
	public StagingGuard $staging_guard;
	public HealthMonitor $health_monitor;
	public OrderLifecycle $order_lifecycle;
	public MyAccountEndpoints $my_account;
	public PrivacyHandler $privacy_handler;
	public EmailDispatcher $email_dispatcher;
	public RestSubscriptionsController $rest_controller;
	public WebhookManager $webhook_manager;
	public PlanPricingBlock $plan_block;
	public MigrationImporter $importer;
	public AdminMenu $admin_menu;

	/**
	 * Retrieve singleton instance.
	 *
	 * @return self
	 */
	public static function instance(): self {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Construct service graph.
	 */
	protected function __construct() {
		$this->repository         = new SubscriptionRepository();
		$this->gateway_registry   = new GatewayRegistry();
		$this->product_types      = new ProductTypeRegistrar();
		$this->product_fields     = new ProductAdminFields();
		$this->cart_engine        = new CartEngine();
		$this->coupon_manager     = new CouponManager();
		$this->blocks_integration = new BlocksIntegration( $this->cart_engine );
		$this->gateway_filter     = new GatewayFilter( $this->cart_engine, $this->gateway_registry );
		$this->renewal_processor  = new RenewalProcessor( $this->repository, $this->gateway_registry );
		$this->scheduler          = new ActionSchedulerRunner();
		$this->lifecycle          = new SubscriptionLifecycle( $this->repository, $this->scheduler );
		$this->renewal_processor->set_scheduler( $this->scheduler );
		$this->staging_guard      = new StagingGuard();
		$this->health_monitor     = new HealthMonitor( $this->repository, $this->renewal_processor );
		$this->order_lifecycle    = new OrderLifecycle( $this->cart_engine, $this->repository, $this->gateway_registry, $this->scheduler );
		$this->my_account         = new MyAccountEndpoints( $this->repository, $this->scheduler, $this->renewal_processor, $this->lifecycle );
		$this->privacy_handler    = new PrivacyHandler( $this->repository );
		$this->email_dispatcher   = new EmailDispatcher();
		$this->rest_controller    = new RestSubscriptionsController( $this->repository, $this->scheduler, $this->lifecycle );
		$this->webhook_manager    = new WebhookManager( $this->repository );
		$this->plan_block         = new PlanPricingBlock();
		$this->importer           = new MigrationImporter( $this->repository, $this->scheduler );
		$this->admin_menu         = new AdminMenu( $this->repository, $this->renewal_processor, $this->scheduler, $this->health_monitor, $this->importer, $this->lifecycle );
	}

	/**
	 * Boot all plugin modules and notify Pro/extensions.
	 */
	public function boot(): void {
		$this->gateway_registry->init();
		$stripe = $this->gateway_registry->resolve( 'stripe' );
		if ( $stripe instanceof StripeDriver ) {
			$stripe->attach_checkout_hooks();
		}
		$ppcp = $this->gateway_registry->resolve( 'ppcp-gateway' );
		if ( $ppcp instanceof PayPalPaymentsDriver ) {
			$ppcp->attach_checkout_hooks();
		}

		$this->product_types->init();
		$this->cart_engine->init();
		$this->coupon_manager->init();
		$this->blocks_integration->init();
		$this->gateway_filter->init();
		$this->scheduler->init( $this->renewal_processor, $this->health_monitor );
		$this->staging_guard->init();
		$this->order_lifecycle->init();
		$this->my_account->init();
		$this->privacy_handler->init();
		$this->email_dispatcher->init();
		$this->rest_controller->init();
		$this->webhook_manager->init();
		$this->plan_block->init();

		if ( is_admin() ) {
			$this->product_fields->init();
			$this->admin_menu->init();
		} else {
			add_action( 'wp_enqueue_scripts', array( $this, 'enqueue_frontend_assets' ) );
		}

		/**
		 * Notify Pro add-on and third-party extensions that VeloX Subscriptions core booted.
		 *
		 * @param Plugin $plugin Core plugin instance.
		 */
		do_action( 'velox_sub_booted', $this );
	}

	/**
	 * Conditionally enqueue lightweight storefront styles on Cart, Checkout, My Account, and plan pages.
	 */
	public function enqueue_frontend_assets(): void {
		$has_plan_block = function_exists( 'has_block' ) && has_block( 'velox-sub/subscription-plans' );
		if ( ! function_exists( 'is_cart' ) || ( ! is_cart() && ! is_checkout() && ! is_account_page() && ! is_product() && ! $has_plan_block ) ) {
			return;
		}
		wp_enqueue_style(
			'velox-sub-frontend',
			VELOX_SUB_PLUGIN_URL . 'assets/css/frontend.css',
			array(),
			VELOX_SUB_VERSION
		);
	}
}
