<?php
/** Scoped administrator UI. All writes require capability and nonce. @package RowanWebAgentCatalog */
namespace RowanWeb\AgentCatalog;
defined( 'ABSPATH' ) || exit;

/**
 * Приватный управляющий интерфейс: manage_options + nonce rwac_admin для AJAX.
 * Настройки никогда не передаются в публичную MCP-карточку через этот объект.
 * Крупная разметка в render — статическая оболочка; повторители создаёт admin.js.
 */
final class Admin {
	private $plugin;
	private $hook;
	public function __construct( Plugin $plugin ) { $this->plugin = $plugin; }
	/**
	 * Регистрирует только авторизованные wp_ajax handlers, без nopriv вариантов.
	 */
	public function register(): void {
		add_action( 'admin_menu', array( $this, 'menu' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'assets' ) );
		add_action( 'wp_ajax_rwac_save', array( $this, 'save' ) );
		add_action( 'wp_ajax_rwac_preview', array( $this, 'preview' ) );
		add_action( 'wp_ajax_rwac_inspect', array( $this, 'inspect' ) );
	}
	public function menu(): void { $this->hook = add_options_page( __( 'Agent Catalog', 'rowanweb-mcp-catalog' ), __( 'Agent Catalog', 'rowanweb-mcp-catalog' ), 'manage_options', 'rowanweb-agent-catalog', array( $this, 'render' ) ); }
	/**
	 * Подключает CSS/JS только на экране этого плагина.
	 * wp_localize_script передаёт очищенные настройки в админский браузер, не во внешний AI-хост.
	 */
	public function assets( string $hook ): void {
		if ( $hook !== $this->hook ) { return; }
		wp_enqueue_style( 'rwac-admin', plugins_url( 'assets/css/admin.css', RWAC_FILE ), array(), RWAC_VERSION );
		wp_enqueue_script( 'rwac-admin', plugins_url( 'assets/js/admin.js', RWAC_FILE ), array(), RWAC_VERSION, true );
		$types = get_post_types( array( 'public' => true ), 'objects' );
		$public = array();
		foreach ( $types as $type ) { if ( Support::public_post_type( $type ) ) { $public[] = array( 'value' => $type->name, 'label' => $type->labels->singular_name ); } }
		wp_localize_script( 'rwac-admin', 'rwacAdmin', array(
			'ajaxUrl' => admin_url( 'admin-ajax.php' ), 'nonce' => wp_create_nonce( 'rwac_admin' ), 'settings' => $this->plugin->settings->get(), 'postTypes' => $public,
			'local' => Support::local_site(),
			'i18n' => array(
				'add' => __( 'Add catalogue', 'rowanweb-mcp-catalog' ), 'remove' => __( 'Remove', 'rowanweb-mcp-catalog' ), 'cancel' => __( 'Cancel', 'rowanweb-mcp-catalog' ),
				'removeTitle' => __( 'Remove this catalogue?', 'rowanweb-mcp-catalog' ), 'removeBody' => __( 'The configuration will be removed when you save. Site posts and files are kept.', 'rowanweb-mcp-catalog' ),
				'name' => __( 'Catalogue name', 'rowanweb-mcp-catalog' ), 'id' => __( 'Catalogue ID', 'rowanweb-mcp-catalog' ), 'postType' => __( 'Post type', 'rowanweb-mcp-catalog' ),
				'enabled' => __( 'Enable this catalogue', 'rowanweb-mcp-catalog' ), 'reviewed' => __( 'I reviewed these records and fields: they are available to guests without membership restrictions.', 'rowanweb-mcp-catalog' ),
				'ids' => __( 'Approved post IDs, separated by commas', 'rowanweb-mcp-catalog' ), 'allPublished' => __( 'Include all public records of this type, including future additions', 'rowanweb-mcp-catalog' ),
				'fields' => __( 'Public card fields', 'rowanweb-mcp-catalog' ), 'addField' => __( 'Add field', 'rowanweb-mcp-catalog' ), 'key' => __( 'Field ID', 'rowanweb-mcp-catalog' ),
				'label' => __( 'Label', 'rowanweb-mcp-catalog' ), 'meta' => __( 'Meta key / ACF field name', 'rowanweb-mcp-catalog' ), 'fieldType' => __( 'Field type', 'rowanweb-mcp-catalog' ),
				'scalar' => __( 'Scalar meta value', 'rowanweb-mcp-catalog' ), 'table' => __( 'ACF table row', 'rowanweb-mcp-catalog' ), 'tableAll' => __( 'Entire ACF table', 'rowanweb-mcp-catalog' ), 'repeater' => __( 'ACF repeater row by label', 'rowanweb-mcp-catalog' ), 'repeaterTable' => __( 'ACF repeater table by label', 'rowanweb-mcp-catalog' ), 'flexible' => __( 'ACF flexible content field', 'rowanweb-mcp-catalog' ),
				'rowLabel' => __( 'Source row label', 'rowanweb-mcp-catalog' ), 'labelSubfield' => __( 'Label subfield name', 'rowanweb-mcp-catalog' ), 'valueSubfield' => __( 'Value subfield name', 'rowanweb-mcp-catalog' ),
				'summaryMeta' => __( 'Summary meta key (empty uses the post excerpt)', 'rowanweb-mcp-catalog' ), 'summaries' => __( 'Approved summaries for selected records (optional)', 'rowanweb-mcp-catalog' ),
				'action' => __( 'Card action', 'rowanweb-mcp-catalog' ), 'pageLink' => __( 'Open public page', 'rowanweb-mcp-catalog' ), 'gatedSample' => __( 'Request a sample by email', 'rowanweb-mcp-catalog' ),
				'requests' => __( 'Enable sample requests for this catalogue', 'rowanweb-mcp-catalog' ), 'recipient' => __( 'Recipient email', 'rowanweb-mcp-catalog' ),
				'emailSubject' => __( 'Email subject (optional, supports {item} and {catalogue})', 'rowanweb-mcp-catalog' ),
				'sampleKey' => __( 'Private sample URL meta key', 'rowanweb-mcp-catalog' ), 'sampleOrigins' => __( 'Additional allowed sample origins (HTTPS, one per line)', 'rowanweb-mcp-catalog' ),
				'privacy' => __( 'Privacy policy URL (HTTPS)', 'rowanweb-mcp-catalog' ), 'consent' => __( 'Consent statement shown before sending', 'rowanweb-mcp-catalog' ),
				'empty' => __( 'No catalogues configured. Click "Add catalogue" to get started.', 'rowanweb-mcp-catalog' ),
				'saving' => __( 'Saving and checking configuration…', 'rowanweb-mcp-catalog' ), 'saved' => __( 'Settings saved.', 'rowanweb-mcp-catalog' ),
				'error' => __( 'The operation failed. Check the connection and try again.', 'rowanweb-mcp-catalog' ), 'invalid' => __( 'Use a unique lowercase ID, a meta key, a label and required mapping fields.', 'rowanweb-mcp-catalog' ),
				'unsaved' => __( 'You have unsaved changes.', 'rowanweb-mcp-catalog' ), 'preview' => __( 'Preview saved catalogue', 'rowanweb-mcp-catalog' ), 'previewing' => __( 'Reading approved public fields…', 'rowanweb-mcp-catalog' ),
				'noItems' => __( 'No matching public items. Check approved IDs, status and summary.', 'rowanweb-mcp-catalog' ), 'addFirst' => __( 'Save a catalogue to preview it.', 'rowanweb-mcp-catalog' ), 'loadMore' => __( 'Load next page', 'rowanweb-mcp-catalog' ),
				'noticeLocal' => __( 'Local environment: real email delivery is blocked.', 'rowanweb-mcp-catalog' ),
				'inspectTitle' => __( 'Inspect post fields', 'rowanweb-mcp-catalog' ), 'inspectId' => __( 'Post ID to inspect', 'rowanweb-mcp-catalog' ),
				'inspectBtn' => __( 'Scan fields', 'rowanweb-mcp-catalog' ), 'inspecting' => __( 'Scanning post metadata…', 'rowanweb-mcp-catalog' ),
				'inspectReady' => __( 'Published and accessible to guests (if no membership restriction).', 'rowanweb-mcp-catalog' ),
				'inspectNotPublished' => __( 'Not published: will not appear in MCP.', 'rowanweb-mcp-catalog' ),
				'inspectPassword' => __( 'Password-protected: will not appear in MCP.', 'rowanweb-mcp-catalog' ),
				'inspectNoExcerpt' => __( 'Excerpt is empty: set a summary meta key or per-ID summary.', 'rowanweb-mcp-catalog' ),
				'inspectEmpty' => __( 'No supported fields found for this post.', 'rowanweb-mcp-catalog' ),
				'addCard' => __( '+ To card', 'rowanweb-mcp-catalog' ), 'useSummary' => __( 'As summary', 'rowanweb-mcp-catalog' ),
				'useSample' => __( 'As sample URL', 'rowanweb-mcp-catalog' ), 'sampleCandidate' => __( 'HTTPS URL candidate', 'rowanweb-mcp-catalog' ),
				'previewSampleReady' => __( 'Sample URL ready', 'rowanweb-mcp-catalog' ), 'previewSampleBlocked' => __( 'Sample URL origin not allowed', 'rowanweb-mcp-catalog' ),
				'previewSampleMissing' => __( 'Sample URL not found', 'rowanweb-mcp-catalog' ), 'previewSampleDisabled' => __( 'Sample requests disabled', 'rowanweb-mcp-catalog' ),
				'copy' => __( 'Copy URL', 'rowanweb-mcp-catalog' ), 'copied' => __( 'Copied', 'rowanweb-mcp-catalog' ),
				'hintId' => __( 'Lowercase Latin slug used by MCP tools (for example, datasets or products).', 'rowanweb-mcp-catalog' ),
				'hintIds' => __( 'Leave empty if "Include all public records" is checked.', 'rowanweb-mcp-catalog' ),
				'hintSummaryMeta' => __( 'Used when the post excerpt is empty and no per-ID override is set.', 'rowanweb-mcp-catalog' ),
				'hintFields' => __( 'Tip: use "Scan fields" below to auto-fill keys and repeater subfields.', 'rowanweb-mcp-catalog' ),
				'hintSampleOrigins' => __( 'The site domain is allowed automatically. Add external CDN/storage origins only if needed.', 'rowanweb-mcp-catalog' ),
				'checkHttps' => __( 'Public HTTPS address (not a local/DDEV site)', 'rowanweb-mcp-catalog' ),
				'checkMcp' => __( 'Public MCP endpoint enabled and saved', 'rowanweb-mcp-catalog' ),
				'checkCatalog' => __( 'At least one enabled and reviewed catalogue', 'rowanweb-mcp-catalog' ),
				'checkDelivery' => __( 'Email delivery ready for sample requests', 'rowanweb-mcp-catalog' ),
				'checkDeliveryNa' => __( 'Email delivery not required (page link only)', 'rowanweb-mcp-catalog' ),
				'scopeLabel' => __( 'Which posts to publish', 'rowanweb-mcp-catalog' ),
				'scopeIds' => __( 'Only selected post IDs', 'rowanweb-mcp-catalog' ),
				'scopeAll' => __( 'All published posts of this type (template mode)', 'rowanweb-mcp-catalog' ),
				'summarySource' => __( 'Summary source', 'rowanweb-mcp-catalog' ),
				'summaryExcerpt' => __( 'Post excerpt (standard)', 'rowanweb-mcp-catalog' ),
				'summaryContent' => __( 'Post content (plain text)', 'rowanweb-mcp-catalog' ),
				'summaryScalar' => __( 'Scalar meta field', 'rowanweb-mcp-catalog' ),
				'summaryTable' => __( 'ACF table row', 'rowanweb-mcp-catalog' ),
				'summaryRowLabel' => __( 'Summary row label', 'rowanweb-mcp-catalog' ),
				'inspectColumn' => __( '1. Pick fields from a sample post', 'rowanweb-mcp-catalog' ),
				'cardColumn' => __( '2. Card template fields', 'rowanweb-mcp-catalog' ),
				'addedCard' => __( '✓ In card', 'rowanweb-mcp-catalog' ),
				'addTable' => __( '+ Entire table', 'rowanweb-mcp-catalog' ),
				'addedSummary' => __( '✓ Summary', 'rowanweb-mcp-catalog' ),
				'addedSample' => __( '✓ Sample', 'rowanweb-mcp-catalog' ),
				'groupSamples' => __( 'Sample URL candidates (HTTPS)', 'rowanweb-mcp-catalog' ),
				'groupScalars' => __( 'Simple fields', 'rowanweb-mcp-catalog' ),
				'groupTable' => __( 'Table', 'rowanweb-mcp-catalog' ),
				'groupRepeater' => __( 'Repeater', 'rowanweb-mcp-catalog' ),
				'groupRepeaterTable' => __( 'Repeater tables', 'rowanweb-mcp-catalog' ),
			),
		) );
	}
	/**
	 * Проверка capability; каждый AJAX-handler дополнительно проверяет nonce.
	 * Знание nonce само по себе не даёт manage_options.
	 */
	private function authorize(): void { if ( ! current_user_can( 'manage_options' ) ) { wp_send_json_error( array( 'message' => __( 'Access denied.', 'rowanweb-mcp-catalog' ) ), 403 ); } }
	/**
	 * Разбирает очищенный JSON из формы, нормализует настройку и проверяет
	 * связанные условия включения. Данные сохраняются целиком одной опцией;
	 * равенство после записи различает неизменённую настройку и сбой хранения.
	 */
	public function save(): void {
		$this->authorize();
		check_ajax_referer( 'rwac_admin', 'nonce' );
		$body = isset( $_POST['settings'] ) && is_string( $_POST['settings'] ) ? sanitize_textarea_field( wp_unslash( $_POST['settings'] ) ) : '';
		if ( strlen( $body ) > 131072 ) { wp_send_json_error( array( 'message' => __( 'Configuration is too large.', 'rowanweb-mcp-catalog' ) ), 400 ); }
		$raw = json_decode( $body, true, 24 );
		if ( ! is_array( $raw ) ) { wp_send_json_error( array( 'message' => __( 'Invalid configuration.', 'rowanweb-mcp-catalog' ) ), 400 ); }
		$s = Settings::sanitize( $raw );
		foreach ( $s['catalogs'] as $c ) {
			if ( $c['enabled'] && ( ! Support::public_post_type( $c['post_type'] ) || ! $c['reviewed'] || ( ! $c['all_published'] && ! $c['ids'] ) ) ) { wp_send_json_error( array( 'message' => __( 'An enabled catalogue needs a public post type, approved records and a visibility review.', 'rowanweb-mcp-catalog' ) ), 400 ); }
			if ( $c['requests_enabled'] && ( 'gated_sample' !== $c['action'] || ! is_email( $c['email'] ) || ! $c['sample_meta_key'] || ! $c['privacy_url'] || ! $c['consent_label'] ) ) { wp_send_json_error( array( 'message' => __( 'Requests need a recipient, private sample field, privacy policy and consent statement.', 'rowanweb-mcp-catalog' ) ), 400 ); }
		}
		update_option( Settings::OPTION, $s, false );
		if ( $this->plugin->settings->get() !== $s ) { wp_send_json_error( array( 'message' => __( 'Settings could not be saved. Please try again.', 'rowanweb-mcp-catalog' ) ), 500 ); }
		wp_send_json_success( array( 'settings' => $s, 'message' => __( 'Settings saved.', 'rowanweb-mcp-catalog' ) ) );
	}
	/**
	 * Проверяет сохранённую конфигурацию без публичного включения MCP.
	 * Глобальный enabled временно заменяется только в локальной копии. Видимость
	 * каталога/записей остаётся прежней; роль переключается на гостя и возвращается
	 * в finally. Это не выход администратора из аккаунта и не изменение его сессии.
	 */
	public function preview(): void {
		$this->authorize();
		check_ajax_referer( 'rwac_admin', 'nonce' );
		$id = isset( $_POST['catalog_id'] ) && is_string( $_POST['catalog_id'] ) ? sanitize_key( wp_unslash( $_POST['catalog_id'] ) ) : '';
		$query = isset( $_POST['query'] ) && is_string( $_POST['query'] ) ? sanitize_text_field( wp_unslash( $_POST['query'] ) ) : '';
		$cursor = isset( $_POST['cursor'] ) && is_string( $_POST['cursor'] ) ? sanitize_text_field( wp_unslash( $_POST['cursor'] ) ) : '';
		$raw_settings = $this->plugin->settings->get();
		$cat = $raw_settings['catalogs'][ $id ] ?? null;
		$settings = $this->plugin->settings->configuration();
		// Preview is an administrator-only operation, using exactly the same anonymous reader policy.
		$settings['enabled'] = true;
		$reader = new Catalog_Reader( static function () use ( $settings ) { return $settings; } );
		$user = get_current_user_id();
		try {
			wp_set_current_user( 0 );
			$args = array( 'catalog_id' => $id, 'query' => $query );
			if ( '' !== $cursor ) { $args['cursor'] = $cursor; }
			$result = $reader->search_items( $args );
			if ( ! is_wp_error( $result ) && ! empty( $result['items'] ) ) {
				foreach ( $result['items'] as &$item ) {
					$full = $reader->get_item( array( 'catalog_id' => $id, 'item_id' => $item['item_id'] ) );
					$item['attributes'] = ! is_wp_error( $full ) && isset( $full['attributes'] ) ? $full['attributes'] : array();
					$item['sample_status'] = $this->sample_status( $cat, $item['item_id'] );
				}
				unset( $item );
			}
		} finally { wp_set_current_user( $user ); }
		if ( is_wp_error( $result ) ) { wp_send_json_error( array( 'message' => $result->get_error_message() ), 400 ); }
		wp_send_json_success( $result );
	}
	private function sample_status( ?array $cat, string $item_id ): string {
		if ( ! $cat || 'gated_sample' !== $cat['action'] ) { return 'page_link'; }
		if ( ! $cat['requests_enabled'] || '' === $cat['sample_meta_key'] ) { return 'disabled'; }
		if ( ! preg_match( '/^item_([1-9][0-9]*)$/D', $item_id, $m ) ) { return 'missing'; }
		$raw = Support::raw_meta( (int) $m[1], $cat['sample_meta_key'] );
		if ( '' === $raw || '' === Support::origin( $raw ) ) { return 'missing'; }
		$allowed = array_filter( array_merge( array( Support::origin( home_url() ) ), $cat['sample_origins'] ) );
		return '' !== Support::url( $raw, $allowed ) ? 'ready' : 'origin_blocked';
	}
	/**
	 * Безопасный read-only инспектор метаполей одной записи для настройки маппинга в админке.
	 */
	public function inspect(): void {
		$this->authorize();
		check_ajax_referer( 'rwac_admin', 'nonce' );
		$post_id = isset( $_POST['post_id'] ) ? absint( wp_unslash( $_POST['post_id'] ) ) : 0;
		$post_type = isset( $_POST['post_type'] ) && is_string( $_POST['post_type'] ) ? sanitize_key( wp_unslash( $_POST['post_type'] ) ) : '';
		if ( ! $post_id || ! Support::public_post_type( $post_type ) ) {
			wp_send_json_error( array( 'message' => __( 'Select a public post type and a valid post ID.', 'rowanweb-mcp-catalog' ) ), 400 );
		}
		$post = get_post( $post_id );
		if ( ! $post || $post->post_type !== $post_type ) {
			wp_send_json_error( array( 'message' => __( 'Post not found in the selected post type.', 'rowanweb-mcp-catalog' ) ), 404 );
		}
		$rows = Support::inspect_meta( $post_id );
		$scalars = array();
		$tables = array();
		$repeaters_raw = array();
		$rep_tables_raw = array();
		$samples = array();
		$seen_scalar = array();
		foreach ( $rows as $row ) {
			$key = (string) ( $row['meta_key'] ?? '' );
			$val = (string) ( $row['meta_value'] ?? '' );
			if ( '' === $key || '' === $val || 'classic-editor-remember' === $key ) { continue; }
			$is_private_key = '_' === $key[0];
			$is_shortcode = 1 === preg_match( '/^\s*\[[^\]]+\]\s*$/s', $val );
			$is_structured = is_serialized( $val ) || ( '' !== $val && ( '{' === $val[0] || '[' === $val[0] ) );
			if ( ! $is_private_key && preg_match( '/^(.+)_([0-9]+)_([A-Za-z0-9][A-Za-z0-9_-]{0,63})$/', $key, $m ) && '' !== Settings::meta_key( $m[1] ) ) {
				if ( $is_structured ) {
					$table = Support::table_meta( $post_id, $key );
					$body = $table['b'] ?? $table['body'] ?? null;
					if ( is_array( $body ) && ! empty( $body ) ) {
						$items = array();
						foreach ( array_slice( $body, 0, 25 ) as $tr ) {
							$lbl = $tr[0]['c'] ?? $tr[0] ?? '';
							$v = $tr[1]['c'] ?? $tr[1] ?? '';
							if ( is_string( $lbl ) && '' !== trim( $lbl ) && is_scalar( $v ) && ! preg_match( '/^\s*\[[^\]]+\]\s*$/s', (string) $v ) ) {
								$items[] = array( 'row_label' => Support::text( $lbl, 80 ), 'sample' => Support::text( (string) $v, 100 ) );
							}
						}
						if ( $items ) { $rep_tables_raw[ $m[1] ][ (int) $m[2] ][ $m[3] ] = array( 'key' => $key, 'rows' => $items ); }
					}
				} elseif ( ! $is_shortcode ) {
					$repeaters_raw[ $m[1] ][ (int) $m[2] ][ $m[3] ] = Support::text( $val, 120 );
				}
				continue;
			}
			if ( $is_structured ) {
				if ( ! $is_private_key && '' !== Settings::meta_key( $key ) ) {
					$table = Support::table_meta( $post_id, $key );
					$body = $table['b'] ?? $table['body'] ?? null;
					if ( is_array( $body ) && ! empty( $body ) ) {
						$items = array();
						foreach ( array_slice( $body, 0, 25 ) as $tr ) {
							$lbl = $tr[0]['c'] ?? $tr[0] ?? '';
							$v = $tr[1]['c'] ?? $tr[1] ?? '';
							if ( is_string( $lbl ) && '' !== trim( $lbl ) && is_scalar( $v ) && ! preg_match( '/^\s*\[[^\]]+\]\s*$/s', (string) $v ) ) {
								$items[] = array( 'row_label' => Support::text( $lbl, 80 ), 'sample' => Support::text( (string) $v, 100 ) );
							}
						}
						if ( $items ) { $tables[] = array( 'meta_key' => $key, 'rows' => $items ); }
					}
				}
				continue;
			}
			if ( $is_shortcode ) { continue; }
			if ( '' !== Support::origin( $val ) && '' !== Settings::meta_key( $key, true ) ) {
				$samples[] = array( 'meta_key' => $key, 'sample' => Support::text( $val, 140 ) );
			}
			if ( ! $is_private_key && '' !== Settings::meta_key( $key ) && ! isset( $seen_scalar[ $key ] ) ) {
				$seen_scalar[ $key ] = true;
				$scalars[] = array( 'meta_key' => $key, 'sample' => Support::text( $val, 120 ), 'is_url' => '' !== Support::origin( $val ) );
			}
		}
		$repeater_tables = array();
		foreach ( $rep_tables_raw as $prefix => $indexes ) {
			$scalar_indexes = $repeaters_raw[ $prefix ] ?? array();
			$subkeys = array();
			foreach ( $scalar_indexes as $subs ) { foreach ( array_keys( $subs ) as $sk ) { $subkeys[ $sk ] = true; } }
			$label_sub = '';
			foreach ( array_keys( $subkeys ) as $sk ) {
				if ( preg_match( '/(text|label|name|title|filtr|heading|zagolovok)/i', $sk ) ) { $label_sub = $sk; break; }
			}
			if ( '' === $label_sub && ! empty( $subkeys ) ) { $label_sub = array_key_first( $subkeys ); }
			$table_sub = '';
			foreach ( $indexes as $subs ) { $table_sub = (string) array_key_first( $subs ); if ( '' !== $table_sub ) { break; } }
			$linked = array();
			ksort( $indexes );
			foreach ( array_slice( $indexes, 0, 25, true ) as $idx => $subs ) {
				$tbl_entry = $subs[ $table_sub ] ?? null;
				$lbl = '' !== $label_sub ? ( $scalar_indexes[ $idx ][ $label_sub ] ?? '' ) : '';
				if ( $tbl_entry && '' !== $lbl ) {
					$preview = implode( '; ', array_map( static function ( $r ) { return $r['row_label'] . ': ' . $r['sample']; }, array_slice( $tbl_entry['rows'], 0, 5 ) ) );
					if ( count( $tbl_entry['rows'] ) > 5 ) { $preview .= ' …'; }
					$linked[] = array( 'row_label' => $lbl, 'sample' => Support::text( $preview, 180 ) );
				} elseif ( $tbl_entry ) {
					$tables[] = array( 'meta_key' => $tbl_entry['key'], 'rows' => $tbl_entry['rows'] );
				}
			}
			if ( $linked && '' !== $label_sub && '' !== $table_sub ) {
				$repeater_tables[] = array( 'meta_key' => $prefix, 'label_subfield' => $label_sub, 'value_subfield' => $table_sub, 'rows' => $linked );
			}
		}
		$repeaters = array();
		foreach ( $repeaters_raw as $prefix => $indexes ) {
			if ( isset( $rep_tables_raw[ $prefix ] ) ) { continue; }
			$subkeys = array();
			foreach ( $indexes as $subs ) { foreach ( array_keys( $subs ) as $sk ) { $subkeys[ $sk ] = true; } }
			$sublist = array_keys( $subkeys );
			if ( count( $sublist ) < 2 ) { continue; }
			$label_sub = $sublist[0];
			$value_sub = $sublist[1];
			foreach ( $sublist as $sk ) {
				if ( preg_match( '/(text|label|name|title)/i', $sk ) ) { $label_sub = $sk; break; }
			}
			foreach ( $sublist as $sk ) {
				if ( $sk !== $label_sub ) { $value_sub = $sk; break; }
			}
			$items = array();
			ksort( $indexes );
			foreach ( array_slice( $indexes, 0, 25 ) as $subs ) {
				if ( isset( $subs[ $label_sub ], $subs[ $value_sub ] ) && '' !== $subs[ $label_sub ] ) {
					$items[] = array( 'row_label' => $subs[ $label_sub ], 'sample' => $subs[ $value_sub ] );
				}
			}
			if ( $items ) {
				$repeaters[] = array( 'meta_key' => $prefix, 'label_subfield' => $label_sub, 'value_subfield' => $value_sub, 'subfields' => $sublist, 'rows' => $items );
			}
		}
		wp_send_json_success( array(
			'post' => array(
				'id' => $post->ID,
				'title' => Support::text( get_the_title( $post ), 120 ),
				'status' => $post->post_status,
				'has_password' => '' !== $post->post_password,
				'has_excerpt' => '' !== trim( (string) $post->post_excerpt ),
			),
			'scalars' => array_slice( $scalars, 0, 40 ),
			'tables' => array_slice( $tables, 0, 20 ),
			'repeater_tables' => array_slice( $repeater_tables, 0, 20 ),
			'repeaters' => array_slice( $repeaters, 0, 20 ),
			'samples' => array_slice( $samples, 0, 15 ),
		) );
	}
	/**
	 * Выводит только оболочку собственной страницы. Тексты/атрибуты экранируются
	 * по месту вывода; HTML, полученный из карточек, не используется как разметка.
	 */
	public function render(): void {
		if ( ! current_user_can( 'manage_options' ) ) { return; }
		$s = $this->plugin->settings->get();
		?>
		<div class="wrap rwac">
			<div class="rwac-head"><span class="dashicons dashicons-networking" aria-hidden="true"></span><h1>RowanWeb Agent Catalog</h1><span class="rwac-chip">0.1.0 · <?php esc_html_e( 'Local MVP', 'rowanweb-mcp-catalog' ); ?></span></div>
			<p class="rwac-intro"><?php esc_html_e( 'Let visitors find approved catalogue items and request a sample from an AI assistant.', 'rowanweb-mcp-catalog' ); ?></p>
			<nav class="rwac-tabs" aria-label="<?php esc_attr_e( 'Plugin sections', 'rowanweb-mcp-catalog' ); ?>">
				<button type="button" data-tab="overview" aria-selected="true"><?php esc_html_e( 'Connection', 'rowanweb-mcp-catalog' ); ?></button>
				<button type="button" data-tab="catalogs" aria-selected="false"><?php esc_html_e( 'Catalogues', 'rowanweb-mcp-catalog' ); ?> <span data-tab-count class="rwac-count" <?php echo ! count( $s['catalogs'] ) ? 'hidden' : ''; ?>><?php echo esc_html( count( $s['catalogs'] ) ); ?></span></button>
				<button type="button" data-tab="preview" aria-selected="false"><?php esc_html_e( 'Preview', 'rowanweb-mcp-catalog' ); ?></button>
			</nav>
			<form id="rwac-settings">
			<section class="rwac-panel" data-panel="overview">
				<div class="rwac-card rwac-hero"><div><h2><?php esc_html_e( 'Publish only what you approve', 'rowanweb-mcp-catalog' ); ?></h2><p><?php esc_html_e( 'Start with a small catalogue. Review public fields, preview the results, then enable the connection.', 'rowanweb-mcp-catalog' ); ?></p></div><span id="rwac-endpoint-status" class="rwac-pill"></span></div>
				<div class="rwac-card rwac-setting"><h2><?php esc_html_e( 'Readiness checklist', 'rowanweb-mcp-catalog' ); ?></h2><ul id="rwac-checklist" class="rwac-checklist"></ul></div>
				<div class="rwac-two">
					<div class="rwac-card rwac-setting"><h2><?php esc_html_e( 'MCP connection', 'rowanweb-mcp-catalog' ); ?></h2><p class="rwac-muted"><?php esc_html_e( 'No account credentials are shared with the assistant. Only this plugin’s public catalogue tools are available.', 'rowanweb-mcp-catalog' ); ?></p><label><input id="rwac-enabled" type="checkbox"> <?php esc_html_e( 'Enable public MCP endpoint', 'rowanweb-mcp-catalog' ); ?></label><label for="rwac-endpoint"><?php esc_html_e( 'Connection URL', 'rowanweb-mcp-catalog' ); ?></label><div class="rwac-copy-row"><input id="rwac-endpoint" type="url" readonly value="<?php echo esc_url( rest_url( 'rwac/v1/mcp' ) ); ?>"><button type="button" class="button" id="rwac-copy-url"><?php esc_html_e( 'Copy URL', 'rowanweb-mcp-catalog' ); ?></button></div><p class="rwac-muted"><?php esc_html_e( 'An external AI client needs a reachable HTTPS address. Local DDEV addresses are for local testing.', 'rowanweb-mcp-catalog' ); ?></p></div>
					<div class="rwac-card rwac-setting"><h2><?php esc_html_e( 'Email requests', 'rowanweb-mcp-catalog' ); ?></h2><p class="rwac-muted"><?php esc_html_e( 'The recipient and sample field are set per catalogue. Name, email and privacy consent are required. Company and message are optional.', 'rowanweb-mcp-catalog' ); ?></p><label><input id="rwac-delivery-enabled" type="checkbox"> <?php esc_html_e( 'Allow real email delivery and sample release', 'rowanweb-mcp-catalog' ); ?></label><p class="rwac-muted"><?php esc_html_e( 'A successful send means the mail system accepted the message; inbox arrival is not guaranteed.', 'rowanweb-mcp-catalog' ); ?></p><?php if ( Support::local_site() ) : ?><p class="rwac-notice rwac-notice--warn"><?php esc_html_e( 'Local environment: real email delivery is blocked.', 'rowanweb-mcp-catalog' ); ?></p><?php endif; ?></div>
				</div>
				<div class="rwac-card rwac-setting"><h2><?php esc_html_e( 'Allowed browser origins', 'rowanweb-mcp-catalog' ); ?></h2><p class="rwac-muted"><?php esc_html_e( 'The site origin is already allowed. Add exact HTTPS origins only if your client needs them. Server connections without Origin are supported.', 'rowanweb-mcp-catalog' ); ?></p><label for="rwac-origins"><?php esc_html_e( 'Additional origins, one per line', 'rowanweb-mcp-catalog' ); ?></label><textarea id="rwac-origins" rows="3" placeholder="https://example.com"></textarea></div>
			</section>
			<section class="rwac-panel" data-panel="catalogs" hidden><div class="rwac-toolbar"><p class="rwac-muted"><?php esc_html_e( 'Each catalogue has its own records, public fields and email action.', 'rowanweb-mcp-catalog' ); ?></p><button type="button" class="button button-primary" id="rwac-add"><?php esc_html_e( 'Add catalogue', 'rowanweb-mcp-catalog' ); ?></button></div><div id="rwac-catalogs"></div></section>
			<section class="rwac-panel" data-panel="preview" hidden><div class="rwac-card rwac-setting"><h2><?php esc_html_e( 'Try the saved catalogue', 'rowanweb-mcp-catalog' ); ?></h2><p class="rwac-muted"><?php esc_html_e( 'Preview checks the same anonymous visibility and field rules as MCP. It does not send email or expose sample URLs.', 'rowanweb-mcp-catalog' ); ?></p><label for="rwac-preview-catalog"><?php esc_html_e( 'Catalogue', 'rowanweb-mcp-catalog' ); ?></label><select id="rwac-preview-catalog"></select><label for="rwac-query"><?php esc_html_e( 'Search words', 'rowanweb-mcp-catalog' ); ?></label><input id="rwac-query" type="search" maxlength="80"><button type="button" class="button button-primary" id="rwac-preview"><?php esc_html_e( 'Search catalogue', 'rowanweb-mcp-catalog' ); ?></button></div><div id="rwac-preview-result" aria-live="polite"></div></section>
			<div class="rwac-savebar"><button type="submit" class="button button-primary" id="rwac-save" disabled><?php esc_html_e( 'Save settings', 'rowanweb-mcp-catalog' ); ?></button><span id="rwac-dirty" class="rwac-muted"></span></div>
			</form><div id="rwac-result" aria-live="polite"></div>
		</div>
		<?php
	}
}
