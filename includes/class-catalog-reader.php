<?php
/**
 * Read-only public catalogue projection. No routes, settings writes or outbound requests.
 *
 * @package RowanWebAgentCatalog
 */

namespace RowanWeb\AgentCatalog;

defined( 'ABSPATH' ) || exit;

/**
 * Независимое от HTTP читающее ядро. Возвращает массив результата либо WP_Error.
 * Все операции работают от анонимного посетителя и заново применяют политику.
 * Общее ядро не знает формата ACF, получателя письма, MCP envelope и данных заявки.
 */
final class Catalog_Reader {

	private const BATCH_SIZE = 32;
	private const SCAN_BUDGET = 256;
	private const RESPONSE_BYTES = 65536;

	/** @var callable Trusted configuration provider; invoked for every operation. */
	private $configuration;

	/** @var callable Server-owned clock, injectable for expiry tests. */
	private $clock;

	public function __construct( ?callable $configuration = null, ?callable $clock = null ) {
		$this->configuration = $configuration ?? static function () { return array(); };
		$this->clock         = $clock ?? 'time';
	}

	/** Search only the permitted, sanitised public projection. */
	/**
	 * Ищет по публичным title + summary: регистронезависимый AND подстрок.
	 * Полная карточка нужна только get_item; поиск не загружает все атрибуты.
	 *
	 * @param array $input catalog_id, query?, limit?, cursor?, language?.
	 * @return array|\WP_Error Страница без общего total; курсор привязан к политике.
	 */
	public function search_items( array $input ) {
		$args = $this->validate_input( $input, true );
		if ( is_wp_error( $args ) ) {
			return $args;
		}
		$config = $this->catalog( $args['catalog_id'] );
		if ( is_wp_error( $config ) ) {
			return $config;
		}
		if ( '' !== $args['language'] && ! in_array( $args['language'], $config['languages'], true ) ) {
			return $this->error( 'INVALID_INPUT' );
		}
		// Даже верный курсор не подходит другому query, limit, языку или версии политики.
		$binding = hash( 'sha256', wp_json_encode( array( $args['catalog_id'], $args['query'], $args['language'], $args['limit'], $this->fingerprint( $config ) ) ) );
		$after   = 0;
		if ( '' !== $args['cursor'] ) {
			$after = $this->read_cursor( $args['cursor'], $binding );
			if ( is_wp_error( $after ) ) {
				return $after;
			}
		}
		$items = array();
		$ids   = array();
		$words = '' === $args['query'] ? array() : preg_split( '/\s+/u', $this->fold( $args['query'] ), -1, PREG_SPLIT_NO_EMPTY );
		$done  = false;
		// Keyset-проход по ID ограничен 256 кандидатами. Фильтрация выполняется
		// после публичной проекции, поэтому скрытый текст не влияет на совпадения.
		for ( $scanned = 0; $scanned < self::SCAN_BUDGET; ) {
			$batch = $this->candidates( $config['post_type'], $after );
			if ( is_wp_error( $batch ) ) {
				return $batch;
			}
			foreach ( $batch as $id ) {
				if ( $id <= $after ) {
					return $this->error( 'TEMPORARILY_UNAVAILABLE' );
				}
				$after = $id;
				++$scanned;
				$item = $this->project( $id, $args['catalog_id'], $config, false, $args['language'] );
				if ( is_wp_error( $item ) ) {
					return $item;
				}
				if ( null === $item ) {
					continue;
				}
				$haystack = $this->fold( $item['title'] . ' ' . $item['summary'] );
				foreach ( $words as $word ) {
					if ( false === strpos( $haystack, $word ) ) {
						continue 2;
					}
				}
				$item['summary'] = $this->cut( $item['summary'], 240 );
				$items[]         = $item;
				$ids[]           = $id;
				// Одна дополнительная видимая позиция доказывает has_more без total по базе.
				if ( count( $items ) > $args['limit'] ) {
					$done = true;
					break 2;
				}
			}
			if ( count( $batch ) < self::BATCH_SIZE ) {
				$done = true;
				break;
			}
		}
		if ( ! $done ) {
			// Never report an invented empty result or skip unseen matches on budget exhaustion.
			return $this->error( 'TEMPORARILY_UNAVAILABLE' );
		}
		// Курсор привяжется к последнему ОТДАННОМУ ID, не к look-ahead кандидату:
		// иначе найденная дополнительная позиция потерялась бы на следующей странице.
		$more = count( $items ) > $args['limit'];
		if ( $more ) {
			array_pop( $items );
			array_pop( $ids );
		}
		return $this->bounded( array(
			'catalog_id'  => $args['catalog_id'],
			'items'       => $items,
			'has_more'    => $more,
			'next_cursor' => $more ? $this->make_cursor( end( $ids ), $binding ) : null,
		) );
	}

	/**
	 * Повторно проверяет позицию и строит полную безопасную карточку.
	 * Недоступная запись и отсутствующая запись имеют одну внешнюю ошибку.
	 *
	 * @param array $input catalog_id и item_id в формате item_<ID>.
	 * @return array|\WP_Error
	 */
	public function get_item( array $input ) {
		$args = $this->validate_input( $input, false );
		if ( is_wp_error( $args ) ) {
			return $args;
		}
		$config = $this->catalog( $args['catalog_id'] );
		if ( is_wp_error( $config ) ) {
			return $config;
		}
		$id = $this->post_id( $args['item_id'] );
		if ( 0 === $id ) {
			return $this->error( 'ITEM_NOT_FOUND' );
		}
		$item = $this->project( $id, $args['catalog_id'], $config, true );
		if ( is_wp_error( $item ) ) {
			return $item;
		}
		return null === $item ? $this->error( 'ITEM_NOT_FOUND' ) : $this->bounded( $item );
	}

	/**
	 * Описывает действие на уровне ядра. Здесь никогда нет выдачи сэмпла
	 * или подготовки токена: этим занимается отдельный сервис Requests.
	 */
	public function get_item_action( array $input ) {
		$item = $this->get_item( $input );
		if ( is_wp_error( $item ) ) {
			return $item;
		}
		return array( 'catalog_id' => $item['catalog_id'], 'item_id' => $item['item_id'], 'action' => $item['action'] );
	}

	/**
	 * Отклоняет лишние аргументы, неверные типы и слишком длинные значения.
	 * Синтаксически допустимый ID ещё не даёт права на каталог или запись.
	 */
	private function validate_input( array $input, bool $search ) {
		$allowed = $search ? array( 'catalog_id', 'query', 'limit', 'cursor', 'language' ) : array( 'catalog_id', 'item_id' );
		if ( array_diff( array_keys( $input ), $allowed ) || ! $this->identifier( $input['catalog_id'] ?? null, 48 ) ) {
			return $this->error( 'INVALID_INPUT' );
		}
		if ( ! $search ) {
			return $this->identifier( $input['item_id'] ?? null, 64 ) ? $input : $this->error( 'INVALID_INPUT' );
		}
		$defaults = array( 'query' => '', 'limit' => 5, 'cursor' => '', 'language' => '' );
		$args     = array_merge( $defaults, $input );
		foreach ( array( 'query' => 80, 'cursor' => 512, 'language' => 24 ) as $key => $max ) {
			if ( ! is_string( $args[ $key ] ) || ! preg_match( '//u', $args[ $key ] ) || $this->length( $args[ $key ] ) > $max ) {
				return $this->error( 'INVALID_INPUT' );
			}
		}
		if ( ! is_int( $args['limit'] ) || $args['limit'] < 1 || $args['limit'] > 10 ) {
			return $this->error( 'INVALID_INPUT' );
		}
		$query = sanitize_text_field( $args['query'] );
		if ( '' !== trim( $args['query'] ) && '' === $query ) {
			return $this->error( 'INVALID_INPUT' );
		}
		$args['query'] = trim( $query );
		if ( count( preg_split( '/\s+/u', $args['query'], -1, PREG_SPLIT_NO_EMPTY ) ) > 10 ) {
			return $this->error( 'INVALID_INPUT' );
		}
		return $args;
	}

	/**
	 * Проверяет доверенную политику и публичный CPT. Даже администратор не должен
	 * случайно получить более богатую проекцию через этот гостевой сервис.
	 */
	private function catalog( string $catalog_id ) {
		if ( 0 !== get_current_user_id() ) {
			return $this->error( 'CATALOG_NOT_FOUND' );
		}
		try {
			$all = call_user_func( $this->configuration );
		} catch ( \Throwable $error ) {
			return $this->error( 'CATALOG_NOT_FOUND' );
		}
		if ( ! is_array( $all ) || ! is_array( $all['catalogs'] ?? null ) ) {
			return $this->error( 'CATALOG_NOT_FOUND' );
		}
		$config = $all['catalogs'][ $catalog_id ] ?? null;
		if ( true !== ( $all['enabled'] ?? false ) || ! is_array( $config ) || true !== ( $config['enabled'] ?? false )
			|| ! is_string( $config['post_type'] ?? null ) || ! is_callable( $config['visibility_callback'] ?? null )
			|| ! is_string( $config['policy_revision'] ?? null ) || '' === $config['policy_revision'] || strlen( $config['policy_revision'] ) > 64 ) {
			return $this->error( 'CATALOG_NOT_FOUND' );
		}
		if ( ! Support::public_post_type( $config['post_type'] ) ) {
			return $this->error( 'CATALOG_NOT_FOUND' );
		}
		$config += array( 'attributes' => array(), 'private_meta_keys' => array(), 'languages' => array(), 'language_meta_key' => '', 'action' => 'page_link', 'allowed_origins' => array() );
		if ( isset( $config['public_projection'] ) && ! is_callable( $config['public_projection'] ) ) {
			return $this->error( 'CATALOG_NOT_FOUND' );
		}
		foreach ( array( 'attributes' => 12, 'private_meta_keys' => 16, 'languages' => 32, 'allowed_origins' => 8 ) as $key => $max ) {
			if ( ! is_array( $config[ $key ] ) || count( $config[ $key ] ) > $max ) {
				return $this->error( 'CATALOG_NOT_FOUND' );
			}
		}
		if ( ! $config['allowed_origins'] || ! in_array( $config['action'], array( 'page_link', 'gated_sample' ), true ) ) {
			return $this->error( 'CATALOG_NOT_FOUND' );
		}
		foreach ( $config['allowed_origins'] as $origin ) {
			if ( ! is_string( $origin ) || $origin !== $this->origin( $origin ) ) {
				return $this->error( 'CATALOG_NOT_FOUND' );
			}
		}
		foreach ( $config['private_meta_keys'] as $key ) {
			if ( ! is_string( $key ) || ! preg_match( '/^[A-Za-z0-9_-]{1,64}$/D', $key ) ) {
				return $this->error( 'CATALOG_NOT_FOUND' );
			}
		}
		$keys = array();
		foreach ( $config['attributes'] as $field ) {
			if ( ! is_array( $field ) || ! $this->identifier( $field['key'] ?? null, 48 ) || in_array( $field['key'], $keys, true )
				|| ! is_string( $field['label'] ?? null ) || '' === $this->text( $field['label'], 80 )
				|| ! $this->public_meta_key( $field['meta_key'] ?? null, $config ) ) {
				return $this->error( 'CATALOG_NOT_FOUND' );
			}
			$keys[] = $field['key'];
		}
		foreach ( $config['languages'] as $language ) {
			if ( ! is_string( $language ) || ! preg_match( '/^[a-z]{2,3}(?:-[A-Za-z0-9]{2,8})?$/D', $language ) ) {
				return $this->error( 'CATALOG_NOT_FOUND' );
			}
		}
		if ( $config['languages'] && ! $this->public_meta_key( $config['language_meta_key'], $config ) ) {
			return $this->error( 'CATALOG_NOT_FOUND' );
		}
		return $config;
	}

	private function public_meta_key( $key, array $config ): bool {
		return is_string( $key ) && 1 === preg_match( '/^[A-Za-z][A-Za-z0-9_-]{0,63}$/D', $key )
			&& ! is_protected_meta( $key, 'post' ) && ! in_array( $key, $config['private_meta_keys'], true );
	}

	/** Bounded keyset query; only this query receives our prepared ID predicate. */
	private function candidates( string $post_type, int $after ) {
		global $wpdb;
		$query = new \WP_Query();
		$previous_suppression = $wpdb->suppress_errors( true );
		$where = static function ( $sql, $current ) use ( $query, $after, $wpdb ) {
			if ( $current === $query ) {
				$sql .= $wpdb->prepare( ' AND %i.%i > %d', $wpdb->posts, 'ID', $after );
			}
			return $sql;
		};
		// Фильтр адресован ровно объекту этого WP_Query и снимается в finally.
		// Поиск не меняет SQL остальных запросов сайта.
		add_filter( 'posts_where', $where, 10, 2 );
		try {
			$ids = $query->query( array(
				'post_type' => $post_type, 'post_status' => 'publish', 'has_password' => false,
				'posts_per_page' => self::BATCH_SIZE, 'orderby' => 'ID', 'order' => 'ASC',
				'fields' => 'ids', 'no_found_rows' => true, 'ignore_sticky_posts' => true,
				'cache_results' => false, 'update_post_meta_cache' => false, 'update_post_term_cache' => false,
				'lang' => '',
			) );
			if ( '' !== $wpdb->last_error || ! is_array( $ids ) ) {
				return $this->error( 'TEMPORARILY_UNAVAILABLE' );
			}
			return array_map( 'intval', $ids );
		} catch ( \Throwable $error ) {
			return $this->error( 'TEMPORARILY_UNAVAILABLE' );
		} finally {
			remove_filter( 'posts_where', $where, 10 );
			$wpdb->suppress_errors( $previous_suppression );
		}
	}

	/**
	 * Строит одну публичную проекцию только после проверки видимости.
	 *
	 * @return array|\WP_Error|null null означает скрытую/непригодную позицию;
	 * ошибка означает невозможность достоверно прочитать данные, её нельзя
	 * тихо превратить в отсутствие результата.
	 */
	private function project( int $id, string $catalog_id, array $config, bool $full, string $language = '' ) {
		global $wpdb;
		$previous_suppression = $wpdb->suppress_errors( true );
		try {
			$post = get_post( $id );
		} catch ( \Throwable $error ) {
			return $this->error( 'TEMPORARILY_UNAVAILABLE' );
		} finally {
			$wpdb->suppress_errors( $previous_suppression );
		}
		if ( ! $post && '' !== $wpdb->last_error ) {
			return $this->error( 'TEMPORARILY_UNAVAILABLE' );
		}
		if ( ! $post || $post->post_type !== $config['post_type'] || 'publish' !== $post->post_status
			|| '' !== $post->post_password || ! is_post_publicly_viewable( $post ) ) {
			return null;
		}
		try {
			if ( true !== call_user_func( $config['visibility_callback'], $post ) ) {
				return null;
			}
		} catch ( \Throwable $error ) {
			return null;
		}
		$keys = $config['private_meta_keys'];
		if ( '' !== $language ) {
			$keys[] = $config['language_meta_key'];
		}
		if ( $full ) {
			$keys = array_merge( $keys, array_column( $config['attributes'], 'meta_key' ) );
		}
		$meta = $this->scalar_meta( $id, $keys );
		if ( null === $meta ) {
			return $this->error( 'TEMPORARILY_UNAVAILABLE' );
		}
		if ( '' !== $language && ( $meta[ $config['language_meta_key'] ] ?? null ) !== $language ) {
			return null;
		}
		$title = $this->text( $post->post_title, 200 );
		try {
			$url = get_permalink( $post );
		} catch ( \Throwable $error ) {
			return null;
		}
		if ( '' === $title || ! is_string( $url ) || strlen( $url ) > 2048 || ! in_array( $this->origin( $url ), $config['allowed_origins'], true ) ) {
			return null;
		}
		foreach ( $config['private_meta_keys'] as $key ) {
			if ( ! empty( $meta[ $key ] ) && false !== strpos( rawurldecode( $url ), $meta[ $key ] ) ) {
				return null;
			}
		}
		$url = esc_url_raw( $url, array( 'https' ) );
		if ( '' === $url || ! in_array( $this->origin( $url ), $config['allowed_origins'], true ) ) {
			return null;
		}
		// Маппинг вызывается ПОСЛЕ visibility: даже чтение выбранных атрибутов
		// закрытой записи не должно становиться обходным каналом доступа.
		$projection = array();
		if ( isset( $config['public_projection'] ) ) {
			try {
				$projection = call_user_func( $config['public_projection'], $post, $full );
			} catch ( \Throwable $error ) {
				return $this->error( 'TEMPORARILY_UNAVAILABLE' );
			}
			if ( ! is_array( $projection ) ) {
				return $this->error( 'TEMPORARILY_UNAVAILABLE' );
			}
		}
		$item = array( 'item_id' => 'item_' . $id, 'title' => $title, 'summary' => $this->text( $projection['summary'] ?? $post->post_excerpt, 600 ), 'page_url' => $url );
		if ( ! $full ) {
			return $item;
		}
		$item['catalog_id'] = $catalog_id;
		$item['attributes'] = array();
		foreach ( $config['attributes'] as $field ) {
			$value = $this->text( $meta[ $field['meta_key'] ] ?? '', 256 );
			if ( '' !== $value ) {
				$item['attributes'][] = array( 'key' => $field['key'], 'label' => $this->text( $field['label'], 80 ), 'value' => $value );
			}
		}
		$keys = array_column( $item['attributes'], 'key' );
		$extra = $projection['attributes'] ?? array();
		if ( is_array( $extra ) ) {
			foreach ( array_slice( $extra, 0, 12 ) as $field ) {
				if ( count( $item['attributes'] ) >= 12 || ! is_array( $field ) || ! $this->identifier( $field['key'] ?? null, 48 ) || in_array( $field['key'], $keys, true ) ) {
					continue;
				}
				$label = $this->text( $field['label'] ?? '', 80 );
				$value = $this->text( $field['value'] ?? '', 1000 );
				if ( '' !== $label && '' !== $value ) {
					$item['attributes'][] = array( 'key' => $field['key'], 'label' => $label, 'value' => $value );
					$keys[] = $field['key'];
				}
			}
		}
		// gated_sample — описание потребности в заявке. Адрес файла и готовность
		// доставки сюда намеренно не входят; они проверяются отдельной операцией.
		$item['action'] = 'gated_sample' === $config['action']
			? array( 'type' => 'gated_sample', 'label' => __( 'Request a sample', 'rowanweb-mcp-catalog' ), 'requires_request' => true, 'request_enabled' => false )
			: array( 'type' => 'page_link', 'label' => __( 'View on website', 'rowanweb-mcp-catalog' ), 'url' => $item['page_url'] );
		return $item;
	}

	/** Fetch only configured keys, without unserialising objects or nested ACF data. */
	private function scalar_meta( int $id, array $keys ): ?array {
		global $wpdb;
		$keys = array_values( array_unique( $keys ) );
		if ( ! $keys ) {
			return array();
		}
		$placeholders = implode( ',', array_fill( 0, count( $keys ), '%s' ) );
		$previous_suppression = $wpdb->suppress_errors( true );
		try {
			// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The interpolated fragment contains only generated %s placeholders; all identifiers and values use this prepare().
			$rows = $wpdb->get_results( $wpdb->prepare(
				"SELECT meta_key, meta_value FROM %i WHERE post_id = %d AND meta_key IN ($placeholders) AND LENGTH(meta_value) <= 8192 ORDER BY meta_id ASC LIMIT 64",
				array_merge( array( $wpdb->postmeta, $id ), $keys )
			), ARRAY_A );
			// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		} catch ( \Throwable $error ) {
			return null;
		} finally {
			$wpdb->suppress_errors( $previous_suppression );
		}
		if ( '' !== $wpdb->last_error || ! is_array( $rows ) ) {
			return null;
		}
		$values = array();
		foreach ( $rows as $row ) {
			if ( ! array_key_exists( $row['meta_key'], $values ) ) {
				$values[ $row['meta_key'] ] = is_serialized( $row['meta_value'] ) ? '' : $row['meta_value'];
			}
		}
		return $values;
	}

	/** Conservative scalar text projection; URLs/contacts/shortcode payloads are omitted. */
	private function text( $raw, int $max ): string {
		if ( ! is_scalar( $raw ) || strlen( (string) $raw ) > 8192 || ! preg_match( '//u', (string) $raw ) ) {
			return '';
		}
		// Консервативный текстовый канал: сначала раскрываем обычные кодировки,
		// затем целиком опускаем поле с URL/контактами/shortcode. HTML не исполняется.
		$text = html_entity_decode( (string) $raw, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		for ( $i = 0; $i < 2; ++$i ) {
			$text = rawurldecode( $text );
		}
		$text = str_replace( array( "\r", "\n", "\t" ), ' ', $text );
		$text = preg_replace( '/\p{C}/u', '', $text );
		if ( null === $text || preg_match( '~(?:(?:https?|ftp|file|mailto|data|javascript)\s*:|[a-z][a-z0-9+.-]*\s*://|//|www\.|[\w.%+-]+@[\w.-]+\.[a-z]{2,}|\b[a-z0-9-]+\.(?:[a-z]{2,})(?:[/\s?#]|$))~iu', $text ) ) {
			return '';
		}
		// Do not execute shortcodes; discard the entire field containing one.
		if ( preg_match( '/\[\/?[A-Za-z][^\]]*\]/u', $text ) ) {
			return '';
		}
		return $this->cut( sanitize_text_field( wp_strip_all_tags( $text ) ), $max );
	}

	private function origin( string $url ): string {
		$parts = wp_parse_url( $url );
		if ( ! is_array( $parts ) || 'https' !== ( $parts['scheme'] ?? '' ) || empty( $parts['host'] ) || isset( $parts['user'] ) || isset( $parts['pass'] ) || isset( $parts['fragment'] ) ) {
			return '';
		}
		return 'https://' . strtolower( $parts['host'] ) . ( isset( $parts['port'] ) ? ':' . $parts['port'] : '' );
	}

	/**
	 * Callbacks не сериализуются. Изменения их политики должны отражаться
	 * в policy_revision, иначе старый подписанный курсор нельзя отличить от нового.
	 */
	private function fingerprint( array $config ): string {
		unset( $config['visibility_callback'], $config['public_projection'] );
		return hash( 'sha256', wp_json_encode( $config ) );
	}

	/**
	 * Подписывает версию, последний выданный ID, срок и отпечаток запроса.
	 * Курсор открыт для чтения: HMAC защищает целостность, а не шифрует данные.
	 */
	private function make_cursor( int $after, string $binding ): string {
		$body = rtrim( strtr( base64_encode( wp_json_encode( array( 'v' => 1, 'a' => $after, 'e' => call_user_func( $this->clock ) + 900, 'b' => $binding ) ) ), '+/', '-_' ), '=' );
		return $body . '.' . hash_hmac( 'sha256', 'rwac-cursor-v1:' . $body, wp_salt( 'auth' ) );
	}

	/**
	 * Сначала проверяет HMAC, затем поля и срок. Курсор не заменяет
	 * повторную проверку статуса/пароля/visibility_callback каждой записи.
	 */
	private function read_cursor( string $cursor, string $binding ) {
		$parts = explode( '.', $cursor );
		if ( 2 !== count( $parts ) || ! preg_match( '/^[A-Za-z0-9_-]+$/D', $parts[0] )
			|| ! hash_equals( hash_hmac( 'sha256', 'rwac-cursor-v1:' . $parts[0], wp_salt( 'auth' ) ), $parts[1] ) ) {
			return $this->error( 'INVALID_CURSOR' );
		}
		$data = json_decode( base64_decode( strtr( $parts[0], '-_', '+/' ), true ), true, 8 );
		if ( ! is_array( $data ) || 1 !== ( $data['v'] ?? null ) || ! is_int( $data['a'] ?? null ) || $data['a'] < 1
			|| ! is_int( $data['e'] ?? null ) || $data['e'] <= call_user_func( $this->clock ) || ( $data['b'] ?? null ) !== $binding ) {
			return $this->error( 'INVALID_CURSOR' );
		}
		return $data['a'];
	}

	/**
	 * Проверяет диапазон до приведения к int, чтобы переполнение не стало чужим ID.
	 */
	private function post_id( string $id ): int {
		if ( ! preg_match( '/^item_([1-9][0-9]*)$/D', $id, $match ) || strlen( $match[1] ) > strlen( (string) PHP_INT_MAX )
			|| ( strlen( $match[1] ) === strlen( (string) PHP_INT_MAX ) && strcmp( $match[1], (string) PHP_INT_MAX ) > 0 ) ) {
			return 0;
		}
		return (int) $match[1];
	}

	private function identifier( $value, int $max ): bool {
		return is_string( $value ) && strlen( $value ) <= $max && 1 === preg_match( '/^[a-z0-9][a-z0-9_-]*$/D', $value );
	}

	private function bounded( array $data ) {
		$json = wp_json_encode( $data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
		return false === $json || strlen( $json ) > self::RESPONSE_BYTES ? $this->error( 'TEMPORARILY_UNAVAILABLE' ) : $data;
	}

	private function length( string $text ): int {
		return function_exists( 'mb_strlen' ) ? mb_strlen( $text, 'UTF-8' ) : strlen( $text );
	}

	private function cut( string $text, int $max ): string {
		return function_exists( 'mb_substr' ) ? mb_substr( $text, 0, $max, 'UTF-8' ) : wp_html_excerpt( $text, $max, '' );
	}

	private function fold( string $text ): string {
		return function_exists( 'mb_strtolower' ) ? mb_strtolower( $text, 'UTF-8' ) : strtolower( $text );
	}

	private function error( string $code ): \WP_Error {
		$messages = array(
			'INVALID_INPUT' => __( 'Invalid catalogue request.', 'rowanweb-mcp-catalog' ),
			'CATALOG_NOT_FOUND' => __( 'Catalogue unavailable.', 'rowanweb-mcp-catalog' ),
			'ITEM_NOT_FOUND' => __( 'Item unavailable.', 'rowanweb-mcp-catalog' ),
			'INVALID_CURSOR' => __( 'Search cursor unavailable. Start a new search.', 'rowanweb-mcp-catalog' ),
			'TEMPORARILY_UNAVAILABLE' => __( 'Catalogue temporarily unavailable.', 'rowanweb-mcp-catalog' ),
		);
		return new \WP_Error( $code, $messages[ $code ] );
	}
}
