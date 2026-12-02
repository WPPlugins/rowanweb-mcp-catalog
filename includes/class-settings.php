<?php
/** Administrator-owned configuration and public field mapping. @package RowanWebAgentCatalog */
namespace RowanWeb\AgentCatalog;
defined( 'ABSPATH' ) || exit;

/**
 * Настройки администратора и преобразование их в доверенную политику чтения.
 * В БД хранятся обычные значения, а callbacks создаются только нашим PHP-кодом.
 * Ни аргументы MCP, ни сохранённая строка не превращаются в имя исполняемой функции.
 */
final class Settings {
	public const OPTION = 'rwac_settings';
	/**
	 * Безопасное начальное состояние: нет каталогов, MCP и доставка выключены.
	 */
	public static function defaults(): array {
		return array( 'enabled' => false, 'delivery_enabled' => false, 'origins' => array(), 'catalogs' => array() );
	}
	/**
	 * Повторно нормализует сохранённую опцию; одного старого объекта конфигурации
	 * недостаточно, чтобы пережить выключение каталога или смену его маппинга.
	 */
	public function get(): array { return self::sanitize( get_option( self::OPTION, array() ) ); }
	/**
	 * Принимает список из textarea либо массив; вложенные значения не становятся строками.
	 */
	public static function lines( $value ): array {
		if ( is_string( $value ) ) { $value = preg_split( '/[\r\n,]+/', $value ); }
		return is_array( $value ) ? array_values( array_filter( array_map( static function ( $v ) { return is_scalar( $v ) ? trim( (string) $v ) : ''; }, $value ), 'strlen' ) ) : array();
	}
	/**
	 * Принимает только точный HTTPS origin без пути, query и учётных данных.
	 * Это allowlist для проверки/выдачи URL, а не список адресов для HTTP-запросов.
	 */
	public static function origins( $value ): array {
		$out = array();
		foreach ( self::lines( $value ) as $url ) {
			$origin = Support::origin( $url );
			if ( '' !== $origin && $origin === rtrim( $url, '/' ) && ! in_array( $origin, $out, true ) ) { $out[] = $origin; }
		}
		return array_slice( $out, 0, 8 );
	}
	public static function meta_key( $key, bool $private = false ): string {
		return is_string( $key ) && preg_match( $private ? '/^[A-Za-z_][A-Za-z0-9_-]{0,63}$/D' : '/^[A-Za-z][A-Za-z0-9_-]{0,63}$/D', $key ) ? $key : '';
	}
	public static function subfield( $key ): string {
		return is_string( $key ) && preg_match( '/^[A-Za-z0-9][A-Za-z0-9_-]{0,63}$/D', $key ) ? $key : '';
	}
	/**
	 * Нормализует только известные поля и технические пределы, без записи в БД.
	 * Неполные отключённые каталоги допустимы как черновики настройки. Условия
	 * включения проверяет Admin::save, доступность каждой записи — Catalog_Reader.
	 */
	public static function sanitize( $raw ): array {
		$raw = is_array( $raw ) ? $raw : array();
		$out = self::defaults();
		$out['enabled'] = ! empty( $raw['enabled'] );
		$out['delivery_enabled'] = ! empty( $raw['delivery_enabled'] );
		$out['origins'] = self::origins( $raw['origins'] ?? array() );
		$catalogs = $raw['catalogs'] ?? array();
		foreach ( is_array( $catalogs ) ? $catalogs : array() as $id => $c ) {
			if ( ! is_array( $c ) ) { continue; }
			$id = $c['id'] ?? $id;
			if ( ! Support::identifier( $id ) || isset( $out['catalogs'][ $id ] ) ) { continue; }
			$c += array( 'name' => $id, 'post_type' => '', 'action' => 'page_link', 'delivery' => 'email', 'email' => '', 'email_subject' => '', 'sample_meta_key' => '', 'privacy_url' => '', 'consent_label' => '', 'summary_type' => '', 'summary_meta_key' => '', 'summary_row_label' => '' );
			$summary_meta = self::meta_key( $c['summary_meta_key'] );
			$summary_type = in_array( $c['summary_type'], array( 'excerpt', 'content', 'scalar', 'table' ), true ) ? $c['summary_type'] : ( '' !== $summary_meta ? 'scalar' : 'excerpt' );
			$clean = array(
				'id' => $id, 'name' => Support::text( $c['name'], 100 ), 'enabled' => ! empty( $c['enabled'] ),
				'reviewed' => ! empty( $c['reviewed'] ), 'all_published' => ! empty( $c['all_published'] ),
				'post_type' => sanitize_key( is_string( $c['post_type'] ) ? $c['post_type'] : '' ),
				'ids' => array_values( array_unique( array_filter( array_map( 'absint', self::lines( $c['ids'] ?? array() ) ) ) ) ),
				'action' => in_array( $c['action'], array( 'page_link', 'gated_sample' ), true ) ? $c['action'] : 'page_link',
				'delivery' => 'email', 'email' => sanitize_email( is_string( $c['email'] ) ? $c['email'] : '' ),
				'email_subject' => Support::text( $c['email_subject'], 150 ),
				'requests_enabled' => ! empty( $c['requests_enabled'] ),
				'sample_meta_key' => self::meta_key( $c['sample_meta_key'], true ),
				'summary_type' => $summary_type,
				'summary_meta_key' => in_array( $summary_type, array( 'excerpt', 'content' ), true ) ? '' : $summary_meta,
				'summary_row_label' => 'table' === $summary_type ? Support::text( $c['summary_row_label'], 80 ) : '',
				'sample_origins' => self::origins( $c['sample_origins'] ?? array() ),
				'privacy_url' => esc_url_raw( is_string( $c['privacy_url'] ) ? $c['privacy_url'] : '', array( 'https' ) ),
				'consent_label' => Support::text( $c['consent_label'], 300 ),
				'attributes' => array(), 'summaries' => array(),
			);
			if ( '' === Support::origin( $clean['privacy_url'] ) ) { $clean['privacy_url'] = ''; }
			foreach ( is_array( $c['summaries'] ?? null ) ? $c['summaries'] : array() as $post_id => $summary ) {
				if ( absint( $post_id ) && in_array( absint( $post_id ), $clean['ids'], true ) ) {
					$text = Support::text( $summary, 600 );
					if ( '' !== $text ) { $clean['summaries'][ absint( $post_id ) ] = $text; }
				}
			}
			foreach ( array_slice( is_array( $c['attributes'] ?? null ) ? $c['attributes'] : array(), 0, 12 ) as $field ) {
				if ( ! is_array( $field ) ) { continue; }
				$key = $field['key'] ?? '';
				$meta = self::meta_key( $field['meta_key'] ?? '' );
				$label = Support::text( $field['label'] ?? '', 80 );
				$type = in_array( $field['type'] ?? '', array( 'scalar', 'table', 'table_all', 'repeater', 'repeater_table', 'flexible' ), true ) ? $field['type'] : 'scalar';
				$row_label = Support::text( $field['row_label'] ?? '', 80 );
				$label_sub = self::subfield( $field['label_subfield'] ?? '' );
				$value_sub = self::subfield( $field['value_subfield'] ?? '' );
				if ( ! Support::identifier( $key ) || '' === $meta || '' === $label || $meta === $clean['sample_meta_key'] || in_array( $key, array_column( $clean['attributes'], 'key' ), true ) ) { continue; }
				if ( 'table' === $type && '' === $row_label ) { continue; }
				if ( 'flexible' === $type && ( '' === $row_label || '' === $value_sub ) ) { continue; }
				if ( in_array( $type, array( 'repeater', 'repeater_table' ), true ) && ( '' === $row_label || '' === $label_sub || '' === $value_sub ) ) { continue; }
				$clean['attributes'][] = array(
					'key' => $key, 'label' => $label, 'meta_key' => $meta, 'type' => $type,
					'row_label' => in_array( $type, array( 'scalar', 'table_all' ), true ) ? '' : $row_label,
					'label_subfield' => in_array( $type, array( 'repeater', 'repeater_table' ), true ) ? $label_sub : '',
					'value_subfield' => in_array( $type, array( 'repeater', 'repeater_table', 'flexible' ), true ) ? $value_sub : '',
				);
			}
			// Приватный источник сэмпла нельзя превратить в публичное описание настройкой.
			if ( $clean['summary_meta_key'] === $clean['sample_meta_key'] && '' !== $clean['sample_meta_key'] ) {
				$clean['summary_type'] = 'excerpt'; $clean['summary_meta_key'] = ''; $clean['summary_row_label'] = '';
			}
			if ( 'scalar' === $clean['summary_type'] && '' === $clean['summary_meta_key'] ) { $clean['summary_type'] = 'excerpt'; }
			if ( 'table' === $clean['summary_type'] && ( '' === $clean['summary_meta_key'] || '' === $clean['summary_row_label'] ) ) { $clean['summary_type'] = 'excerpt'; $clean['summary_meta_key'] = ''; $clean['summary_row_label'] = ''; }
			$out['catalogs'][ $id ] = $clean;
		}
		return $out;
	}
	/**
	 * Преобразует данные настройки в контракт Catalog_Reader.
	 * Ревизия включает весь каталог: смена выбранных записей, полей или получателя
	 * обесценивает связанные курсоры и формы. Никакой сериализованный callback не читается.
	 */
	public function configuration(): array {
		$s = $this->get();
		$config = array( 'enabled' => $s['enabled'], 'catalogs' => array() );
		$origin = Support::origin( home_url() );
		foreach ( $s['catalogs'] as $id => $c ) {
			$config['catalogs'][ $id ] = array(
				'enabled' => $c['enabled'] && $c['reviewed'], 'post_type' => $c['post_type'],
				'policy_revision' => hash( 'sha256', wp_json_encode( $c ) ), 'allowed_origins' => $origin ? array( $origin ) : array(),
				'private_meta_keys' => $c['sample_meta_key'] ? array( $c['sample_meta_key'] ) : array(), 'action' => $c['action'],
				// Фильтр может дополнительно отказать, но не расширить список выбранных ID.
				// Подтверждение reviewed не заменяет интеграцию с membership-плагином сайта.
				'visibility_callback' => static function ( $post ) use ( $c, $id ) {
					$selected = $c['all_published'] || in_array( $post->ID, $c['ids'], true );
					return $selected && true === apply_filters( 'rwac_item_is_public', true, $post, $id );
				},
				'public_projection' => function ( $post, $full ) use ( $c ) {
					$summary = $c['summaries'][ $post->ID ] ?? '';
					if ( '' === $summary ) {
						if ( 'scalar' === $c['summary_type'] && $c['summary_meta_key'] ) {
							$summary = Support::raw_meta( $post->ID, $c['summary_meta_key'] );
						} elseif ( 'table' === $c['summary_type'] && $c['summary_meta_key'] && $c['summary_row_label'] ) {
							$summary = $this->value( $post->ID, array( 'type' => 'table', 'meta_key' => $c['summary_meta_key'], 'row_label' => $c['summary_row_label'] ) );
						} elseif ( 'content' === $c['summary_type'] ) {
							$summary = wp_strip_all_tags( (string) $post->post_content );
						} else {
							$summary = $post->post_excerpt;
						}
					}
					$projection = array( 'summary' => $summary );
					if ( $full ) {
						$projection['attributes'] = array();
						foreach ( $c['attributes'] as $field ) {
							$projection['attributes'][] = array( 'key' => $field['key'], 'label' => $field['label'], 'value' => $this->value( $post->ID, $field ) );
						}
					}
					return $projection;
				},
			);
		}
		return $config;
	}
	/**
	 * Извлекает одно разрешённое значение; обход всех ACF-полей не выполняется.
	 * scalar читает строку, table выбирает одну строку по подписи, repeater —
	 * ограниченный набор пронумерованных подполей повторителя по подписи.
	 */
	private function value( int $id, array $field ): string {
		if ( 'scalar' === $field['type'] ) { return Support::raw_meta( $id, $field['meta_key'] ); }
		if ( 'repeater' === $field['type'] || 'repeater_table' === $field['type'] ) {
			// Индексы строк повторителя различаются у позиций: ищем заданное подполе подписи.
			for ( $index = 0; $index < 20; ++$index ) {
				$prefix = $field['meta_key'] . '_' . $index . '_';
				if ( strtolower( trim( Support::raw_meta( $id, $prefix . $field['label_subfield'] ) ) ) === strtolower( $field['row_label'] ) ) {
					return 'repeater_table' === $field['type']
						? $this->format_table( $id, $prefix . $field['value_subfield'] )
						: Support::raw_meta( $id, $prefix . $field['value_subfield'] );
				}
			}
			return '';
		}
		if ( 'flexible' === $field['type'] ) {
			$layouts = Support::table_meta( $id, $field['meta_key'] );
			$target  = strtolower( trim( $field['row_label'] ) );
			foreach ( array_slice( $layouts, 0, 25, true ) as $index => $layout ) {
				if ( is_int( $index ) && is_string( $layout ) && strtolower( trim( $layout ) ) === $target ) {
					$subkey = $field['meta_key'] . '_' . $index . '_' . $field['value_subfield'];
					$raw    = Support::raw_meta( $id, $subkey );
					return '' !== $raw ? $raw : $this->format_table( $id, $subkey );
				}
			}
			return '';
		}
		if ( 'table_all' === $field['type'] ) {
			return $this->format_table( $id, $field['meta_key'] );
		}
		$table = Support::table_meta( $id, $field['meta_key'] );
		$body = $table['b'] ?? $table['body'] ?? array();
		foreach ( array_slice( is_array( $body ) ? $body : array(), 0, 100 ) as $row ) {
			$label = $row[0]['c'] ?? $row[0] ?? '';
			$value = $row[1]['c'] ?? $row[1] ?? '';
			if ( is_string( $label ) && strtolower( trim( $label ) ) === strtolower( $field['row_label'] ) && is_scalar( $value ) ) { return (string) $value; }
		}
		return '';
	}
	private function format_table( int $id, string $meta_key ): string {
		$table = Support::table_meta( $id, $meta_key );
		$body = $table['b'] ?? $table['body'] ?? array();
		$pairs = array();
		foreach ( array_slice( is_array( $body ) ? $body : array(), 0, 25 ) as $row ) {
			$label = $row[0]['c'] ?? $row[0] ?? '';
			$value = $row[1]['c'] ?? $row[1] ?? '';
			if ( is_string( $label ) && '' !== trim( $label ) && is_scalar( $value ) && '' !== trim( (string) $value ) && ! preg_match( '/^\s*\[[^\]]+\]\s*$/s', (string) $value ) ) {
				$pairs[] = trim( $label ) . ': ' . trim( (string) $value );
			}
		}
		return implode( '; ', $pairs );
	}
}
