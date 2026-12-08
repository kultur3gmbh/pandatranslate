<?php
$root = getenv( 'CONTACTPANDA_TEST_WP_ROOT' );
if ( ! $root || ! is_file( $root . '/.panda-test-fixture' ) ) throw new RuntimeException( 'Disposable fixture required' );
require $root . '/wp-load.php';

function pt_check_menu_editor( $condition, $message ) {
	if ( ! $condition ) throw new RuntimeException( $message );
}
function pt_menu_request( $method, array $params ) {
	$request = new WP_REST_Request( $method, '/pandatranslate/v1/unit' );
	foreach ( $params as $key => $value ) $request->set_param( $key, $value );
	return rest_do_request( $request );
}

$settings = array( 'source_language' => 'de', 'languages' => array( array( 'code' => 'de', 'active' => 1 ), array( 'code' => 'fr', 'active' => 1 ) ) );
add_filter( 'pre_option_' . PandaTranslate_Plugin::OPTION, static function () use ( $settings ) { return $settings; }, 999 );
$admins = get_users( array( 'role' => 'administrator', 'number' => 1, 'fields' => 'ID' ) );
wp_set_current_user( (int) reset( $admins ) );
global $wpdb;
$wpdb->query( 'START TRANSACTION' );
try {
	$menu = wp_create_nav_menu( 'Panda fixture ' . wp_generate_uuid4() );
	$id = wp_update_nav_menu_item( $menu, 0, array(
		'menu-item-title' => 'Termine & Buchen',
		'menu-item-url' => home_url( '/veranstaltungen/' ),
		'menu-item-type' => 'custom',
		'menu-item-status' => 'publish',
	) );
	pt_check_menu_editor( ! is_wp_error( $id ), 'Fixture menu could not be created.' );
	$meta_key = '_pandatranslate_menu_label_fr';
	update_post_meta( $id, $meta_key, 'Agenda et réservations' );
	$_GET['pt_lang'] = 'fr';
	$item = wp_setup_nav_menu_item( get_post( $id ) );
	$public = PandaTranslate_Menu_Labels::title( 'Termine & Buchen', $item );
	pt_check_menu_editor( false !== strpos( $public, 'Agenda et réservations' ) && false === strpos( $public, 'data-pandatranslate-unit' ), 'Public menu must use its saved French label without editor markers.' );
	$_GET['pandatranslate'] = 'edit';
	$_GET['_pt_editor_nonce'] = wp_create_nonce( 'pandatranslate_editor' );
	$preview = PandaTranslate_Menu_Labels::title( 'Agenda et réservations', $item );
	preg_match( '/data-pandatranslate-unit="([a-f0-9]{64})" data-pandatranslate-source-hash="([a-f0-9]{64})"/', $preview, $matches );
	pt_check_menu_editor( (bool) $matches && false !== strpos( $preview, 'data-pandatranslate-menu-manual' ), 'Editor must mark the original menu item even when a manual label is rendered.' );

	$params = array( 'key' => $matches[1], 'source_hash' => $matches[2], 'language' => 'fr', 'reference_language' => 'fr' );
	$get = $params + array( 'editor_view' => 1 );
	$initial = pt_menu_request( 'GET', $get )->get_data();
	pt_check_menu_editor( 'Termine & Buchen' === $initial['editor']['source'] && 'Agenda et réservations' === $initial['editor']['text'] && 'published' === $initial['status'], 'Expected the German source beside the published French text.' );
	$draft = pt_menu_request( 'POST', $params + array( 'revision' => $initial['revision'], 'status' => 'reviewed', 'translated_text' => 'Agenda et ateliers' ) );
	pt_check_menu_editor( 200 === $draft->get_status(), wp_json_encode( $draft->get_data() ) );
	pt_check_menu_editor( 'Agenda et réservations' === get_post_meta( $id, $meta_key, true ), 'Saving a draft changed the published label.' );
	$read_draft = pt_menu_request( 'GET', $get )->get_data();
	pt_check_menu_editor( 'reviewed' === $read_draft['status'] && 'Agenda et ateliers' === $read_draft['editor']['text'], 'Draft was not restored in the editor.' );

	$publish = $params + array( 'status' => 'published', 'translated_text' => 'Calendrier et réservations', 'revision' => $read_draft['revision'] );
	$restrict = static function ( $caps ) { $caps['edit_theme_options'] = false; return $caps; };
	add_filter( 'user_has_cap', $restrict );
	pt_check_menu_editor( 403 === pt_menu_request( 'POST', $publish )->get_status(), 'Publishing a manual menu override requires the existing menu permission.' );
	remove_filter( 'user_has_cap', $restrict );
	$published = pt_menu_request( 'POST', $publish );
	pt_check_menu_editor( 200 === $published->get_status() && 'Calendrier et réservations' === get_post_meta( $id, $meta_key, true ), 'Publish did not update the canonical menu translation.' );
	pt_check_menu_editor( 'Termine & Buchen' === get_post_field( 'post_title', $id, 'raw' ), 'The original navigation title was changed.' );
	$before_backend_edit = pt_menu_request( 'GET', $get )->get_data();
	update_post_meta( $id, $meta_key, 'Calendrier des ateliers' );
	$publish['revision'] = $before_backend_edit['revision'];
	pt_check_menu_editor( 409 === pt_menu_request( 'POST', $publish )->get_status(), 'An outdated editor overwrote a newer WordPress menu change.' );
	echo "PASS WordPress menu source and French override remain distinct through preview, draft, publish and concurrent edits.\n";
} finally {
	$wpdb->query( 'ROLLBACK' );
}
