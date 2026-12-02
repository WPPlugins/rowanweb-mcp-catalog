<?php
/** Server-owned adapters; no arbitrary recipients, forms or webhooks from clients. @package RowanWebAgentCatalog */
namespace RowanWeb\AgentCatalog;
defined( 'ABSPATH' ) || exit;

/**
 * Email-адаптер без своего SMTP-клиента: использует настроенную почтовую систему WP.
 * Не хранит заявку и не подтверждает попадание письма в ящик адресата.
 */
final class Delivery {
	/**
	 * Проверяет окружение и настроенного получателя; сама ничего не отправляет.
	 */
	public function available( array $catalog ): bool {
		// Local/staging builds never send real leads, even if an imported DB has delivery enabled.
		if ( Support::local_site() ) { return false; }
		return (bool) is_email( $catalog['email'] );
	}

	/**
	 * Получает уже проверенный сервисом Requests payload и готовую публичную карточку.
	 * Аргумент sample сохраняет контракт адаптера, но URL сэмпла в письмо не включается.
	 * Получатель выбирается настройкой, Reply-To — проверенным email посетителя.
	 *
	 * @return bool Только факт принятия сообщения wp_mail(), не подтверждение inbox.
	 */
	public function send( array $catalog, array $lead, array $item, string $sample ): bool {
		if ( ! $this->available( $catalog ) ) { return false; }
		$body = implode( "\n", array(
			'Catalogue request: ' . $item['title'], 'Page: ' . $item['page_url'],
			'Name: ' . $lead['name'], 'Email: ' . $lead['email'], 'Company: ' . $lead['company'],
			'Message: ' . $lead['message'], 'Consent: yes', 'Source: ai-assistant',
			'Privacy policy: ' . $catalog['privacy_url'], 'Consent statement: ' . $catalog['consent_label'],
		) );
		$subject = '' !== ( $catalog['email_subject'] ?? '' ) ? $catalog['email_subject'] : __( 'Catalogue sample request', 'rowanweb-mcp-catalog' );
		$subject = str_replace( array( '{item}', '{catalogue}' ), array( $item['title'], $catalog['name'] ), $subject );
		$subject = Support::text( str_replace( array( "\r", "\n" ), ' ', $subject ), 150 );
		if ( '' === $subject ) { $subject = __( 'Catalogue sample request', 'rowanweb-mcp-catalog' ); }
		// Reply-to is a validated address; the recipient is exclusively administrator-owned.
		return true === wp_mail( $catalog['email'], $subject, $body, array( 'Reply-To: ' . $lead['email'] ) );
	}
}
