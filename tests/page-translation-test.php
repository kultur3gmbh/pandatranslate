<?php
// Model the initialized WordPress query used by normal frontend requests.
$wp_query = new class { public function get($key) { return get_query_var($key); } };
require __DIR__ . '/routing-test.php';
require dirname( __DIR__ ) . '/includes/class-pandatranslate-unit-extractor.php';
require dirname( __DIR__ ) . '/includes/class-pandatranslate-translation-memory.php';
require dirname( __DIR__ ) . '/includes/class-pandatranslate-frontend.php';
function is_admin() { return false; }
function esc_attr( $value ) { return htmlspecialchars( $value, ENT_QUOTES, 'UTF-8' ); }
function __( $text ) { return $text; }
function wp_strip_all_tags( $text ) { return strip_tags( $text ); }
function wp_kses_post( $text ) { return $text; }
function get_query_var( $key ) { return 'en'; }
function current_user_can() { return true; }
function wp_verify_nonce( $value, $action ) { return 'synthetic-editor-nonce' === $value && 'pandatranslate_editor' === $action; }
function apply_filters( $hook, $value ) { return $value; }
final class Page_Repository {
	public $bulk_reads = 0; public $single_reads = 0; public $row = null; public $writes = array(); public $corrected = false;
	public $keyed_rows = array();
	public function published_imports( $language, $hashes ) { $rows = array( array( 'source_html'=>'Hallo Welt', 'translated_html'=>'Hello world' ) ); if ( $this->corrected ) $rows[] = array( 'source_html'=>'Hallo Welt', 'translated_html'=>'Corrected dictionary', 'provider'=>'manual-dictionary' ); return $rows; }
	public function find( $key, $language, $hash = null ) { $this->single_reads++; return $this->row; }
	public function find_many( $keys, $language ) { $this->bulk_reads++; $rows=array_intersect_key($this->keyed_rows,array_flip($keys)); if($this->row) foreach($keys as $key) $rows[$key]=array_merge($this->row,array('source_hash'=>hash('sha256','Hallo Welt'))); return $rows; }
	public function save( ...$args ) { $this->writes[] = $args; return true; }
}
$repository = new Page_Repository();
( new ReflectionProperty( 'PandaTranslate_Plugin', 'repository' ) )->setValue( $plugin, $repository );
( new ReflectionProperty( 'PandaTranslate_Plugin', 'extractor' ) )->setValue( $plugin, new PandaTranslate_Unit_Extractor() );
$home = 'https://example.com';
$html = '<!doctype html><html lang="de-DE"><head><title>Same page</title></head><body class="builder-home"><a id="logo" href="/">Logo</a><p>Hallo Welt</p></body></html>';
$result = $plugin->transform_page( $html );
check( true, false !== strpos( $result, 'Hello world' ) );
check( true, false !== strpos( $result, 'class="builder-home"' ) );
check( 0, count( $repository->writes ) );
check( true, false !== strpos( $result, 'lang="en"' ) );
check( true, false !== strpos( $result, 'href="https://example.com/en/"' ) );
$repository->row = array( 'status'=>'published', 'translated_html'=>'Manual translation' );
check( true, false !== strpos( $plugin->transform_page( $html ), 'Manual translation' ) );
$repository->row = array( 'status'=>'reviewed', 'translated_html'=>'Unpublished manual draft' );
$result = $plugin->transform_page( $html );
check( false, false !== strpos( $result, 'Unpublished manual draft' ) );
check( false, false !== strpos( $result, 'Hello world' ) );
$repository->row = null; $_GET['pandatranslate'] = 'edit';
$plugin->transform_page( $html );
check( 0, count( $repository->writes ) );
$_GET['_pt_editor_nonce'] = 'invalid'; $plugin->transform_page( $html );
check( 0, count( $repository->writes ) );
$_GET['_pt_editor_nonce'] = 'synthetic-editor-nonce';
$plugin->transform_page( $html );
check( 1, count( $repository->writes ) );
check( 'Hello world', $repository->writes[0][2] );
check( 'published', $repository->writes[0][3] );
check( 'translatepress-import', $repository->writes[0][4] );
unset($_GET['pandatranslate']); $repository->corrected = true;
$repository->row = array( 'status'=>'published', 'translated_html'=>'Stale imported copy', 'provider'=>'translatepress-import' );
check( true, false !== strpos( $plugin->transform_page( $html ), 'Corrected dictionary' ) );
$repository->row = array( 'status'=>'published', 'translated_html'=>'Page-specific manual text', 'provider'=>'manual' );
check( true, false !== strpos( $plugin->transform_page( $html ), 'Page-specific manual text' ) );
echo "page integration: migrated output, builder layout, no visitor writes, manual override, unpublished draft protection and editor reuse: ok\n";

$repository->corrected = false;
$repository->row = array( 'status'=>'published', 'translated_html'=>'Hallo Welt', 'provider'=>'api:google' );
check( true, strpos( $plugin->transform_page( $html ), '>Hello world<' ) !== false );
$repository->row['provider'] = 'manual';
check( true, strpos( $plugin->transform_page( $html ), '>Hallo Welt<' ) !== false );
$repository->row = array( 'status'=>'automatic', 'translated_html'=>'Draft copy', 'provider'=>'api:google' );
$published = $plugin->transform_page( $html );
check( true, strpos( $published, '>Hello world<' ) !== false );
check( false, strpos( $published, 'Draft copy' ) !== false );
echo "A published machine-generated copy of the original can use the existing translation; manual text stays authoritative\n";

$raw_script = "const symbols={EUR:'€',GBP:'£'};const label='Währung ✓';const markup='<span>ä &amp; β</span>';";
$raw_style = '.price:after{content:"€ ✓"}.icon{background:url("/größe.svg")}';
$raw_page = '<!doctype html><html><head><style>'.$raw_style.'</style><script nonce="test">'.$raw_script.'</script><script type="application/ld+json">{"name":"Österreich €"}</script></head><body><p>Hallo Welt</p></body></html>';
foreach ( array( false, true ) as $source_page ) {
 if ( $source_page ) { $_GET['pt_lang']=''; }
 $raw_result=$plugin->transform_page($raw_page);
 preg_match('~<script nonce="test">(.*?)</script>~s',$raw_result,$actual_script);
 preg_match('~<style>(.*?)</style>~s',$raw_result,$actual_style);
 check($raw_script,$actual_script[1]); check($raw_style,$actual_style[1]);
 check(true,strpos($raw_result,'{"name":"Österreich €"}')!==false);
}
unset($_GET['pt_lang']);
echo "Unicode script/style/JSON and CSP-relevant script bytes preserved on source and translated pages: ok\n";

check(true, $repository->bulk_reads > 0);
check(true, $repository->single_reads > 0);

$repository->row = null;
$calendar = '<html><body><div id="wrapper"><main><h4>Festessen</h4></main></div></body></html>';
$with_toolbar = str_replace('<body>', '<body><div id="wpadminbar"><p>Edit</p></div>', $calendar);
$extract = function ( $markup ) {
	$units = array();
	( new PandaTranslate_Unit_Extractor() )->transform( $markup, function ( $unit ) use ( &$units ) { $units[] = $unit; }, 'calendar', true );
	return $units[0];
};
$visitor = $extract( $calendar );
$editor = $extract( $with_toolbar );
check( $visitor, $editor );
check( hash( 'sha256', 'calendar|html[1]/body[1]/div[2]/main[1]/h4[1]|Festessen' ), $visitor['toolbar_key'] );
preg_match( '/data-pandatranslate-unit="([a-f0-9]{64})"/', $plugin->transform_page( $calendar ), $calendar_key );
preg_match( '/data-pandatranslate-unit="([a-f0-9]{64})"/', $plugin->transform_page( str_replace( '<body>', '<body><div id="synthetic-toolbar"></div>', $calendar ) ), $legacy_key );
$repository->keyed_rows[$legacy_key[1]] = array( 'source_hash' => hash( 'sha256', 'Festessen' ), 'status' => 'published', 'translated_html' => 'Festins' );
check( true, strpos( $plugin->transform_page( $calendar ), '>Festins<' ) !== false );
$repository->keyed_rows[$legacy_key[1]]['status'] = 'reviewed';
check( false, strpos( $plugin->transform_page( $calendar ), '>Festins<' ) !== false );
$repository->keyed_rows[$legacy_key[1]]['status'] = 'published';
$repository->keyed_rows[$calendar_key[1]] = array( 'source_hash' => hash( 'sha256', 'Festessen' ), 'status' => 'published', 'translated_html' => 'Banquets' );
check( true, strpos( $plugin->transform_page( $calendar ), '>Banquets<' ) !== false );
echo "Editor toolbar changes neither public unit keys nor access to already published translations\n";
