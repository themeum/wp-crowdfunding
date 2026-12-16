<?php
namespace WPCF\settings;

defined( 'ABSPATH' ) || exit;

class Admin_Menu {

    public function __construct() {
        add_action('wp_enqueue_scripts', array($this, 'style_custom_css' ), 20 );
        add_action('admin_menu',   array($this, 'register_menu_page' ));
        add_action('admin_head',   array($this, 'menu_label_style' ));
        add_action('admin_init',   array($this, 'save_menu_settings' ));
        add_action('admin_init',   array($this, 'add_default_options' ), 5 );
    }

    /**
     * "WP Crowdfunding" is longer than the old "Crowdfunding" label and wrapped onto
     * two lines in the narrow admin sidebar. Keep it on one line.
     */
    public function menu_label_style() {
        echo '<style>#adminmenu .toplevel_page_wpcf-crowdfunding .wp-menu-name{white-space:nowrap;letter-spacing:-.01em;padding-right:4px}#adminmenu .toplevel_page_wpcf-crowdfunding .wp-menu-image img{opacity:1;width:20px;height:20px;padding:7px 0 0;box-sizing:content-box}</style>';
    }

    /**
     * Create options introduced in later versions with their default value,
     * so existing installs keep their behaviour and the settings UI shows it.
     *
     * @since 2.2.3
     */
    public function add_default_options() {
        if ( false === get_option( 'wpcf_allow_registration' ) ) {
            add_option( 'wpcf_allow_registration', 'true' );
        }
        foreach ( array( 'wpcf_show_backed_user_tab', 'wpcf_backed_user_show_email', 'wpcf_backed_user_show_amount' ) as $option ) {
            if ( false === get_option( $option ) ) {
                add_option( $option, 'true' );
            }
        }
    }

    /**
     * Crowdfunding Custom Styling Option
     */
    public function style_custom_css(){

        if( 'true' == get_option('wpneo_enable_color_styling') ) {
            $color_scheme       = get_option( 'wpneo_color_scheme' );
            $button_bg          = get_option( 'wpneo_button_bg_color' );
            $button_bg_hover    = get_option( 'wpneo_button_bg_hover_color' );
            $button_text_color  = get_option( 'wpneo_button_text_color' );
            $text_hover_color   = get_option( 'wpneo_button_text_hover_color' );
            $custom_css         = get_option( 'wpneo_custom_css' );
    
            $style = '';
    
            if( $button_bg ){
                $style .= '.wpneo_donate_button, 
                            #wpneo-tab-reviews .submit,
                            .wpneo-edit-btn,
                            .wpneo-image-upload.float-right,
                            .wpneo-image-upload-btn,
                            .wpneo-save-btn,
                            #wpneo_active_edit_form,
                            .removeCampaignRewards,
                            #addreward,
                            .btn-style1,
                            #addcampaignupdate,
                            .wpneo-profile-button,
                            .dashboard-btn-link,
                            .wpneo_login_form_div #wp-submit,
                            .wpneo-submit-campaign,
                            input[type="button"].wpneo-image-upload,
                            input[type="button"]#search-submit,
                            #addreward,input[type="submit"].wpneo-submit-campaign,
                            .dashboard-btn-link,.label-primary,
                            #wpneofrontenddata input[type="button"],
                            #wpneofrontenddata .wpneo-form-action input[type="submit"].wpneo-submit-campaign,
                            .btn-style1,#wpneo-tab-reviews .submit,.dashboard-head-date input[type="submit"],
                            .wp-crowd-btn-primary, .wpneo_withdraw_button,.wpneo-dashboard-head-left ul li.active,
                            .wpneo-pagination ul li a:hover, .wpneo-pagination ul li span.current{ background-color:'.$button_bg.'; color:'.$button_text_color.'; }';
    
                $style .= '.wpneo_donate_button:hover, 
                            #wpneo-tab-reviews .submit:hover,
                            .wpneo-edit-btn:hover,
                            .wpneo-image-upload.float-right:hover,
                            .wpneo-image-upload-btn:hover,
                            .wpneo-save-btn:hover,
                            .removeCampaignRewards:hover,
                            #addreward:hover,
                            .removecampaignupdate:hover,
                            .btn-style1:hover,
                            #addcampaignupdate:hover,
                            #wpneo_active_edit_form:hover,
                            .removecampaignupdate:hover,
                            .wpneo-profile-button:hover,
                            .dashboard-btn-link:hover,
                            #wpneofrontenddata input[type="button"]:hover,
                            #wpneofrontenddata .wpneo-form-action input[type="submit"].wpneo-submit-campaign:hover,
                            .wpneo_login_form_div #wp-submit:hover,
                            .wpneo-submit-campaign:hover,
                            .wpneo_donate_button:hover,.dashboard-head-date input[type="submit"]:hover,
                            .wp-crowd-btn-primary:hover,
                            .wpneo_withdraw_button:hover{ background-color:'.$button_bg_hover.'; color:'.$text_hover_color.'; }';
            }
    
            if( $color_scheme ){
                $style .=  '#neo-progressbar > div,
                            ul.wpneo-crowdfunding-update li:hover span.round-circle,
                            .wpneo-links li a:hover, .wpneo-links li.active a,#neo-progressbar > div {
                                background-color: '.$color_scheme.';
                            }
                            .wpneo-dashboard-summary ul li.active {
                                background: '.$color_scheme.';
                            }
                            .wpneo-tabs-menu li.wpneo-current {
                                border-bottom: 3px solid '.$color_scheme.';
                            }
                            .wpneo-pagination ul li a:hover,
                            .wpneo-pagination ul li span.current {
                                border: 2px solid '.$color_scheme.';
                            }
                            .wpneo-dashboard-summary ul li.active:after {
                                border-color: '.$color_scheme.' rgba(0, 128, 0, 0) rgba(255, 255, 0, 0) rgba(0, 0, 0, 0);
                            }
                            .wpneo-fields input[type="email"]:focus,
                            .wpneo-fields input[type="text"]:focus,
                            .wpneo-fields select:focus,
                            .wpneo-fields textarea {
                                border-color: '.$color_scheme.';
                            }
                            .wpneo-link-style1,
                            ul.wpneo-crowdfunding-update li .wpneo-crowdfunding-update-title,
                            .wpneo-fields-action span a:hover,.wpneo-name > p,
                            .wpneo-listings-dashboard .wpneo-listing-content h4 a,
                            .wpneo-listings-dashboard .wpneo-listing-content .wpneo-author a,
                            .wpcf-order-view,#wpneo_crowdfunding_modal_message td a,
                            .dashboard-price-number,.wpcrowd-listing-content .wpcrowd-admin-title h3 a,
                            .campaign-listing-page .stripe-table a,.stripe-table  a.label-default:hover,
                            a.wpneo-fund-modal-btn.wpneo-link-style1,.wpneo-tabs-menu li.wpneo-current a,
                            .wpneo-links div a:hover, .wpneo-links div.active a{
                                color: '.$color_scheme.';
                            }
                            .wpneo-links div a:hover .wpcrowd-arrow-down, .wpneo-links div.active a .wpcrowd-arrow-down {
                                border: solid '.$color_scheme.';
                                border-width: 0 2px 2px 0;
                            }
                            .wpneo-listings-dashboard .wpneo-listing-content h4 a:hover,
                            .wpneo-listings-dashboard .wpneo-listing-content .wpneo-author a:hover,
                            #wpneo_crowdfunding_modal_message td a:hover{
                                color: rgba('.$color_scheme.','.$color_scheme.','.$color_scheme.',0.95);
                            }';
    
                list($r, $g, $b) = sscanf( $color_scheme, "#%02x%02x%02x" );
                $style .=  '.tab-rewards-wrapper .overlay { background: rgba('.$r.','.$g.','.$b.',.95); }';
            }
    
            if ( $custom_css ) { $style .= $custom_css; }
    
            wp_add_inline_style( 'neo-crowdfunding-css-front', wp_strip_all_tags( $style ) );
        }
    }
    
    /**
     * Crowdfunding Menu Option Page
     */
    public function register_menu_page(){
        add_menu_page( 
            'WP Crowdfunding',
            'WP Crowdfunding',
            'manage_options',
            'wpcf-crowdfunding',
            '',
            WPCF_DIR_URL . 'assets/images/menu-icon.svg',
            null 
        );

        $addon_pro =  __('Add-ons', 'wp-crowdfunding');
        if( !defined('WPCF_PRO_FILE') ){
            $addon_pro = __('Add-ons <span class="dashicons dashicons-star-filled" style="color:#ef450b"/>', 'wp-crowdfunding');
        }
        add_submenu_page(
            'wpcf-crowdfunding',
            __('Add-ons', 'wp-crowdfunding'),
            $addon_pro,
            'manage_options',
            'wpcf-crowdfunding',
            array( $this, 'wpcf_manage_addons' )
        );
        add_submenu_page(
            'wpcf-crowdfunding',
            __( 'Settings', 'wp-crowdfunding' ),
            __( 'Settings', 'wp-crowdfunding' ),
            'manage_options',
            'wpcf-settings',
            array( $this, 'wpcf_menu_page' )
        );
    }

    // Addon Listing
    public function wpcf_manage_addons() {
        include WPCF_DIR_PATH.'settings/view/Addons.php';
    }

    /**
     * Display a custom menu page
     */
    public function wpcf_menu_page(){
        // Settings Tab With slug and Display name
        $tabs = apply_filters('wpcf_settings_panel_tabs', array(
                'general' => array(
                    'tab_name' => __('General Settings','wp-crowdfunding'),
                    'load_form_file' => WPCF_DIR_PATH.'settings/tabs/Tab_General.php'
                ),
                'style' => array(
                    'tab_name' => __('Style','wp-crowdfunding'),
                    'load_form_file' => WPCF_DIR_PATH.'settings/tabs/Tab_Style.php'
                ),
                'fields' => array(
                    'tab_name' => __('Field Settings','wp-crowdfunding'),
                    'load_form_file' => WPCF_DIR_PATH.'settings/tabs/Tab_Fields.php'
                ),
            )
        );

        if( class_exists( 'WooCommerce' ) ){
            $woo_tab = array(
                'tab_name' => __('WooCommerce Settings','wp-crowdfunding'),
                'load_form_file' => WPCF_DIR_PATH.'settings/tabs/Tab_Woocommerce.php'
            );
            $tabs = array_slice($tabs, 0, 1, true) + array('woocommerce' => $woo_tab) + array_slice($tabs, 1, count($tabs), true);
        }

        $current_page = 'general';
        if( ! empty($_GET['tab']) ){ // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only display parameter; no state change.
            $current_page = sanitize_text_field( wp_unslash( $_GET['tab'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only display parameter; no state change.
        }

        if (wpcf_function()->post('wpneo_settings_page_nonce_field')){
            echo '<div class="notice notice-success is-dismissible">';
                echo '<p>' . esc_html__("Settings have been Saved.", "wp-crowdfunding") . '</p>';
            echo '</div>';
        }

        // Print the Tab Title
        echo '<h2 class="nav-tab-wrapper">';
        foreach( $tabs as $tab => $name ){
            $class = ( $tab == $current_page ) ? ' nav-tab-active' : '';
            // echo "<a class='nav-tab$class' href='?page=wpcf-settings&tab=$tab'> {$name['tab_name']} </a>";
            echo '<a class="nav-tab ' . esc_attr($class) . ' " href="?page=wpcf-settings&tab=' . esc_attr($tab) . '"> ' . esc_html($name['tab_name']) . '</a>';
            // printf(
            //     '<a class="nav-tab%s" href="%s">%s</a>',
            //     esc_attr($class),
            //     esc_url(add_query_arg(['page' => 'wpcf-settings', 'tab' => $tab], admin_url('admin.php'))),
            //     esc_html($name['tab_name'])
            // );
        }
        echo '</h2>';
        ?>

        <form id="wpcf-crowdfunding" role="form" method="post" action="">
            <?php
            //Load tab file
            $default_file = WPCF_DIR_PATH.'settings/tabs/Tab_General.php';

            if( array_key_exists(trim(esc_attr($current_page)), $tabs) ){
                if( file_exists($default_file) ){
                    include_once $tabs[$current_page]['load_form_file'];
                }else{
                    include_once $default_file;
                }
            }else{
                include_once $default_file;
            }

            /**
             * Whether the tab gets the Save and Reset Settings buttons. Tabs with
             * their own actions (e.g. Erase data after migration) return false.
             *
             * @param bool   $show        Default true.
             * @param string $current_tab Current tab slug.
             */
            if ( apply_filters( 'wpcf_settings_tab_has_form_actions', true, $current_page ) ) :
                wp_nonce_field( 'wpneo_settings_page_action', 'wpneo_settings_page_nonce_field' );
                submit_button( null, 'primary', 'wpneo_admin_settings_submit_btn' );
                ?>
                <a href="javascript:;" class="button wpneo-crowdfunding-reset-btn">
                    <i class="dashicons dashicons-image-rotate"></i>
                    <?php esc_html_e('Reset Settings', 'wp-crowdfunding'); ?>
                </a>
            <?php endif; ?>
        </form>
        <?php
    }

    /**
     * Add menu settings action
     */
    public function save_menu_settings() {
        
        if (wpcf_function()->post('wpneo_settings_page_nonce_field') && wp_verify_nonce( sanitize_text_field(wpcf_function()->post('wpneo_settings_page_nonce_field')), 'wpneo_settings_page_action' ) ){

            $current_tab = sanitize_text_field(wpcf_function()->post('wpneo_crowdfunding_admin_tab'));
            if( ! empty($current_tab) ) {
                if ( $current_tab == 'tab_fields' ) {

                    $description = sanitize_text_field(wpcf_function()->post('wpcf_show_description'));
                    wpcf_function()->update_checkbox('wpcf_show_description', $description);

                    $short_description = sanitize_text_field(wpcf_function()->post('wpcf_show_short_description'));
                    wpcf_function()->update_checkbox('wpcf_show_short_description', $short_description);

                    $category = sanitize_text_field(wpcf_function()->post('wpcf_show_category'));
                    wpcf_function()->update_checkbox('wpcf_show_category', $category);

                    $tag = sanitize_text_field(wpcf_function()->post('wpcf_show_tag'));
                    wpcf_function()->update_checkbox('wpcf_show_tag', $tag);

                    $feature = sanitize_text_field(wpcf_function()->post('wpcf_show_feature'));
                    wpcf_function()->update_checkbox('wpcf_show_feature', $feature);

                    $video = sanitize_text_field(wpcf_function()->post('wpcf_show_video'));
                    wpcf_function()->update_checkbox('wpcf_show_video', $video);

                    $end_method = sanitize_text_field(wpcf_function()->post('wpcf_show_end_method'));
                    wpcf_function()->update_checkbox('wpcf_show_end_method', $end_method);

                    $target_goal = sanitize_text_field(wpcf_function()->post('wpneo_show_target_goal'));
                    wpcf_function()->update_checkbox('wpneo_show_target_goal', $target_goal);

                    $target_date = sanitize_text_field(wpcf_function()->post('wpneo_show_target_date'));
                    wpcf_function()->update_checkbox('wpneo_show_target_date', $target_date);

                    $target_goal_and_date = sanitize_text_field(wpcf_function()->post('wpneo_show_target_goal_and_date'));
                    wpcf_function()->update_checkbox('wpneo_show_target_goal_and_date', $target_goal_and_date);

                    $campaign_never_end = sanitize_text_field(wpcf_function()->post('wpneo_show_campaign_never_end'));
                    wpcf_function()->update_checkbox('wpneo_show_campaign_never_end', $campaign_never_end);

                    $start_date = sanitize_text_field(wpcf_function()->post('wpcf_show_start_date'));
                    wpcf_function()->update_checkbox('wpcf_show_start_date', $start_date);

                    $end_date = sanitize_text_field(wpcf_function()->post('wpcf_show_end_date'));
                    wpcf_function()->update_checkbox('wpcf_show_end_date', $end_date);

                    $min_price = sanitize_text_field(wpcf_function()->post('wpneo_show_min_price'));
                    wpcf_function()->update_checkbox('wpneo_show_min_price', $min_price);

                    $max_price = sanitize_text_field(wpcf_function()->post('wpneo_show_max_price'));
                    wpcf_function()->update_checkbox('wpneo_show_max_price', $max_price);

                    $recommended_price = sanitize_text_field(wpcf_function()->post('wpneo_show_recommended_price'));
                    wpcf_function()->update_checkbox('wpneo_show_recommended_price', $recommended_price);

                    $funding_goal = sanitize_text_field(wpcf_function()->post('wpcf_show_funding_goal'));
                    wpcf_function()->update_checkbox('wpcf_show_funding_goal', $funding_goal);

                    $predefined_amount = sanitize_text_field(wpcf_function()->post('wpcf_show_predefined_amount'));
                    wpcf_function()->update_checkbox('wpcf_show_predefined_amount', $predefined_amount);

                    $contributor_table = sanitize_text_field(wpcf_function()->post('wpcf_show_contributor_table'));
                    wpcf_function()->update_checkbox('wpcf_show_contributor_table', $contributor_table);

                    $contributor_anonymity = sanitize_text_field(wpcf_function()->post('wpcf_show_contributor_anonymity'));
                    wpcf_function()->update_checkbox('wpcf_show_contributor_anonymity', $contributor_anonymity);

                    $country = sanitize_text_field(wpcf_function()->post('wpcf_show_country'));
                    wpcf_function()->update_checkbox('wpcf_show_country', $country);

                    $location = sanitize_text_field(wpcf_function()->post('wpcf_show_location'));
                    wpcf_function()->update_checkbox('wpcf_show_location', $location);

                    $reward_image = sanitize_text_field(wpcf_function()->post('wpcf_show_reward_image'));
                    wpcf_function()->update_checkbox('wpcf_show_reward_image', $reward_image);

                    $reward = sanitize_text_field(wpcf_function()->post('wpcf_show_reward'));
                    wpcf_function()->update_checkbox('wpcf_show_reward', $reward);

                    $estimated_delivery_month = sanitize_text_field(wpcf_function()->post('wpcf_show_estimated_delivery_month'));
                    wpcf_function()->update_checkbox('wpcf_show_estimated_delivery_month', $estimated_delivery_month);

                    $estimated_delivery_year = sanitize_text_field(wpcf_function()->post('wpcf_show_estimated_delivery_year'));
                    wpcf_function()->update_checkbox('wpcf_show_estimated_delivery_year', $estimated_delivery_year);

                    $quantity = sanitize_text_field(wpcf_function()->post('wpcf_show_quantity'));
                    wpcf_function()->update_checkbox('wpcf_show_quantity', $quantity);

                    $terms_and_conditions = sanitize_text_field(wpcf_function()->post('wpcf_show_terms_and_conditions'));
                    wpcf_function()->update_checkbox('wpcf_show_terms_and_conditions', $terms_and_conditions);
                }

                /**
                 * General Settings
                 */
                if ( $current_tab == 'tab_general' ){

                    $dashboard_paginate_number = absint( wpcf_function()->post( 'wpcf_dashboard_paginate_number' ) );
                    wpcf_function()->update_text('wpcf_dashboard_paginate_number', $dashboard_paginate_number);

                    $siteurlred = sanitize_text_field( wpcf_function()->post( 'wpcf_redurl' ) );
                    wpcf_function()->update_text( 'wpcf_redurl', esc_url($siteurlred) );

                    $allow_registration = sanitize_text_field( wpcf_function()->post( 'wpcf_allow_registration' ) );
                    wpcf_function()->update_checkbox( 'wpcf_allow_registration', $allow_registration );

                    $show_backed_user_tab = sanitize_text_field( wpcf_function()->post( 'wpcf_show_backed_user_tab' ) );
                    wpcf_function()->update_checkbox( 'wpcf_show_backed_user_tab', $show_backed_user_tab );

                    $backed_user_show_email = sanitize_text_field( wpcf_function()->post( 'wpcf_backed_user_show_email' ) );
                    wpcf_function()->update_checkbox( 'wpcf_backed_user_show_email', $backed_user_show_email );

                    $backed_user_show_amount = sanitize_text_field( wpcf_function()->post( 'wpcf_backed_user_show_amount' ) );
                    wpcf_function()->update_checkbox( 'wpcf_backed_user_show_amount', $backed_user_show_amount );

                    $vendor_type = sanitize_text_field(wpcf_function()->post('vendor_type'));
                    wpcf_function()->update_text('vendor_type', $vendor_type);

                    $campaign_status = sanitize_text_field(wpcf_function()->post('wpneo_default_campaign_status'));
                    wpcf_function()->update_text('wpneo_default_campaign_status', $campaign_status);
                    
                    $edit_status = sanitize_text_field(wpcf_function()->post('wpneo_campaign_edit_status'));
                    wpcf_function()->update_text('wpneo_campaign_edit_status', $edit_status);

                    $paypal_per_campaign_email = sanitize_text_field(wpcf_function()->post('wpneo_enable_paypal_per_campaign_email'));
                    wpcf_function()->update_checkbox('wpneo_enable_paypal_per_campaign_email', $paypal_per_campaign_email);

                    $role_selector = wpcf_function()->post('wpneo_user_role_selector');
                    update_option( 'wpneo_user_role_selector', $role_selector );


                    $role_list = maybe_unserialize(get_option( 'wpneo_user_role_selector' ));
                    $roles  = get_editable_roles();
                    foreach( $roles as $key=>$role ){
                        if( isset( $role['capabilities']['campaign_form_submit'] ) ){
                            $role = get_role( $key );
                            $role->remove_cap( 'campaign_form_submit' );
                        }
                    }

                    if( is_array( $role_list ) ){
                        if( !empty( $role_list ) ){
                            foreach( $role_list as $val ){
                                $role = get_role( $val );
                                $role->add_cap( 'campaign_form_submit' );
                                $role->add_cap( 'upload_files' );
                            }
                        }
                    }

                    $form_page_id = intval(wpcf_function()->post('wpneo_form_page_id'));
                    if (!empty($form_page_id)) {
                        global $wpdb;
                        $page_id = $form_page_id;
                        update_option( 'wpneo_form_page_id', $page_id );

                        //Update That Page with new crowdFunding [wpneo_crowdfunding_form]
                        $previous_content = str_replace( array( '[wpcf_form]', '[wpneo_crowdfunding_form]' ), array( '', '' ), get_post_field('post_content', $page_id));
                        $new_content = $previous_content . '[wpcf_form]';
                        //Update Post
                        $wpdb->update($wpdb->posts, array('post_content' => $new_content), array('ID'=> $page_id));
                    }

                    $dashboard_page_id = intval(wpcf_function()->post('wpneo_crowdfunding_dashboard_page_id'));
                    if (!empty($dashboard_page_id)) {
                        $page_id = $dashboard_page_id;
                        update_option('wpneo_crowdfunding_dashboard_page_id', $page_id);

                        //Update That Page with new crowdFunding [wpcf_dashboard]
                        $previous_content = str_replace( array( '[wpcf_dashboard]', '[wpneo_crowdfunding_dashboard]' ), array( '', '' ), get_post_field('post_content', $page_id));
                        $new_content = $previous_content . '[wpcf_dashboard]';
                        //Update Post
                        $wpdb->update($wpdb->posts, array('post_content' => $new_content), array('ID'=> $page_id));
                    }

                    $wpcf_user_reg_success_redirect_uri = sanitize_text_field(wpcf_function()->post('wpcf_user_reg_success_redirect_uri'));
                    update_option('wpcf_user_reg_success_redirect_uri', $wpcf_user_reg_success_redirect_uri);
                }

                // Listing Page Settings
                if ( $current_tab == 'tab_listing_page' ){
                    $columns  = intval(wpcf_function()->post('number_of_collumn_in_row'));
                    wpcf_function()->update_text('number_of_collumn_in_row', $columns );
                    $description_limits = intval(wpcf_function()->post('number_of_words_show_in_listing_description'));
                    wpcf_function()->update_text('number_of_words_show_in_listing_description', $description_limits );
                    $product_limits = intval(wpcf_function()->post('wpcf_listing_post_number'));
                    wpcf_function()->update_text('wpcf_listing_post_number', $product_limits );
                    $show_rating = sanitize_text_field(wpcf_function()->post('wpneo_show_rating'));
                    wpcf_function()->update_checkbox('wpneo_show_rating', $show_rating);
                }


                // Single Page Settings
                if ( $current_tab == 'tab_single_page' ){
                    $reward_design = intval(wpcf_function()->post('wpneo_single_page_reward_design'));
                    wpcf_function()->update_text('wpneo_single_page_reward_design', $reward_design);
                    $fixed_price = sanitize_text_field(wpcf_function()->post('wpneo_reward_fixed_price'));
                    wpcf_function()->update_checkbox('wpneo_reward_fixed_price', $fixed_price);
                }

                // WooCommerce Settings
                if ( $current_tab == 'tab_woocommerce' ){
                    $hide_shop_page = sanitize_text_field(wpcf_function()->post('hide_cf_campaign_from_shop_page'));
                    wpcf_function()->update_checkbox('hide_cf_campaign_from_shop_page', $hide_shop_page );

                    $single = sanitize_text_field(wpcf_function()->post('wpneo_single_page_id'));
                    wpcf_function()->update_checkbox('wpneo_single_page_id', $single );

                    $from_checkout = sanitize_text_field(wpcf_function()->post('hide_cf_address_from_checkout'));
                    wpcf_function()->update_checkbox('hide_cf_address_from_checkout', $from_checkout );

                    $listing = intval(sanitize_text_field(wpcf_function()->post('wpneo_listing_page_id')));
                    wpcf_function()->update_text('wpneo_listing_page_id', $listing );

                    $form_page = intval(sanitize_text_field(wpcf_function()->post('wpneo_form_page_id')));
                    wpcf_function()->update_text('wpneo_form_page_id', $form_page );

                    $registration = intval(sanitize_text_field(wpcf_function()->post('wpneo_registration_page_id')));
                    wpcf_function()->update_text('wpneo_registration_page_id', $registration );

                    $categories = sanitize_text_field(wpcf_function()->post('seperate_crowdfunding_categories'));
                    wpcf_function()->update_checkbox('seperate_crowdfunding_categories', $categories );

                    $selected_theme = sanitize_text_field(wpcf_function()->post('wpneo_cf_selected_theme'));
                    wpcf_function()->update_text('wpneo_cf_selected_theme', $selected_theme );

                    $requirement_title = sanitize_text_field(wpcf_function()->post('wpneo_requirement_title'));
                    wpcf_function()->update_text('wpneo_requirement_title', esc_html($requirement_title));

                    $requirement = sanitize_text_field(wpcf_function()->post('wpneo_requirement_text'));
                    wpcf_function()->update_text('wpneo_requirement_text', esc_html($requirement ));

                   $agree_title = sanitize_text_field((wpcf_function()->post('wpneo_requirement_agree_title')));

                    wpcf_function()->update_text('wpneo_requirement_agree_title', esc_html($agree_title));
                    
                    $cart_redirect = sanitize_text_field(wpcf_function()->post('wpneo_crowdfunding_add_to_cart_redirect'));
                    wpcf_function()->update_text('wpneo_crowdfunding_add_to_cart_redirect', $cart_redirect);

                    $collumns  = intval(wpcf_function()->post('number_of_collumn_in_row'));
                    wpcf_function()->update_text('number_of_collumn_in_row', $collumns );

                    $number_of_words_show_in_listing_description = intval(wpcf_function()->post('number_of_words_show_in_listing_description'));
                    wpcf_function()->update_text('number_of_words_show_in_listing_description', $number_of_words_show_in_listing_description);

                    # Product number.
                    $wpcf_listing_post_number = intval(wpcf_function()->post('wpcf_listing_post_number'));
                    wpcf_function()->update_text('wpcf_listing_post_number', $wpcf_listing_post_number);

                    $show_rating = sanitize_text_field(wpcf_function()->post('wpneo_show_rating'));
                    wpcf_function()->update_checkbox('wpneo_show_rating', $show_rating);

                    //Load single campaign to WooCommerce or not
                    $page_template = sanitize_text_field(wpcf_function()->post('wpneo_single_page_template'));
                    wpcf_function()->update_checkbox('wpneo_single_page_template', $page_template);

                    $reward_design = intval(wpcf_function()->post('wpneo_single_page_reward_design'));
                    wpcf_function()->update_text('wpneo_single_page_reward_design', $reward_design);

                    $fixed_price = sanitize_text_field(wpcf_function()->post('wpneo_reward_fixed_price'));
                    wpcf_function()->update_checkbox('wpneo_reward_fixed_price', $fixed_price);

                    $enable_tax = sanitize_text_field(wpcf_function()->post('wpcf_enable_tax'));
                    wpcf_function()->update_checkbox('wpcf_enable_tax', $enable_tax);
                }

                // Style Settings
                if ( $current_tab == 'tab_style' ){

                    $styling = sanitize_text_field(wpcf_function()->post('wpneo_enable_color_styling'));
                    wpcf_function()->update_checkbox( 'wpneo_enable_color_styling', $styling);

                    $scheme = sanitize_text_field(wpcf_function()->post('wpneo_color_scheme'));
                    wpcf_function()->update_text('wpneo_color_scheme', $scheme);

                    $button_bg_color = sanitize_text_field(wpcf_function()->post('wpneo_button_bg_color'));
                    wpcf_function()->update_text('wpneo_button_bg_color', $button_bg_color);

                    $button_bg_hover_color = sanitize_text_field(wpcf_function()->post('wpneo_button_bg_hover_color'));
                    wpcf_function()->update_text('wpneo_button_bg_hover_color', $button_bg_hover_color);

                    $button_text_color = sanitize_text_field(wpcf_function()->post('wpneo_button_text_color'));
                    wpcf_function()->update_text('wpneo_button_text_color', $button_text_color);

                    $button_text_hover_color = sanitize_text_field(wpcf_function()->post('wpneo_button_text_hover_color'));
                    wpcf_function()->update_text('wpneo_button_text_hover_color', $button_text_hover_color);

                    $custom_css = sanitize_textarea_field(wpcf_function()->post( 'wpneo_custom_css' ));
                    wpcf_function()->update_text( 'wpneo_custom_css', esc_html($custom_css) );
                }
            }
        }
    }

}