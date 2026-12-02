<?php
/** Plugin lifecycle. @package RowanWebAgentCatalog */
namespace RowanWeb\AgentCatalog;
defined( 'ABSPATH' ) || exit;

/**
 * Корень зависимостей: собирает сервисы и подключает их к жизненному циклу WordPress.
 * Конструктор регистрирует hooks, но не активирует публичную выдачу и не отправляет письма.
 * Карта связей и сценарии: docs/technical-spec/SPECIFICATION.md, разделы 3–5.
 */
final class Plugin {
	private static $instance;
	public $settings;
	public $reader;
	public $store;
	public $requests;
	public $mcp;
	/**
	 * Собирает один общий Settings и передаёт его в чтение, заявки и транспорт.
	 * Изменение сохранённых настроек учитывается сервисами при следующем обращении.
	 */
	private function __construct() {
		add_action( 'init', array( self::class, 'translations' ), 0 );
		$this->settings = new Settings();
		$this->reader = new Catalog_Reader( array( $this->settings, 'configuration' ) );
		$this->store = new State_Store();
		$this->requests = new Requests( $this->settings, $this->reader, $this->store );
		$this->mcp = new MCP_Server( $this->settings, $this->reader, $this->requests, $this->store );
		add_action( 'rest_api_init', array( $this->mcp, 'register' ) );
		add_filter( 'rest_pre_dispatch', array( $this->mcp, 'pre_dispatch' ), 10, 3 );
		add_filter( 'rest_pre_serve_request', array( $this->mcp, 'headers' ), 20, 3 );
		add_action( 'rwac_cleanup', array( State_Store::class, 'cleanup' ) );
		if ( is_admin() ) { ( new Admin( $this ) )->register(); }
	}
	/**
	 * Возвращает единственный набор сервисов в пределах текущего PHP-запроса.
	 * Это не сессия клиента и не постоянный процесс между HTTP-вызовами.
	 */
	public static function boot(): self { if ( ! self::$instance ) { self::$instance = new self(); } return self::$instance; }
	/** Keep installed WordPress.org translations preferred, with bundled PHP translations as fallback. */
	public static function translations(): void {
		global $wp_textdomain_registry;
		$wp_textdomain_registry->set_custom_path( 'rowanweb-mcp-catalog', RWAC_DIR . 'languages' );
	}
	/**
	 * Создаёт только собственные данные сайта. Начальные выключатели имеют false.
	 * Сетевая активация запрещена: обход/очистка всех сайтов multisite не реализованы.
	 */
	public static function activate( bool $network_wide = false ): void {
		if ( $network_wide ) { wp_die( esc_html__( 'Activate Agent Catalog on individual sites. Network activation is not supported.', 'rowanweb-mcp-catalog' ) ); }
		if ( ! State_Store::install() ) { wp_die( esc_html__( 'Could not create the request safety table.', 'rowanweb-mcp-catalog' ) ); }
		add_option( Settings::OPTION, Settings::defaults(), '', false );
		if ( ! wp_next_scheduled( 'rwac_cleanup' ) ) { wp_schedule_event( time() + HOUR_IN_SECONDS, 'hourly', 'rwac_cleanup' ); }
	}
	/**
	 * Останавливает плановую очистку, сохраняя настройки и receipts для повторной активации.
	 */
	public static function deactivate(): void { wp_clear_scheduled_hook( 'rwac_cleanup' ); }
	/** Remove only this plugin's state when Freemius completes an uninstall. */
	public static function uninstall(): void {
		delete_option( Settings::OPTION );
		wp_clear_scheduled_hook( 'rwac_cleanup' );
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.SchemaChange -- Explicit uninstall of the plugin-owned table only.
		$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $wpdb->prefix . 'rwac_state' ) );
	}
}
