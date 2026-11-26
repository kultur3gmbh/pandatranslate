<?php
$root = getenv( 'CONTACTPANDA_TEST_WP_ROOT' );
if ( ! $root || ! is_file( $root . '/.panda-test-fixture' ) ) throw new RuntimeException( 'Disposable fixture required' );
require $root . '/wp-load.php';

function pt_draft_expect( $condition, $message ) {
	if ( ! $condition ) throw new RuntimeException( $message );
}
function pt_draft_request( $language, array $range = array() ) {
	$request = new WP_REST_Request( 'POST', '/pandatranslate/v1/texts/publish-drafts' );
	foreach ( array( 'language' => $language ) + $range as $name => $value ) $request->set_param( $name, $value );
	return rest_do_request( $request );
}

$language = 'af';
$other_language = 'fr';
$settings = array( 'source_language' => 'de', 'languages' => array( array( 'code' => 'de', 'active' => 1 ), array( 'code' => $language, 'active' => 1 ) ) );
add_filter( 'pre_option_' . PandaTranslate_Plugin::OPTION, function () use ( $settings ) { return $settings; }, 999 );
global $wpdb;
$wpdb->query( 'START TRANSACTION' );
try {
	$repo = new PandaTranslate_Repository();
	pt_draft_expect( ! $repo->list_rows( array( 'language' => $language, 'status' => 'drafts' ) ), 'Expected a clean fixture language.' );
	$prefix = wp_generate_uuid4();
	$add = function ( $id, $target, $source, $translation, $status, $kind = 'page' ) use ( $prefix, $repo ) {
		$key = hash( 'sha256', $prefix . $id );
		$result = $repo->save( array(
			'key' => $key,
			'source_hash' => hash( 'sha256', $source ),
			'source_html' => $source,
			'source_kind' => $kind,
		), $target, $translation, $status, 'google-cloud-translation' );
		pt_draft_expect( ! is_wp_error( $result ), 'Could not create fixture row.' );
		return $key;
	};
	$invalid = $add( 'broken', $language, 'Hallo %1$s', 'Hej', 'automatic' );
	$empty = $add( 'blank', $language, 'Hallo', '', 'reviewed' );
	$other = $add( 'other', $other_language, 'Hallo', 'Bonjour', 'automatic' );
	$technical = $add( 'technical', $language, 'Hallo', 'Hej', 'automatic', 'technical' );
	$published = $add( 'published', $language, 'Hallo', 'Hej', 'published' );
	$untranslated = $add( 'untranslated', $language, 'Hallo', '', 'untranslated' );
	for ( $i = 0; $i < 203; ++$i ) {
		$key = $add( $i, $language, 'Hallo %1$s', 'Hej %1$s', $i % 2 ? 'reviewed' : 'automatic' );
	}
	$last = $key;
	wp_set_current_user( 0 );
	pt_draft_expect( 401 === pt_draft_request( $language )->get_status(), 'Anonymous publication was accepted.' );
	$admins = get_users( array( 'role' => 'administrator', 'number' => 1, 'fields' => 'ID' ) );
	wp_set_current_user( (int) reset( $admins ) );
	pt_draft_expect( 400 === pt_draft_request( 'de' )->get_status(), 'Source language was accepted.' );
	pt_draft_expect( 400 === pt_draft_request( $other_language )->get_status(), 'Inactive target was accepted.' );
	$first = pt_draft_request( $language );
	pt_draft_expect( 200 === $first->get_status(), wp_json_encode( $first->get_data() ) );
	$batch = $first->get_data();
	pt_draft_expect( ! $batch['done'] && 98 === $batch['published'] && 2 === array_sum( $batch['errors'] ), 'First batch did not validate every draft.' );
	$late = $add( 'late', $language, 'Hallo', 'Hej', 'reviewed' );

	$total = $batch['published'];
	while ( ! $batch['done'] ) {
		$next = pt_draft_request( $language, array( 'cursor' => $batch['cursor'], 'through' => $batch['through'] ) );
		pt_draft_expect( 200 === $next->get_status(), wp_json_encode( $next->get_data() ) );
		$batch = $next->get_data();
		$total += $batch['published'];
	}
	pt_draft_expect( 203 === $total, 'Rows were skipped when previous batches changed status.' );
	$last_row = $repo->find( $last, $language );
	pt_draft_expect( 'published' === $last_row['status'] && 'Hej %1$s' === $last_row['translated_html'] && 'google-cloud-translation' === $last_row['provider'], 'Publication changed text or provider.' );
	foreach ( array( $invalid, $empty, $late, $technical, $published, $untranslated ) as $index => $key ) {
		$expected = array( 'automatic', 'reviewed', 'reviewed', 'automatic', 'published', 'untranslated' );
		pt_draft_expect( $expected[ $index ] === $repo->find( $key, $language )['status'], 'An excluded row changed.' );
	}
	pt_draft_expect( 'automatic' === $repo->find( $other, $other_language )['status'], 'Another language changed.' );
	pt_draft_expect( array( $invalid, $empty, $late ) === array_column( $repo->list_rows( array( 'language' => $language, 'status' => 'drafts' ) ), 'unit_key' ), 'Draft filter did not show the remaining rows.' );
	$retry = pt_draft_request( $language )->get_data();
	pt_draft_expect( $retry['done'] && 1 === $retry['published'] && 2 === array_sum( $retry['errors'] ), 'Retry did not safely pick up the new draft.' );
	echo "PASS bulk publishing spans batches, validates drafts, enforces permissions and language scope, and supports retry.\n";
} finally {
	$wpdb->query( 'ROLLBACK' );
}
