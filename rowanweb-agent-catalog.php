<?php

/**
 * Plugin Name: RowanWeb Agent Catalog
 * Plugin URI: https://rowan-web.ru/en/plugins/agent-catalog/
 * Description: Publish explicitly approved catalogue fields through MCP, with interactive cards and controlled sample requests.
 * Version: 0.1.0
 * Requires at least: 6.9
 * Requires PHP: 8.0
 * Author: RowanWeb
 * Author URI: https://rowan-web.ru/en/
 * License: GPL-2.0-or-later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: rowanweb-mcp-catalog
 * Domain Path: /languages
 *
 * @package RowanWebAgentCatalog
 */
defined( 'ABSPATH' ) || exit;
// Load Freemius before the plugin classes so it can register its account,
// licensing and update screens during the normal WordPress plugin lifecycle.
if ( function_exists( 'rac_fs' ) ) {
    // The free-to-premium plugin swap reuses the already loaded SDK instance.
    rac_fs()->set_basename( false, __FILE__ );
} else {
    if ( !function_exists( 'rac_fs' ) ) {
        function rac_fs() {
            global $rac_fs;
            if ( !isset( $rac_fs ) ) {
                require_once dirname( __FILE__ ) . '/vendor/freemius/wordpress-sdk/start.php';
                $rac_fs = fs_dynamic_init( array(
                    'id'               => '46677',
                    'slug'             => 'rowanweb-mcp-catalog',
                    'type'             => 'plugin',
                    'public_key'       => 'pk_10d5cda823a857f41682b1d3e1d77',
                    'is_premium'       => false,
                    'premium_suffix'   => 'Pro',
                    'has_addons'       => false,
                    'has_paid_plans'   => true,
                    'is_org_compliant' => true,
                    'menu'             => array(
                        'slug'           => 'rowanweb-agent-catalog',
                        'override_exact' => true,
                        'parent'         => array(
                            'slug' => 'options-general.php',
                        ),
                        'contact'        => false,
                        'support'        => false,
                    ),
                    'is_live'          => true,
                ) );
            }
            return $rac_fs;
        }

    }
    rac_fs();
    do_action( 'rac_fs_loaded' );
}
define( 'RWAC_VERSION', '0.1.0' );
define( 'RWAC_FILE', __FILE__ );
define( 'RWAC_DIR', plugin_dir_path( __FILE__ ) );
// Загружаются только наши классы: здесь ещё нет SQL, внешних запросов или публикации.
// Связи сервисов и WordPress hooks создаст Plugin::boot после загрузки остальных плагинов.
foreach ( array(
    'support',
    'catalog-reader',
    'settings',
    'state-store',
    'delivery',
    'requests',
    'mcp-server',
    'admin',
    'plugin'
) as $rwac_class ) {
    require_once RWAC_DIR . 'includes/class-' . $rwac_class . '.php';
}
unset($rwac_class);
// Загрузка кода и активация — разные операции. Только activate создаёт собственную
// таблицу/начальные настройки; ни один из этих hooks не включает MCP или доставку.
register_activation_hook( __FILE__, array('RowanWeb\\AgentCatalog\\Plugin', 'activate') );
register_deactivation_hook( __FILE__, array('RowanWeb\\AgentCatalog\\Plugin', 'deactivate') );
add_action( 'plugins_loaded', array('RowanWeb\\AgentCatalog\\Plugin', 'boot') );
rac_fs()->add_action( 'after_uninstall', array('RowanWeb\\AgentCatalog\\Plugin', 'uninstall') );