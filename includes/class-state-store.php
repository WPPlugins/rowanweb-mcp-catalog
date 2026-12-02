<?php
/** Atomic quotas and request receipts. Never stores raw lead data. @package RowanWebAgentCatalog */
namespace RowanWeb\AgentCatalog;
defined( 'ABSPATH' ) || exit;

/**
 * Маленькое постоянное состояние: квоты и receipts, без контактных данных заявки.
 * Конкурентные операции опираются на уникальный ключ/атомарный SQL, не transient cache.
 * Ошибки SQL подавляются только в выводе; результат по-прежнему означает отказ.
 */
final class State_Store {
	/**
	 * Создаёт одну таблицу сайта; dbDelta используется только при активации.
	 * state_key — HMAC, value — счётчик либо status:fingerprint, expires — Unix seconds.
	 */
	public static function install(): bool {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$table = $wpdb->prefix . 'rwac_state';
		$charset = $wpdb->get_charset_collate();
		dbDelta( "CREATE TABLE $table (
			state_key char(64) NOT NULL,
			kind varchar(12) NOT NULL,
			value varchar(256) NOT NULL,
			expires bigint(20) unsigned NOT NULL,
			PRIMARY KEY  (state_key),
			KEY expires (expires)
		) $charset;" );
		return $table === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );
	}
	/**
	 * Разделяет служебные ключи контекстом и HMAC-солью сайта.
	 * Даже email в имени scope превращается в непрямой идентификатор, не хранится строкой.
	 */
	public function key( string $value ): string { return hash_hmac( 'sha256', 'rwac-state:' . $value, wp_salt( 'auth' ) ); }
	/**
	 * Атомарный счётчик фиксированного временного окна, общий для scope.
	 * Просроченное окно сбрасывается SQL-операцией; отдельный SELECT может увидеть
	 * уже больший конкурентный счётчик и консервативно отказать. Сбой БД не разрешает вызов.
	 */
	public function quota( string $scope, int $limit, int $seconds ): bool {
		global $wpdb;
		$previous = $wpdb->suppress_errors( true );
		try {
			$now = time();
			// Фиксированные окна не являются скользящим лимитом: у границы возможен всплеск.
			$expires = ( intdiv( $now, $seconds ) + 1 ) * $seconds;
			$key = $this->key( 'quota:' . $scope );
			// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- An atomic database counter must not use the object cache.
			$ok = $wpdb->query( $wpdb->prepare(
				'INSERT INTO %i (state_key, kind, value, expires) VALUES (%s, %s, %s, %d) ON DUPLICATE KEY UPDATE value = IF(expires <= %d, 1, LEAST(CAST(value AS UNSIGNED) + 1, 2147483647)), expires = IF(expires <= %d, %d, expires)',
				$wpdb->prefix . 'rwac_state', $key, 'quota', '1', $expires, $now, $now, $expires
			) );
			$value = $wpdb->get_var( $wpdb->prepare( 'SELECT value FROM %i WHERE state_key = %s AND kind = %s AND expires > %d', $wpdb->prefix . 'rwac_state', $key, 'quota', $now ) );
			// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			return false !== $ok && is_numeric( $value ) && (int) $value <= $limit;
		} finally { $wpdb->suppress_errors( $previous ); }
	}
	/**
	 * INSERT IGNORE занимает токен ровно одним обработчиком. false — либо
	 * существующий receipt, либо ошибка БД; вызывающий код обязан различить чтением receipt.
	 */
	public function claim( string $token, string $fingerprint, int $expires ): bool {
		global $wpdb;
		$previous = $wpdb->suppress_errors( true );
		try {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Unique key is the concurrency lock; no overwrite/retry after uncertain delivery.
			return 1 === $wpdb->query( $wpdb->prepare( 'INSERT IGNORE INTO %i (state_key, kind, value, expires) VALUES (%s, %s, %s, %d)', $wpdb->prefix . 'rwac_state', $this->key( 'receipt:' . $token ), 'receipt', 'processing:' . $fingerprint, $expires ) );
		} finally { $wpdb->suppress_errors( $previous ); }
	}
	/**
	 * Всегда читает свежую строку БД. Пустая строка не доказывает исправность БД;
	 * последующие quota/claim всё равно должны успешно завершиться до отправки.
	 */
	public function receipt( string $token ): string {
		global $wpdb;
		$previous = $wpdb->suppress_errors( true );
		try {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- A fresh receipt is required for concurrent duplicate submissions.
			$value = $wpdb->get_var( $wpdb->prepare( 'SELECT value FROM %i WHERE state_key = %s AND kind = %s AND expires > %d', $wpdb->prefix . 'rwac_state', $this->key( 'receipt:' . $token ), 'receipt', time() ) );
			return is_string( $value ) ? $value : '';
		} finally { $wpdb->suppress_errors( $previous ); }
	}
	/**
	 * Compare-and-swap: меняет только processing с тем же отпечатком.
	 * Не освобождает токен ни при failed, ни при неопределённом исходе доставки.
	 */
	public function finish( string $token, string $fingerprint, bool $accepted ): bool {
		global $wpdb;
		$previous = $wpdb->suppress_errors( true );
		try {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Compare-and-swap; never overwrite another request payload.
			return 1 === $wpdb->query( $wpdb->prepare( 'UPDATE %i SET value = %s WHERE state_key = %s AND value = %s', $wpdb->prefix . 'rwac_state', ( $accepted ? 'accepted:' : 'failed:' ) . $fingerprint, $this->key( 'receipt:' . $token ), 'processing:' . $fingerprint ) );
		} finally { $wpdb->suppress_errors( $previous ); }
	}
	/**
	 * Удаляет до 20 000 истёкших строк за cron-вызов.
	 * WP-Cron зависит от посещений: expires запрещает использование раньше физической очистки.
	 */
	public static function cleanup(): void {
		global $wpdb;
		$previous = $wpdb->suppress_errors( true );
		try {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Bounded expiry cleanup; no visitor or lead data.
			$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE expires <= %d LIMIT 20000', $wpdb->prefix . 'rwac_state', time() ) );
		} finally { $wpdb->suppress_errors( $previous ); }
	}
}
