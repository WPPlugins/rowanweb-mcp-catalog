<?php
/** Shared validation, without network requests or arbitrary object decoding. @package RowanWebAgentCatalog */
namespace RowanWeb\AgentCatalog;
defined( 'ABSPATH' ) || exit;

/**
 * Общие проверки формата и ограниченное чтение одного известного метаполя.
 * Здесь нет загрузки URL и автоматического maybe_unserialize произвольных объектов.
 */
final class Support {
	/**
	 * Не доверяет одному WP_ENVIRONMENT_TYPE: импорт БД может назвать DDEV production.
	 * Дополнительно распознаёт обычные локальные домены и непубличные IP.
	 */
	public static function local_site(): bool {
		$host = strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) );
		return 'production' !== wp_get_environment_type() || 'localhost' === $host || (bool) preg_match( '/\.(?:ddev\.site|test|local|localhost)$/D', $host )
			|| ( false !== filter_var( $host, FILTER_VALIDATE_IP ) && false === filter_var( $host, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE ) );
	}
	/**
	 * Возвращает HTTPS scheme + host + необязательный port либо пустую строку.
	 * Для проверки точного origin вызывающий код отдельно сравнивает его со всей строкой.
	 */
	public static function origin( $url ): string {
		if ( ! is_string( $url ) || strlen( $url ) > 2048 || preg_match( '/[\x00-\x20\\\\]/', $url ) ) { return ''; }
		$p = wp_parse_url( $url );
		if ( ! is_array( $p ) || 'https' !== ( $p['scheme'] ?? '' ) || empty( $p['host'] ) || isset( $p['user'] ) || isset( $p['pass'] ) || isset( $p['fragment'] ) ) { return ''; }
		if ( ! filter_var( $p['host'], FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME ) && ! filter_var( trim( $p['host'], '[]' ), FILTER_VALIDATE_IP ) ) { return ''; }
		return 'https://' . strtolower( $p['host'] ) . ( isset( $p['port'] ) ? ':' . $p['port'] : '' );
	}
	/**
	 * Принимает URL только из серверного списка origins; не выполняет HTTP-запрос.
	 * Это проверка допуска ссылки к выдаче, не проверка существования/доступности файла.
	 */
	public static function url( $url, array $origins ): string {
		$origin = self::origin( $url );
		return '' !== $origin && in_array( $origin, $origins, true ) ? esc_url_raw( $url, array( 'https' ) ) : '';
	}
	public static function identifier( $value, int $max = 48 ): bool {
		return is_string( $value ) && strlen( $value ) <= $max && 1 === preg_match( '/^[a-z0-9][a-z0-9_-]*$/D', $value );
	}
	/**
	 * Разрешает публичные записи, стандартные страницы (page) и публичные CPT;
	 * исключает вложения, ревизии, элементы меню и внутренние типы.
	 */
	public static function public_post_type( $type ): bool {
		if ( is_string( $type ) ) { $type = get_post_type_object( $type ); }
		return $type instanceof \WP_Post_Type && $type->public && is_post_type_viewable( $type ) && ! in_array( $type->name, array( 'attachment', 'revision', 'nav_menu_item' ), true );
	}
	/**
	 * Очищает короткий административный/контактный текст.
	 * Для публичного текста действует более строгий Catalog_Reader::text с запретом URL.
	 */
	public static function text( $value, int $max ): string {
		if ( ! is_scalar( $value ) || strlen( (string) $value ) > 8192 || ! preg_match( '//u', (string) $value ) ) { return ''; }
		$value = sanitize_text_field( (string) $value );
		return function_exists( 'mb_substr' ) ? mb_substr( $value, 0, $max, 'UTF-8' ) : wp_html_excerpt( $value, $max, '' );
	}
	public static function error( string $code ): \WP_Error {
		$messages = array(
			'INVALID_INPUT' => __( 'Check the request fields and try again.', 'rowanweb-mcp-catalog' ),
			'REQUESTS_DISABLED' => __( 'Requests are currently unavailable.', 'rowanweb-mcp-catalog' ),
			'REQUEST_EXPIRED' => __( 'This request form has expired. Open a new form.', 'rowanweb-mcp-catalog' ),
			'RATE_LIMITED' => __( 'Too many requests. Please try again later.', 'rowanweb-mcp-catalog' ),
			'DELIVERY_FAILED' => __( 'The request was not accepted. No sample link was released.', 'rowanweb-mcp-catalog' ),
			'REQUEST_IN_PROGRESS' => __( 'This request is being processed. Do not submit another request.', 'rowanweb-mcp-catalog' ),
			'TEMPORARILY_UNAVAILABLE' => __( 'The service is temporarily unavailable.', 'rowanweb-mcp-catalog' ),
		);
		return new \WP_Error( $code, $messages[ $code ] ?? $messages['TEMPORARILY_UNAVAILABLE'] );
	}
	/** Read one bounded scalar/JSON field without PHP unserialisation. */
	public static function raw_meta( int $id, string $key ): string {
		$value = self::stored_meta( $id, $key );
		return ! is_serialized( $value ) ? $value : '';
	}
	/** Decode only explicitly selected ACF table data, never executable PHP objects. */
	public static function table_meta( int $id, string $key ): array {
		$raw = self::stored_meta( $id, $key );
		if ( str_starts_with( $raw, 'a:' ) && is_serialized( $raw ) ) {
			// Malformed/deep stored data is omitted; do not let parser warnings leak into MCP.
			set_error_handler( static function () { return true; } );
			try {
				// allowed_classes=false запрещает создание исходных PHP-классов/__wakeup.
				// Неполные объекты и неограниченные структуры затем отклонит plain_table.
				$table = unserialize( $raw, array( 'allowed_classes' => false, 'max_depth' => 12 ) );
			} finally { restore_error_handler(); }
		} else {
			$table = json_decode( $raw, true, 12 );
			if ( ! is_array( $table ) ) { $table = json_decode( wp_unslash( $raw ), true, 12 ); }
		}
		$budget = 2000;
		return is_array( $table ) && self::plain_table( $table, 12, $budget ) ? $table : array();
	}
	/**
	 * Отбрасывает объекты и ограничивает глубину/число узлов после декодирования.
	 * Бюджет расходуется и на повторные ссылки, поэтому циклы также завершаются отказом.
	 */
	private static function plain_table( $value, int $depth, int &$budget ): bool {
		if ( --$budget < 0 || $depth < 0 ) { return false; }
		if ( is_array( $value ) ) {
			foreach ( $value as $child ) { if ( ! self::plain_table( $child, $depth - 1, $budget ) ) { return false; } }
			return true;
		}
		return null === $value || is_scalar( $value );
	}
	/**
	 * Читает только один meta key одной записи, максимум 16 KiB, без WP-десериализации.
	 * Пустое значение и ошибка БД различаются: при SQL-сбое выбрасывается общий exception.
	 */
	private static function stored_meta( int $id, string $key ): string {
		global $wpdb;
		$previous = $wpdb->suppress_errors( true );
		try {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Bounded explicit field; bypasses unsafe automatic unserialisation and stale visibility caches.
			$value = $wpdb->get_var( $wpdb->prepare( 'SELECT meta_value FROM %i WHERE post_id = %d AND meta_key = %s AND LENGTH(meta_value) <= 16384 ORDER BY meta_id ASC LIMIT 1', $wpdb->postmeta, $id, $key ) );
			if ( '' !== $wpdb->last_error ) { throw new \RuntimeException( 'Catalogue storage unavailable.' ); }
		} finally { $wpdb->suppress_errors( $previous ); }
		return is_string( $value ) ? $value : '';
	}
	/**
	 * Безопасное чтение ограниченного набора сырых метаполей одной записи для инспектора в админке.
	 * Не вызывает maybe_unserialize и не создаёт PHP-объекты.
	 */
	public static function inspect_meta( int $id ): array {
		global $wpdb;
		$previous = $wpdb->suppress_errors( true );
		try {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Bounded admin-only field inspector for one post ID.
			$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT meta_key, meta_value FROM %i WHERE post_id = %d AND LENGTH(meta_value) <= 16384 ORDER BY meta_id ASC LIMIT 200', $wpdb->postmeta, $id ), ARRAY_A );
			if ( '' !== $wpdb->last_error ) { throw new \RuntimeException( 'Catalogue storage unavailable.' ); }
		} finally { $wpdb->suppress_errors( $previous ); }
		return is_array( $rows ) ? $rows : array();
	}
}
