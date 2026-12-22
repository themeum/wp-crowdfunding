<?php
namespace WPCF;

defined( 'ABSPATH' ) || exit;

final class Crowdfunding {

	protected static $_instance = null;

	public static function instance() {
		if ( is_null( self::$_instance ) ) {
			self::$_instance = new self();
		}
		return self::$_instance;
	}

	function __construct() {
		$this->includes_core();
		$this->include_shortcode();
		$this->include_addons();
		$this->initial_activation();
		do_action('wpcf_before_load');
		$this->run();
		do_action('wpcf_after_load');
	}

	// Include Core
	public function includes_core() {
		require_once WPCF_DIR_PATH.'includes/compatibility/Functions.php'; //require file for compatibility
		require_once WPCF_DIR_PATH.'includes/Initial_Setup.php';
		require_once WPCF_DIR_PATH.'settings/Admin_Menu.php';
		require_once WPCF_DIR_PATH.'includes/Gutenberg.php';
		new settings\Admin_Menu();
		new \WPCF\Gutenberg();
	}

	//Checking Vendor
	public function run() {
		if( wpcf_function()->is_woocommerce() ) {
			$initial_setup = new \WPCF\Initial_Setup();
			if ( in_array( 'woocommerce/woocommerce.php', apply_filters( 'active_plugins', get_option( 'active_plugins' ) ) ) || is_plugin_active_for_network( 'woocommerce/woocommerce.php' ) ) {
				if ( wpcf_function()->wc_version() ) {
					require_once WPCF_DIR_PATH.'includes/woocommerce/Base.php';
					require_once WPCF_DIR_PATH.'includes/woocommerce/Common.php';
					require_once WPCF_DIR_PATH.'includes/woocommerce/Templating.php';
					require_once WPCF_DIR_PATH.'includes/woocommerce/Woocommerce.php';
					require_once WPCF_DIR_PATH.'includes/woocommerce/Actions.php';
					require_once WPCF_DIR_PATH.'includes/woocommerce/Template_Hooks.php';
					new \WPCF\woocommerce\Base();
					new \WPCF\woocommerce\Common();
					$templating_obj = new \WPCF\woocommerce\Templating(); //variable used @compatibility actions
					new \WPCF\woocommerce\Woocommerce();
					new \WPCF\woocommerce\Actions();
					$template_hook_obj = new \WPCF\woocommerce\Template_Hooks(); //variable used @compatibility actions
					require_once WPCF_DIR_PATH.'includes/compatibility/Actions.php'; //require file for compatibility
					add_action( 'widgets_init', array($this, 'register_backer_widget') );
				} else {
					add_action( 'admin_notices', array( $initial_setup , 'wc_low_version' ) );
					deactivate_plugins( plugin_basename( __FILE__ ) );
				}

				// WP Crowdfunding → Growfund migration. Loaded after Growfund has
				// booted (Growfund boots on plugins_loaded, priority 10), so the
				// migration can use Growfund's own classes.
				require_once WPCF_DIR_PATH.'includes/growfund-migration/Loader.php';
				if ( did_action( 'plugins_loaded' ) ) {
					$this->load_growfund_migration();
				} else {
					add_action( 'plugins_loaded', array( $this, 'load_growfund_migration' ), \WPCF\Growfund_Migration\Loader::PRIORITY );
				}
			} else {
				$cf_file = WP_PLUGIN_DIR.'/woocommerce/woocommerce.php';
				if (file_exists($cf_file) && ! is_plugin_active('woocommerce/woocommerce.php')) {
					add_action( 'admin_notices', array($initial_setup, 'free_plugin_installed_but_inactive_notice') );
				} elseif ( ! file_exists($cf_file) ) {
					add_action( 'admin_notices', array($initial_setup, 'free_plugin_not_installed') );
				}
			}
		}else{
			// Local Code
		}
	}

	/**
	 * Load the WP Crowdfunding → Growfund migration once Growfund has booted.
	 */
	public function load_growfund_migration() {
		\WPCF\Growfund_Migration\Loader::load();

		require_once WPCF_DIR_PATH.'includes/MigrateIntoGrowfund.php';
		$migrate_into_growfund = new \WPCF\MigrateIntoGrowfund();

		// Offered until the migration has completed; afterwards the migration
		// is only reachable from its settings tab.
		if ( ! \WPCF\Growfund_Migration\Migration::is_completed() ) {
			add_action( 'admin_notices', array($migrate_into_growfund, 'maybe_render_admin_notice') );
		}
	}

	// Register Widgets
	public function register_backer_widget(){
		require_once WPCF_DIR_PATH.'includes/woocommerce/Widget.php';
		register_widget( 'WPCF\Latest_Backers' );
	}

	// Include Shortcode
	public function include_shortcode() {
		if( class_exists( 'WooCommerce' ) ){
			include_once WPCF_DIR_PATH.'shortcode/Dashboard.php';
			include_once WPCF_DIR_PATH.'shortcode/Project_Listing.php';
			include_once WPCF_DIR_PATH.'shortcode/Registration.php';
			include_once WPCF_DIR_PATH.'shortcode/Search.php';
			include_once WPCF_DIR_PATH.'shortcode/Submit_Form.php';
			include_once WPCF_DIR_PATH.'shortcode/Campaign_Box.php';
			include_once WPCF_DIR_PATH.'shortcode/Single_Campaign.php';
			include_once WPCF_DIR_PATH.'shortcode/Popular_Campaigns.php';
			include_once WPCF_DIR_PATH.'shortcode/Donate.php';
	
			$wpcf_dashboard = new \WPCF\shortcode\Dashboard();
			$wpcf_project_listing = new \WPCF\shortcode\Project_Listing();
			$wpcf_registraion = new \WPCF\shortcode\Registration();
			$wpcf_campaign_submit_from = new \WPCF\shortcode\Campaign_Submit_Form();
			$wpcf_search_box = new \WPCF\shortcode\Search();
			$wpcf_campaign_box = new \WPCF\shortcode\Campaign_Box();
			$wpcf_single_campaign = new \WPCF\shortcode\Single_Campaign();
			$wpcf_popular_campaign = new \WPCF\shortcode\Popular_Campaigns();
			$wpcf_donate = new \WPCF\shortcode\Donate();
	
			//require file for compatibility
			require_once WPCF_DIR_PATH.'includes/compatibility/Shortcodes.php';
		}
	}

	// Include Addons directory
	public function include_addons() {
		$addons_dir = array_filter(glob(WPCF_DIR_PATH.'addons/*'), 'is_dir');
		if (count($addons_dir) > 0) {
			foreach( $addons_dir as $key => $value ) {
				$addon_dir_name = str_replace(dirname($value).'/', '', $value);
				$file_name = WPCF_DIR_PATH . 'addons/'.$addon_dir_name.'/'.$addon_dir_name.'.php';
				if ( file_exists($file_name) ) {
					include_once $file_name;
				}
			}
		}
	}

	// Activation & Deactivation Hook
	public function initial_activation() {
		$initial_setup = new \WPCF\Initial_Setup();
		register_activation_hook( WPCF_FILE, array( $initial_setup, 'initial_plugin_activation' ) );
		register_deactivation_hook( WPCF_FILE , array( $initial_setup, 'initial_plugin_deactivation' ) );
	}
}