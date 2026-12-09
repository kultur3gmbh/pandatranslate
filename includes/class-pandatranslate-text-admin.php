<?php
defined( 'ABSPATH' ) || exit;

final class PandaTranslate_Text_Admin {
	public static function boot() { add_action( 'admin_menu', array( __CLASS__, 'menu' ), 30 ); add_action( 'rest_api_init', array( __CLASS__, 'routes' ) ); }
	public static function allowed() { return current_user_can( 'manage_options' ) || current_user_can( 'pandatranslate_translate' ); }
	public static function can_publish() { return self::allowed() && ( current_user_can( 'publish_posts' ) || current_user_can( 'manage_options' ) ); }
	public static function menu() { add_submenu_page( 'pandatranslate', __( 'Translation texts', 'pandatranslate' ), __( 'Translation texts', 'pandatranslate' ), current_user_can( 'manage_options' ) ? 'manage_options' : 'pandatranslate_translate', 'pandatranslate-texts', array( __CLASS__, 'render' ) ); }
	public static function routes() {
		register_rest_route( 'pandatranslate/v1', '/texts', array(
			array( 'methods' => 'GET', 'callback' => array( __CLASS__, 'listing' ), 'permission_callback' => array( __CLASS__, 'allowed' ) ),
			array( 'methods' => 'POST', 'callback' => array( __CLASS__, 'save' ), 'permission_callback' => array( __CLASS__, 'allowed' ) ),
		) );
		register_rest_route( 'pandatranslate/v1', '/dynamic', array( 'methods' => 'POST', 'callback' => array( __CLASS__, 'capture' ), 'permission_callback' => function ( $r ) { return current_user_can( 'edit_post', absint( $r['post_id'] ) ); } ) );
		register_rest_route( 'pandatranslate/v1', '/texts/publish-drafts', array(
			'methods' => 'POST',
			'callback' => array( __CLASS__, 'publish_drafts' ),
			'permission_callback' => array( __CLASS__, 'can_publish' ),
			'args' => array(
				'language' => array( 'type' => 'string', 'required' => true ),
				'cursor' => array( 'type' => 'integer', 'minimum' => 0, 'default' => 0 ),
				'through' => array( 'type' => 'integer', 'minimum' => 0 ),
			),
		) );
	}
	public static function listing( $request ) {
		$filters = array(); foreach ( array( 'language', 'status', 'query', 'source_kind', 'source_domain', 'offset' ) as $key ) $filters[$key] = $request[$key] ?? ''; $filters['limit'] = 50;
		$repository = new PandaTranslate_Repository();
		$rows = $repository->list_rows( $filters );
		$contexts = $repository->contexts_for_keys( array_column( $rows, 'unit_key' ) );
		$javascript = (array) get_option( PandaTranslate_JavaScript_Inventory::OPTION, array() );
		foreach ( $rows as &$row ) { $entry = $javascript[$row['unit_key']] ?? null; $row['source_details'] = '';
			if ( in_array( $row['source_kind'], array( 'stored-template-text', 'stored-template-html' ), true ) ) {
				/* translators: %s: the context identifier of a stored text template. */
				$row['source_details'] = sprintf( __( 'Context: %s', 'pandatranslate' ), $row['source_domain'] );
			}
			if ( is_array( $entry ) ) {
				$context = $entry['original_context'] ?? $entry['context'];
				if ( $context ) {
					/* translators: %s: the gettext context of the source string. */
					$row['source_details'] = sprintf( __( 'Context: %s', 'pandatranslate' ), $context );
				}
				if ( isset( $entry['category'] ) ) {
					$locale = $row['target_language']; foreach ( PandaTranslate_Plugin::language_rows() as $language ) if ( $language['code'] === $row['target_language'] ) $locale = $language['locale'];
					$sample = PandaTranslate_JavaScript_Inventory::categories( $locale )[$entry['category']] ?? '';
					/* translators: 1: plural category, 2: an example number in that category. */
					$row['source_details'] .= ( $context ? ' · ' : '' ) . sprintf( __( 'Plural form: %1$s (example: %2$s)', 'pandatranslate' ), $entry['category'], $sample );
				}
			}
			$row['revision'] = PandaTranslate_Repository::revision( $row );
			$view = PandaTranslate_Template_Protector::inventory_view( $row );
			$row['source_text'] = $view['source'];
			$row['translated_text'] = $view['translation'];
			$row['editor_parts'] = $view['parts'];
			$row['post_ids'] = $contexts[ $row['unit_key'] ] ?? array();
			$row['menu_item_id'] = 'menu' === $row['source_kind'] ? absint( $row['source_domain'] ) : 0;
		}
		return rest_ensure_response( $rows );
	}
	public static function save( $request ) {
		$items = $request['items']; if ( ! is_array( $items ) || count( $items ) > 50 ) return new WP_Error( 'pandatranslate_limit', __( 'Select up to 50 translations.', 'pandatranslate' ), array( 'status' => 400 ) );
		$repo = new PandaTranslate_Repository(); $results = array();
		foreach ( $items as $item ) {
			$language = sanitize_key( $item['language'] ?? '' ); $row = $repo->find( sanitize_text_field( $item['key'] ?? '' ), $language );
			if ( ! PandaTranslate_Edition::allows_language( $language ) || ! $row || ! hash_equals( PandaTranslate_Repository::revision( $row ), (string) ( $item['revision'] ?? '' ) ) ) { $results[] = array( 'saved' => false, 'error' => __( 'The translation changed. Reload before saving.', 'pandatranslate' ) ); continue; }
			$status = sanitize_key( $item['status'] ?? $row['status'] );
			if ( ! in_array( $status, PandaTranslate_Repository::STATUSES, true ) ) { $results[] = array( 'saved' => false, 'error' => __( 'Invalid translation status.', 'pandatranslate' ) ); continue; }
			if ( 'published' === $status && ! self::can_publish() ) { $results[] = array( 'saved' => false, 'error' => __( 'Publishing permission is required.', 'pandatranslate' ) ); continue; }
			$value = isset( $item['text'] ) ? PandaTranslate_Template_Protector::restore_prepared( $item['text'], PandaTranslate_Template_Protector::prepare_row( $row ) ) : $row['translated_html'];
			$saved = self::save_validated( $repo, $row, $value, $status );
			$results[] = array( 'saved' => ! is_wp_error( $saved ), 'error' => is_wp_error( $saved ) ? $saved->get_error_message() : '' );
		}
		return rest_ensure_response( $results );
	}
	private static function save_validated( $repo, $row, $value, $status ) {
		if ( is_wp_error( $value ) ) return $value;
		if ( 'published' === $status && '' === trim( $value ) ) return new WP_Error( 'pandatranslate_empty', __( 'An empty translation cannot be published.', 'pandatranslate' ) );
		if ( ! PandaTranslate_Strings::same_placeholders( $row['source_html'], $value ) ) return new WP_Error( 'pandatranslate_placeholders', __( 'Formatting variables must remain unchanged.', 'pandatranslate' ) );
		return $repo->save_revision( $row, $value, $status );
	}
	public static function publish_drafts( $request ) {
		$language = sanitize_key( $request['language'] );
		if ( ! PandaTranslate_Edition::allows_language( $language ) ) return new WP_Error( 'pandatranslate_language', __( 'Select an active translation language.', 'pandatranslate' ), array( 'status' => 400 ) );
		$repo = new PandaTranslate_Repository();
		$cursor = (int) $request['cursor'];
		$batch = $repo->draft_batch( $language, $cursor, $request['through'] );
		if ( is_wp_error( $batch ) ) return $batch;

		$published = 0;
		$errors = array();
		foreach ( $batch['rows'] as $row ) {
			$cursor = (int) $row['id'];
			$saved = self::save_validated( $repo, $row, $row['translated_html'], 'published' );
			if ( is_wp_error( $saved ) ) {
				$error = $saved->get_error_message();
				$errors[ $error ] = ( $errors[ $error ] ?? 0 ) + 1;
			} else {
				++$published;
			}
		}
		return rest_ensure_response( array(
			'cursor' => $cursor,
			'through' => $batch['through'],
			'done' => $batch['done'],
			'published' => $published,
			'errors' => $errors,
		) );
	}
	public static function capture( $request ) {
		$post = get_post( absint( $request['post_id'] ) ); $language = sanitize_key( $request['language'] ); $text = (string) $request['source_html'];
		if ( ! $post || 'publish' !== $post->post_status || $post->post_password || ! PandaTranslate_Edition::allows_language( $language ) || strlen( $text ) > 12000 || ! trim( wp_strip_all_tags( $text ) ) ) return new WP_Error( 'pandatranslate_dynamic_invalid', __( 'The content cannot be collected.', 'pandatranslate' ), array( 'status' => 400 ) );
		// Transactional page data is never an automatic translation source, including manual dynamic capture.
		if ( function_exists( 'wc_get_page_id' ) ) foreach ( array( 'cart', 'checkout', 'myaccount' ) as $page ) if ( $post->ID === wc_get_page_id( $page ) ) return new WP_Error( 'pandatranslate_dynamic_private', __( 'Transactional content is excluded from collection.', 'pandatranslate' ), array( 'status' => 400 ) );
		$text = wp_kses( $text, PandaTranslate_Inline_Protector::allowed_html() ); $key = hash( 'sha256', 'dynamic|' . $post->ID . '|' . $text );
		$unit = array( 'key' => $key, 'source_hash' => hash( 'sha256', $text ), 'source_html' => $text, 'source_kind' => 'dynamic' ); $repo = new PandaTranslate_Repository();
		if ( ! $repo->find( $key, $language ) ) { $saved = $repo->save( $unit, $language, '', 'untranslated' ); if ( is_wp_error( $saved ) ) return $saved; }
		$repo->record_context( $key, $post->ID ); return rest_ensure_response( $unit );
	}
	public static function render() {
		if ( ! self::allowed() ) return;
		PandaTranslate_Family_UI::admin();
		wp_enqueue_script( 'pandatranslate-texts', PANDATRANSLATE_URL . 'assets/texts.js', array( 'contactpanda-admin-ui' ), PANDATRANSLATE_VERSION, true );
		$status_labels = array(
			'untranslated' => __( 'Not translated', 'pandatranslate' ),
			'automatic' => __( 'Automatically translated', 'pandatranslate' ),
			'reviewed' => __( 'Reviewed', 'pandatranslate' ),
			'published' => __( 'Published', 'pandatranslate' ),
		);
		$bulk_labels = array(
			/* translators: %s: target language code. */
			'confirm' => __( 'Publish all translation drafts for %s, including those outside the current filters? Keep this tab open until the action finishes.', 'pandatranslate' ),
			'working' => __( 'Publishing translation drafts…', 'pandatranslate' ),
			'finished' => __( 'Draft publishing complete.', 'pandatranslate' ),
			/* translators: %1$d: published drafts, %2$d: drafts that could not be published. */
			'counts' => __( '%1$d published · %2$d need review', 'pandatranslate' ),
		);
		wp_localize_script( 'pandatranslate-texts', 'PandaTranslateTexts', array( 'bulkLabels' => $bulk_labels, 'bulkUrl' => rest_url( 'pandatranslate/v1/texts/publish-drafts' ), 'url' => rest_url( 'pandatranslate/v1/texts' ), 'nonce' => wp_create_nonce( 'wp_rest' ), 'canCollect' => current_user_can( 'manage_options' ), 'canPublish' => self::can_publish(), 'statusLabels' => $status_labels, 'labels' => array( 'close' => __( 'Close', 'pandatranslate' ), 'publish' => __( 'Publish', 'pandatranslate' ), 'select' => __( 'Select', 'pandatranslate' ), 'edit' => __( 'Edit translation', 'pandatranslate' ), 'save' => __( 'Save translation', 'pandatranslate' ), 'source' => __( 'Source', 'pandatranslate' ), 'translation' => __( 'Translation', 'pandatranslate' ), 'lastError' => __( 'Last translation error', 'pandatranslate' ), 'entries' => __( 'Entries', 'pandatranslate' ), 'postIds' => __( 'Post IDs', 'pandatranslate' ), 'menuItemId' => __( 'Menu item ID', 'pandatranslate' ), 'failed' => __( 'The translation could not be saved.', 'pandatranslate' ), 'saved' => __( 'Saved.', 'pandatranslate' ), 'collect' => __( 'Collect plugin and theme texts', 'pandatranslate' ), 'resume' => __( 'Resume text collection', 'pandatranslate' ), 'pause' => __( 'Pause text collection', 'pandatranslate' ), 'collected' => __( 'Text collection completed.', 'pandatranslate' ), 'collectionProgress' => /* translators: %1$d: processed files, %2$d: total files, %3$d: newly collected texts, %4$d: errors. */
		__( 'Files: %1$d / %2$d · New texts: %3$d · Errors: %4$d', 'pandatranslate' ) ) ) );
		echo '<div class="wrap contactpanda-wrap pandatranslate-text-admin"><h1>' . esc_html__( 'Translation texts', 'pandatranslate' ) . '</h1>';
		echo '<div class="pandatranslate-text-collection" data-text-collection>';
		PandaTranslate_Stored_Templates::collect_button();
		echo '</div>';
		echo '<form data-text-filters class="pandatranslate-text-filters"><input name="query" aria-label="' . esc_attr__( 'Search translations', 'pandatranslate' ) . '" placeholder="' . esc_attr__( 'Search translations', 'pandatranslate' ) . '"><select name="language" aria-label="' . esc_attr__( 'Language', 'pandatranslate' ) . '">';
		foreach ( PandaTranslate_Plugin::language_rows() as $row ) if ( $row['code'] !== PandaTranslate_Plugin::get_settings()['source_language'] ) echo '<option value="' . esc_attr( $row['code'] ) . '" data-language-name="' . esc_attr( PandaTranslate_Features::language_name( $row['code'], false, get_user_locale() ) ) . '">' . esc_html( $row['code'] ) . '</option>';
		echo '</select><select name="status" aria-label="' . esc_attr__( 'Status', 'pandatranslate' ) . '"><option value="">' . esc_html__( 'All statuses', 'pandatranslate' ) . '</option>';
		echo '<option value="failed">' . esc_html__( 'Failed', 'pandatranslate' ) . '</option>';
		echo '<option value="drafts">' . esc_html__( 'Unpublished drafts', 'pandatranslate' ) . '</option>';
		foreach ( PandaTranslate_Repository::STATUSES as $status ) echo '<option value="' . esc_attr( $status ) . '">' . esc_html( $status_labels[$status] ) . '</option>';
		echo '</select><select name="source_kind" aria-label="' . esc_attr__( 'Content type', 'pandatranslate' ) . '"><option value="">' . esc_html__( 'All content types', 'pandatranslate' ) . '</option><option value="page">' . esc_html__( 'Page', 'pandatranslate' ) . '</option><option value="dynamic">' . esc_html__( 'Dynamic content', 'pandatranslate' ) . '</option><option value="gettext">Gettext</option><option value="stored-template-text">' . esc_html__( 'Stored text templates', 'pandatranslate' ) . '</option><option value="stored-template-html">' . esc_html__( 'Stored HTML templates', 'pandatranslate' ) . '</option></select><input name="source_domain" aria-label="' . esc_attr__( 'Text domain', 'pandatranslate' ) . '" placeholder="' . esc_attr__( 'Text domain', 'pandatranslate' ) . '"><button class="contactpanda-large-action" data-contactpanda-action="search" data-contactpanda-action-mode="labelled">' . esc_html__( 'Search', 'pandatranslate' ) . '</button></form>';
		echo '<button type="button" data-text-publish class="contactpanda-large-action" data-contactpanda-action="publish" data-contactpanda-action-mode="labelled">' . esc_html__( 'Publish selected translations', 'pandatranslate' ) . '</button>';
		if ( self::can_publish() ) {
			echo ' <button type="button" data-text-publish-drafts class="contactpanda-large-action" data-contactpanda-action="publish" data-contactpanda-action-mode="labelled">' . esc_html__( 'Publish all drafts for this language', 'pandatranslate' ) . '</button>';
			echo '<p data-text-publish-progress role="status" hidden></p>';
		}
		echo '<p data-text-message role="status"></p><table class="widefat striped"><thead><tr><th><input type="checkbox" data-text-all aria-label="' . esc_attr__( 'Select all', 'pandatranslate' ) . '"></th><th>' . esc_html__( 'Source', 'pandatranslate' ) . '</th><th>' . esc_html__( 'Translation', 'pandatranslate' ) . '</th><th>' . esc_html__( 'Status', 'pandatranslate' ) . '</th><th></th></tr></thead><tbody data-text-rows></tbody></table><p><button type="button" data-text-prev class="contactpanda-large-action" data-contactpanda-action="back" data-contactpanda-action-mode="labelled">' . esc_html__( 'Previous', 'pandatranslate' ) . '</button> <button type="button" data-text-next class="contactpanda-large-action" data-contactpanda-action-mode="labelled"><span class="dashicons dashicons-arrow-right-alt2" aria-hidden="true"></span>' . esc_html__( 'Next', 'pandatranslate' ) . '</button></p></div>';
	}
}
