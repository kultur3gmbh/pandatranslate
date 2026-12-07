<?php
require __DIR__ . '/bootstrap.php';

$source = 'A <strong>bold <em>and emphasized</em></strong> sentence with <a href="https://example.test">one link</a>.';
$protected = PandaTranslate_Inline_Protector::protect( $source );
assert( 6 === count( $protected['tokens'] ) );
assert( false !== strpos( $protected['text'], '[[PT:0:OPEN]]' ) );

$translated = 'Ein [[PT:0:OPEN]]fetter [[PT:1:OPEN]]und betonter[[PT:2:CLOSE]][[PT:3:CLOSE]] Satz mit [[PT:4:OPEN]]einem Link[[PT:5:CLOSE]].';
$restored = PandaTranslate_Inline_Protector::restore( $translated, $protected['tokens'] );
assert( ! is_wp_error( $restored ) );
assert( false !== strpos( $restored, '<strong>fetter <em>und betonter</em></strong>' ) );
assert( false !== strpos( $restored, '<a href="https://example.test">einem Link</a>' ) );

$missing = PandaTranslate_Inline_Protector::restore( str_replace( '[[PT:5:CLOSE]]', '', $translated ), $protected['tokens'] );
assert( is_wp_error( $missing ) && 'pandatranslate_tokens_missing' === $missing->get_error_code() );

$invalid = PandaTranslate_Inline_Protector::restore( '[[PT:0:OPEN]][[PT:1:OPEN]]Text[[PT:3:CLOSE]][[PT:2:CLOSE]][[PT:4:OPEN]]Link[[PT:5:CLOSE]]', $protected['tokens'] );
assert( is_wp_error( $invalid ) && 'pandatranslate_tokens_nested' === $invalid->get_error_code() );

assert(array() === PandaTranslate_Inline_Protector::protect('100% satisfaction')['tokens']);
$variables = PandaTranslate_Inline_Protector::protect('Order %1$s costs %.2f {order_number}'); assert(3 === count($variables['tokens']));
echo "inline protector: ok\n";

$brand = PandaTranslate_Inline_Protector::protect('Panda Translate and Panda Translate Multilingual: <strong>translations</strong>.');
assert(4 === count($brand['tokens']));
assert(strpos($brand['text'], 'Panda Translate') === false);
assert(PandaTranslate_Inline_Protector::restore($brand['text'], $brand['tokens']) === 'Panda Translate and Panda Translate Multilingual: <strong>translations</strong>.');

$multiline = "Read <a\n href=\"https://example.test\"><strong\n class=\"label\">more</strong></a>.";
$protected = PandaTranslate_Inline_Protector::protect($multiline);
assert(PandaTranslate_Inline_Protector::restore($protected['text'], $protected['tokens']) === $multiline);
assert(is_wp_error(PandaTranslate_Inline_Protector::restore('[[PT:0:OPEN]][[PT:1:OPEN]]wrong[[PT:3:CLOSE]][[PT:2:CLOSE]]', $protected['tokens'])));
echo "Multiline builder tags retain nesting; actually crossed tags remain rejected: ok\n";
$empty = PandaTranslate_Inline_Protector::protect('Legal sentence.<span class="empty"></span>');
assert(count($empty['tokens'])===1 && strpos($empty['text'], ':VOID]]')!==false);
assert(PandaTranslate_Inline_Protector::restore($empty['text'],$empty['tokens'])==='Legal sentence.<span class="empty"></span>');
echo "Empty inline formatting is an atomic marker: ok\n";


$button = '<span class="icon"></span><strong>Das Haus</strong>';
$view = PandaTranslate_Inline_Protector::editor_view( $button, '<span class="icon"></span><strong>La casa</strong>' );
assert( 'Das Haus' === $view['source'] );
assert( preg_replace( PandaTranslate_Inline_Protector::TOKEN_PATTERN, '', $view['text'] ) === 'La casa' );
assert( '<span class="icon"></span><strong>La maison</strong>' === PandaTranslate_Inline_Protector::restore( str_replace( 'La casa', 'La maison', $view['text'] ), PandaTranslate_Inline_Protector::protect( $button )['tokens'] ) );
$older = PandaTranslate_Inline_Protector::editor_view( $button, '<abbr title="French">La maison</abbr>' );
assert( 'La maison' === preg_replace( PandaTranslate_Inline_Protector::TOKEN_PATTERN, '', $older['text'] ) );
$blank = PandaTranslate_Inline_Protector::editor_view( $button, '<span class="icon"></span><strong>&nbsp;</strong>' );
assert( 4 === $blank['empty_run'] );
$blank_parts = preg_split( '/(\[\[PT:\d+:(?:OPEN|CLOSE|VOID)\]\])/', $blank['text'], -1, PREG_SPLIT_DELIM_CAPTURE );
assert( '' === $blank_parts[ $blank['empty_run'] ] );
$blank_parts[ $blank['empty_run'] ] = 'La maison';
assert( '<span class="icon"></span><strong>La maison</strong>' === PandaTranslate_Inline_Protector::restore( implode( '', $blank_parts ), PandaTranslate_Inline_Protector::protect( $button )['tokens'] ) );
assert( null === PandaTranslate_Inline_Protector::editor_view( 'Panda Translate', '' )['empty_run'] );
echo "Editor text is readable and links, empty icons and inline formatting survive round trips: ok\n";
