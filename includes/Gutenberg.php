<?php
namespace WPCF;

defined( 'ABSPATH' ) || exit;

class Gutenberg{

    public function __construct(){
        add_action( 'init', array( $this, 'blocks_init' ));
        add_action( 'enqueue_block_editor_assets', array( $this, 'post_editor_assets' ) );
        add_filter( 'block_categories', array( $this, 'block_categorie_callback'), 1 , 2 );
        add_filter( 'render_block', array( $this, 'keep_shortcodes_as_text' ), 10, 2 );
    }
    
    /**
     * WordPress scans block output for shortcodes. Our blocks print what visitors and campaign
     * owners typed (search terms, titles, names), so a registered shortcode found there is
     * encoded: it reads the same on the page and never runs.
     *
     * @param string $html  Rendered block.
     * @param array  $block Parsed block.
     * @return string
     */
    public function keep_shortcodes_as_text( $html, $block ) {
        global $shortcode_tags;

        if ( empty( $shortcode_tags ) || 0 !== strpos( (string) $block['blockName'], 'wp-crowdfunding/' ) || false === strpos( $html, '[' ) ) {
            return $html;
        }

        $tags = implode( '|', array_map( 'preg_quote', array_keys( $shortcode_tags ) ) );
        $safe = preg_replace( '/\[(?=\/?(?:' . $tags . ')(?![\w-]))/', '&#91;', $html );

        return null === $safe ? '' : $safe;
    }

    /** 
     * Blocks Init
     */
    public function blocks_init(){
        require_once WPCF_DIR_PATH . 'includes/blocks/Search.php';
        require_once WPCF_DIR_PATH . 'includes/blocks/Donate.php';
        require_once WPCF_DIR_PATH . 'includes/blocks/Project_Listing.php';
        require_once WPCF_DIR_PATH . 'includes/blocks/Popular_Campaigns.php';
        require_once WPCF_DIR_PATH . 'includes/blocks/Campaign_Box.php';
        require_once WPCF_DIR_PATH . 'includes/blocks/Registration.php';
        require_once WPCF_DIR_PATH . 'includes/blocks/Dashboard.php';
        require_once WPCF_DIR_PATH . 'includes/blocks/Single_Campaign.php';
        require_once WPCF_DIR_PATH . 'includes/blocks/Submit_Form.php';

        new \WPCF\blocks\Search();
        new \WPCF\blocks\Donate();
        new \WPCF\blocks\ProjectListing();
        new \WPCF\blocks\PopularCampaigns();
        new \WPCF\blocks\CampaignBox();
        new \WPCF\blocks\Registration();
        new \WPCF\blocks\Dashboard();
        new \WPCF\blocks\Single_Campaign();
        new \WPCF\blocks\Submit_Form();
    }
    
    /**
     * Only for the Gutenberg Editor(Backend Only)
     */
    public function post_editor_assets(){
        
        // Scripts
        wp_enqueue_script(
            'wpcf-block-script-js',
            WPCF_DIR_URL . 'assets/js/blocks.min.js', 
            array( 'wp-blocks', 'wp-i18n', 'wp-element', 'wp-editor' ),
            wpcf_asset_version( 'assets/js/blocks.min.js' ),
            true
        );

        // Localize Scripts
        wp_localize_script( 'wpcf-block-script-js', 'plugin_option', array(
            'plugin' => WPCF_DIR_URL,
            'name' => 'crowdfunding'
        ) );
        
    }

    /**
     * Block Category Add
     */
    public function block_categorie_callback( $categories, $post ){
        return array_merge(
            $categories,
            array(
                array(
                    'slug' 	=> 'wp-crowdfunding',
                    'title' => __( 'WP Crowdfunding', 'wp-crowdfunding' ),
                )
            )
        );
    }
}

