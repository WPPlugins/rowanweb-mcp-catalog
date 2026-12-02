<?php
/** Explicit submission, bounded abuse controls and at-most-once delivery. @package RowanWebAgentCatalog */
namespace RowanWeb\AgentCatalog;
defined( 'ABSPATH' ) || exit;

/**
 * Оркестратор заявки: конфигурация → форма → валидация → receipt → доставка → ссылка.
 * Гарантия ограничена одним токеном: автоматического повторного письма по нему нет.
 * Новый токен — другая попытка; это не exactly-once доставка email во внешнем мире.
 */
final class Requests {
	private $settings;
	private $reader;
	private $store;
	private $send;
	private $available;
	private $clock;
	/**
	 * Тесты могут передать доверенные PHP-функции отправки, готовности и времени.
	 * Публичный запрос не управляет этими зависимостями. Штатный путь использует Delivery.
	 */
	public function __construct( Settings $settings, Catalog_Reader $reader, State_Store $store, ?callable $send = null, ?callable $available = null, ?callable $clock = null ) {
		$this->settings = $settings; $this->reader = $reader; $this->store = $store;
		$adapter = new Delivery();
		$this->send = $send ?? array( $adapter, 'send' );
		$this->available = $available ?? array( $adapter, 'available' );
		$this->clock = $clock ?? 'time';
	}
	/**
	 * Проверяет все выключатели и необходимые настройки именно сейчас.
	 * Готовность email-адаптера включает запрет настоящей отправки на локальных доменах.
	 */
	private function catalog( string $id ): ?array {
		$s = $this->settings->get(); $c = $s['catalogs'][ $id ] ?? null;
		if ( ! $s['enabled'] || ! $s['delivery_enabled'] || ! $c || ! $c['enabled'] || ! $c['reviewed'] || ! $c['requests_enabled'] || 'gated_sample' !== $c['action']
			|| ! $c['sample_meta_key'] || ! $c['privacy_url'] || ! $c['consent_label'] || ! call_user_func( $this->available, $c ) ) { return null; }
		return $c;
	}
	/**
	 * Определяет, можно ли вообще показывать submit_request в списке инструментов.
	 * Проверка условий повторяется и непосредственно при вызове, одной discovery мало.
	 */
	public function enabled(): bool {
		foreach ( $this->settings->get()['catalogs'] as $id => $c ) { if ( null !== $this->catalog( $id ) ) { return true; } }
		return false;
	}
	/**
	 * Подготавливает описание формы и подписанный токен, не отправляя заявку.
	 * Токен открыт для чтения, не содержит контактов, не доказывает личность/человека.
	 * В ответе нет приватного URL, хотя его допустимость уже проверена на сервере.
	 */
	public function action( array $input ) {
		$item = $this->reader->get_item( $input );
		if ( is_wp_error( $item ) ) { return $item; }
		$out = array( 'catalog_id' => $item['catalog_id'], 'item_id' => $item['item_id'], 'action' => $item['action'] );
		$c = $this->catalog( $item['catalog_id'] );
		if ( ! $c || '' === $this->sample( $item['item_id'], $c ) ) { return $out; }
		if ( ! $this->store->quota( 'forms', 120, 3600 ) ) { return Support::error( 'RATE_LIMITED' ); }
		$now = call_user_func( $this->clock );
		// n — случайность отдельной формы; p — политика; t/e — серверное окно.
		// Подпись использует отдельный контекст rwac-request, не контекст курсоров.
		$payload = array( 'c' => $item['catalog_id'], 'i' => $item['item_id'], 'n' => bin2hex( random_bytes( 16 ) ), 't' => $now, 'e' => $now + 900, 'p' => $this->revision( $c ) );
		$body = rtrim( strtr( base64_encode( wp_json_encode( $payload ) ), '+/', '-_' ), '=' );
		$out['action']['request_enabled'] = true;
		$out['request'] = array(
			'token' => $body . '.' . hash_hmac( 'sha256', 'rwac-request:' . $body, wp_salt( 'auth' ) ),
			'expires_at' => $payload['e'], 'minimum_wait_seconds' => 3,
			'privacy_url' => $c['privacy_url'], 'consent_label' => $c['consent_label'],
			'fields' => array( 'name' => array( 'required' => true, 'max_length' => 100 ), 'email' => array( 'required' => true, 'max_length' => 254 ), 'company' => array( 'required' => false, 'max_length' => 150 ), 'message' => array( 'required' => false, 'max_length' => 1000 ) ),
		);
		return $out;
	}
	/**
	 * Обрабатывает только серверный контракт заявки.
	 * Порядок важен: проверить данные и доступ → занять токен → отправить один раз
	 * → сохранить исход → повторно проверить политику → раскрыть URL.
	 *
	 * @return array|\WP_Error accepted означает wp_mail() === true, не inbox delivery.
	 */
	public function submit( array $input ) {
		$keys = array( 'catalog_id', 'item_id', 'token', 'name', 'email', 'company', 'message', 'consent', 'website' );
		if ( array_diff( array_keys( $input ), $keys ) || true !== ( $input['consent'] ?? false ) ) { return Support::error( 'INVALID_INPUT' ); }
		foreach ( array( 'catalog_id' => 48, 'item_id' => 64, 'token' => 1024, 'name' => 100, 'email' => 254, 'company' => 150, 'message' => 1000, 'website' => 200 ) as $field => $max ) {
			$input[ $field ] = $input[ $field ] ?? '';
			if ( ! is_string( $input[ $field ] ) || strlen( $input[ $field ] ) > $max * 4 || ! preg_match( '//u', $input[ $field ] ) || ( function_exists( 'mb_strlen' ) ? mb_strlen( $input[ $field ], 'UTF-8' ) : strlen( $input[ $field ] ) ) > $max ) { return Support::error( 'INVALID_INPUT' ); }
		}
		if ( '' !== $input['website'] || ! Support::identifier( $input['catalog_id'] ) || ! Support::identifier( $input['item_id'], 64 ) ) { return Support::error( 'INVALID_INPUT' ); }
		$c = $this->catalog( $input['catalog_id'] );
		if ( ! $c ) { return Support::error( 'REQUESTS_DISABLED' ); }
		$parts = explode( '.', $input['token'] );
		if ( 2 !== count( $parts ) || ! preg_match( '/^[A-Za-z0-9_-]+$/D', $parts[0] ) || ! hash_equals( hash_hmac( 'sha256', 'rwac-request:' . $parts[0], wp_salt( 'auth' ) ), $parts[1] ) ) { return Support::error( 'REQUEST_EXPIRED' ); }
		$p = json_decode( base64_decode( strtr( $parts[0], '-_', '+/' ), true ), true, 8 );
		$now = call_user_func( $this->clock );
		if ( ! is_array( $p ) || ( $p['c'] ?? '' ) !== $input['catalog_id'] || ( $p['i'] ?? '' ) !== $input['item_id'] || ( $p['p'] ?? '' ) !== $this->revision( $c ) || ! is_int( $p['t'] ?? null ) || ! is_int( $p['e'] ?? null ) || $p['e'] <= $now || $p['t'] > $now - 3 ) { return Support::error( 'REQUEST_EXPIRED' ); }
		// Нормализованный payload одновременно идёт в письмо и в HMAC-отпечаток.
		// Принятый повтор должен совпадать по смысловым данным, а не только по токену.
		$lead = array( 'name' => Support::text( $input['name'], 100 ), 'email' => sanitize_email( $input['email'] ), 'company' => Support::text( $input['company'], 150 ), 'message' => sanitize_textarea_field( $input['message'] ) );
		if ( '' === $lead['name'] || ! is_email( $lead['email'] ) || $lead['email'] !== $input['email'] || preg_match( '/[\r\n]/', $input['name'] . $input['email'] ) ) { return Support::error( 'INVALID_INPUT' ); }
		$item = $this->reader->get_item( array( 'catalog_id' => $input['catalog_id'], 'item_id' => $input['item_id'] ) );
		if ( is_wp_error( $item ) ) { return $item; }
		$sample = $this->sample( $input['item_id'], $c );
		if ( '' === $sample ) { return Support::error( 'REQUESTS_DISABLED' ); }
		$fingerprint = $this->store->key( wp_json_encode( array( $lead, $input['catalog_id'], $input['item_id'], $sample ) ) );
		// Повтор проверяется до квот отправки: потерянный HTTP-ответ не должен
		// заставлять клиента расходовать новую попытку или посылать второе письмо.
		$receipt = $this->store->receipt( $input['token'] );
		if ( '' !== $receipt ) { return $this->duplicate( $receipt, $fingerprint, $item, $sample ); }
		if ( ! $this->store->quota( 'submissions', 30, 3600 ) || ! $this->store->quota( 'email:' . strtolower( $lead['email'] ), 3, DAY_IN_SECONDS ) ) { return Support::error( 'RATE_LIMITED' ); }
		// Между чтением receipt и claim возможна гонка. Уникальный ключ БД решает,
		// какой единственный обработчик имеет право выполнить внешний side effect.
		if ( ! $this->store->claim( $input['token'], $fingerprint, $p['e'] + DAY_IN_SECONDS ) ) {
			$receipt = $this->store->receipt( $input['token'] );
			return '' === $receipt ? Support::error( 'TEMPORARILY_UNAVAILABLE' ) : $this->duplicate( $receipt, $fingerprint, $item, $sample );
		}
		// После claim сбой считается неопределённым/неуспешным, но токен не освобождается.
		// Это сознательно предпочитает пропущенную заявку повторному письму без ведома человека.
		try { $accepted = true === call_user_func( $this->send, $c, $lead, $item, $sample ); }
		catch ( \Throwable $error ) { $accepted = false; }
		// Даже если письмо принято, при ошибке сохранения исхода не выдаём ссылку.
		// Receipt остаётся processing: повтор не выполняет доставку заново.
		if ( ! $this->store->finish( $input['token'], $fingerprint, $accepted ) ) { return Support::error( 'TEMPORARILY_UNAVAILABLE' ); }
		if ( ! $accepted ) { return Support::error( 'DELIVERY_FAILED' ); }
		// A hook is deliberately after successful delivery and is never used as evidence of success.
		do_action( 'rwac_request_submitted', $lead, $item['catalog_id'], $item['item_id'], array( 'source' => 'ai-assistant', 'delivery' => $c['delivery'] ) );
		// Recheck current visibility/settings after adapters/hooks, before releasing any URL.
		$current = $this->reader->get_item( array( 'catalog_id' => $item['catalog_id'], 'item_id' => $item['item_id'] ) );
		$current_config = $this->catalog( $item['catalog_id'] );
		return is_wp_error( $current ) || ! $current_config || $this->revision( $current_config ) !== $this->revision( $c ) || $this->sample( $item['item_id'], $current_config ) !== $sample
			? Support::error( 'REQUESTS_DISABLED' ) : $this->success( $item, $sample, false );
	}
	/**
	 * Сопоставляет receipt с полным отпечатком нормализованной заявки и сэмпла.
	 * Принятый тот же payload возвращается без письма; processing просит ждать;
	 * иной payload или failed не запускают новую отправку.
	 */
	private function duplicate( string $receipt, string $fingerprint, array $item, string $sample ) {
		if ( hash_equals( 'accepted:' . $fingerprint, $receipt ) ) { return $this->success( $item, $sample, true ); }
		if ( hash_equals( 'processing:' . $fingerprint, $receipt ) ) { return Support::error( 'REQUEST_IN_PROGRESS' ); }
		return Support::error( 'DELIVERY_FAILED' );
	}
	private function success( array $item, string $sample, bool $duplicate ): array {
		return array( 'catalog_id' => $item['catalog_id'], 'item_id' => $item['item_id'], 'status' => 'accepted', 'duplicate' => $duplicate, 'sample_url' => $sample,
			'message' => __( 'Your request was accepted by the delivery adapter. You can open the sample.', 'rowanweb-mcp-catalog' ) );
	}
	/**
	 * Читает URL из заранее выбранного приватного meta key. Пользователь
	 * передаёт ID позиции, но не путь, URL файла или получателя письма.
	 */
	private function sample( string $item_id, array $c ): string {
		if ( ! preg_match( '/^item_([1-9][0-9]*)$/D', $item_id, $match ) ) { return ''; }
		return Support::url( Support::raw_meta( (int) $match[1], $c['sample_meta_key'] ), array_merge( array( Support::origin( home_url() ) ), $c['sample_origins'] ) );
	}
	/**
	 * Изменение любой настройки каталога делает ранее выданную форму неподходящей.
	 */
	private function revision( array $c ): string { return hash( 'sha256', wp_json_encode( $c ) ); }
}
