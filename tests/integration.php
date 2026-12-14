<?php
/**
 * Integration tests. tests/run.sh mounts this file into a throwaway WordPress
 * Playground site as /forkposter-tests.php and requests it; it prints one line
 * per check and ends with "ALL PASSED" or "N FAILED".
 *
 * Every section creates its own posts and sets its own settings, so sections
 * don't depend on each other. The uninstall section runs last because it
 * deletes all of the plugin's data.
 */

require __DIR__ . '/wp-load.php';
require_once ABSPATH . 'wp-admin/includes/plugin.php';
require_once ABSPATH . 'wp-admin/includes/post.php';
header( 'Content-Type: text/plain; charset=utf-8' );

if ( ! function_exists( 'forkposter_create_fork' ) ) {
	$result = activate_plugin( 'forkposter/forkposter.php' );
	echo is_wp_error( $result ) ? 'Activation failed: ' . $result->get_error_message() : "Activated. Request again to run the tests.\n";
	exit;
}

wp_set_current_user( 1 );

$fp_failures = 0;
$fp_php_errors = array();

// Any PHP warning or notice raised from the plugin's own files is a failure.
set_error_handler(
	function ( $errno, $message, $file, $line ) use ( &$fp_php_errors ) {
		if ( false !== strpos( $file, '/plugins/forkposter/' ) ) {
			$fp_php_errors[] = basename( $file ) . ":$line $message";
		}
		return false;
	}
);

function check( string $label, $condition ) {
	global $fp_failures;
	echo ( $condition ? 'PASS ' : 'FAIL ' ) . $label . "\n";
	if ( ! $condition ) {
		$fp_failures++;
	}
}

function section( string $name ) {
	echo "\n## $name\n";
}

function settings( array $settings ) {
	update_option( FORKPOSTER_OPTION, $settings );
}

function publish( int $post_id, array $fields = array() ) {
	wp_update_post( array_merge( array( 'ID' => $post_id, 'post_status' => 'publish' ), $fields ) );
}

/**
 * Point the main query at $query_args, as if WordPress were rendering that page.
 */
function simulate_query( array $query_args ) {
	$GLOBALS['wp_query']     = new WP_Query( $query_args );
	$GLOBALS['wp_the_query'] = $GLOBALS['wp_query'];
}

// ---------------------------------------------------------------------------
section( 'Forking' );
settings( array( 'extra_tag' => 'superseded' ) );

$v1          = wp_insert_post( wp_slash( array( 'post_title' => 'Original take', 'post_content' => 'Line with a back\\slash.', 'post_status' => 'publish', 'post_date' => '2025-03-01 10:00:00', 'tags_input' => array( 'ideas' ) ) ) );
$v1_modified = get_post_field( 'post_modified', $v1 );

$v2 = forkposter_create_fork( get_post( $v1 ) );
check( 'fork is a draft', 'draft' === get_post_status( $v2 ) );
check( 'content copied, backslash intact', 'Line with a back\\slash.' === get_post_field( 'post_content', $v2 ) );
check( 'tags copied', has_term( 'ideas', 'post_tag', $v2 ) );
check( 'original untouched while fork is a draft', ! forkposter_is_superseded( $v1 ) );

sleep( 1 );
publish( $v2, array( 'post_title' => 'Better take' ) );
check( 'original superseded once fork is published', forkposter_is_superseded( $v1 ) );
check( 'original has the state term', has_term( FORKPOSTER_TERM_SUPERSEDED, FORKPOSTER_TAXONOMY, $v1 ) );
check( 'original has the optional tag', has_term( 'superseded', 'post_tag', $v1 ) );
check( 'original modified date unchanged', get_post_field( 'post_modified', $v1 ) === $v1_modified );
check( 'fork recognised as a fork', forkposter_is_fork( $v2 ) );

$v3 = forkposter_create_fork( get_post( $v2 ) );
check( 'optional tag not copied onto forks', ! has_term( 'superseded', 'post_tag', $v3 ) );
publish( $v3, array( 'post_title' => 'Best take' ) );
check( 'chain: newest version of v1 is v3', forkposter_get_latest( $v1 )->ID === $v3 );
check( 'chain: lineage is v1, v2, v3', wp_list_pluck( forkposter_get_lineage( $v2 ), 'ID' ) === array( $v1, $v2, $v3 ) );

// ---------------------------------------------------------------------------
section( 'Front end' );

simulate_query( array( 'p' => $v1 ) );
the_post();
$html = apply_filters( 'the_content', get_post_field( 'post_content', $v1 ) );
check( 'single notice on v1 links to v3', false !== strpos( $html, 'forkposter-notice--single' ) && false !== strpos( $html, get_permalink( $v3 ) ) );
check( 'block theme active (Playground default)', wp_is_block_theme() );
$title = render_block( array( 'blockName' => 'core/post-title', 'attrs' => array( 'level' => 1 ), 'innerBlocks' => array(), 'innerHTML' => '', 'innerContent' => array() ) );
check( 'Post Title block gets the badge inside the heading', false !== strpos( $title, 'forkposter-badge--superseded' ) && preg_match( '#</span>\s*</h1>#', $title ) );
wp_reset_postdata();

simulate_query( array( 'post_type' => 'post', 'posts_per_page' => 20 ) );
check( 'earlier version still listed on the home page', in_array( $v1, wp_list_pluck( $GLOBALS['wp_query']->posts, 'ID' ), true ) );
while ( have_posts() ) {
	the_post();
	if ( get_the_ID() === $v1 ) {
		check( 'list note on the excerpt', false !== strpos( apply_filters( 'the_excerpt', get_the_excerpt() ), 'forkposter-notice--list' ) );
		check( 'automatic excerpt has no notice text in it', false === strpos( get_the_excerpt(), 'revisited' ) );
	}
}
wp_reset_postdata();

simulate_query( array( 'post_type' => 'post' ) );
$GLOBALS['wp_query']->is_feed = true;
$GLOBALS['post']               = get_post( $v1 );
setup_postdata( $GLOBALS['post'] );
check( 'feed title prefixed', 0 === strpos( apply_filters( 'the_title_rss', 'Original take' ), '[Earlier version]' ) );
wp_reset_postdata();

// ---------------------------------------------------------------------------
section( 'Undo, and two updates of one post' );

wp_trash_post( $v3 );
check( 'v2 restored after v3 is trashed', ! forkposter_is_superseded( $v2 ) );
check( 'v1 still points at v2', forkposter_get_latest( $v1 )->ID === $v2 );
wp_update_post( array( 'ID' => $v2, 'post_status' => 'draft' ) );
check( 'v1 restored after v2 is unpublished', ! forkposter_is_superseded( $v1 ) );
check( 'state term removed', ! has_term( FORKPOSTER_TERM_SUPERSEDED, FORKPOSTER_TAXONOMY, $v1 ) );
check( 'optional tag removed', ! has_term( 'superseded', 'post_tag', $v1 ) );
check( "author's own tag kept", has_term( 'ideas', 'post_tag', $v1 ) );

$a = forkposter_create_fork( get_post( $v1 ) );
publish( $a );
$b = forkposter_create_fork( get_post( $v1 ) );
publish( $b );
check( 'two updates: original points at the newest', forkposter_get_successor( $v1 )->ID === $b );
wp_delete_post( $b, true );
check( 'two updates: falls back to the other after delete', forkposter_get_successor( $v1 )->ID === $a );

// ---------------------------------------------------------------------------
section( 'Branches' );
settings( array( 'extra_tag' => 'superseded' ) );

$idea = wp_insert_post( array( 'post_title' => 'Big idea', 'post_status' => 'publish' ) );
check( 'fork links carry the kind', false !== strpos( forkposter_fork_url( $idea, FORKPOSTER_KIND_BRANCH ), 'kind=branch' ) );
// The block editor gets this URL as JSON, so it must not be HTML-escaped.
check( 'fork links are raw URLs', false === strpos( forkposter_fork_url( $idea, FORKPOSTER_KIND_BRANCH ), '&amp;' ) );
$econ = forkposter_create_fork( get_post( $idea ), FORKPOSTER_KIND_BRANCH );
check( 'branch draft records its kind', forkposter_is_branch( $econ ) );
delete_post_meta( $a, FORKPOSTER_META_KIND ); // Like a fork made before branches existed.
check( 'forks without a kind are updates', FORKPOSTER_KIND_UPDATE === forkposter_get_kind( $a ) && forkposter_get_successor( $v1 )->ID === $a );
check( 'original untouched while the branch is a draft', ! forkposter_has_moved_on( $idea ) );

publish( $econ, array( 'post_title' => 'Big idea: the economics' ) );
check( 'original lists the branch', wp_list_pluck( forkposter_get_branches( $idea ), 'ID' ) === array( $econ ) );
check( 'a branch does not replace the original', ! forkposter_is_superseded( $idea ) && null === forkposter_get_latest( $idea ) );
check( 'branched original gets the state term', has_term( FORKPOSTER_TERM_SUPERSEDED, FORKPOSTER_TAXONOMY, $idea ) );
check( 'branched original gets the optional tag', has_term( 'superseded', 'post_tag', $idea ) );

$culture = forkposter_create_fork( get_post( $idea ), FORKPOSTER_KIND_BRANCH );
publish( $culture, array( 'post_title' => 'Big idea: the culture' ) );
check( 'original lists both branches, oldest first', wp_list_pluck( forkposter_get_branches( $idea ), 'ID' ) === array( $econ, $culture ) );

check( 'original badge is "Branched"', false !== strpos( forkposter_badge_html( $idea ), 'forkposter-badge--branched">Branched' ) );
check( 'branch badge is "Branch"', false !== strpos( forkposter_badge_html( $econ ), 'forkposter-badge--branch">Branch' ) );
$notice = forkposter_notices_html( $idea, 'single' );
check( 'original notice links to both branches', false !== strpos( $notice, 'new directions' ) && false !== strpos( $notice, get_permalink( $econ ) ) && false !== strpos( $notice, get_permalink( $culture ) ) && false !== strpos( $notice, '</a> and <a' ) );
$notice = forkposter_notices_html( $econ, 'single' );
check( 'branch notice links back to the original', false !== strpos( $notice, 'branches off' ) && false !== strpos( $notice, get_permalink( $idea ) ) );
$history = forkposter_history_html( $idea );
check( "original's history lists its branches", false !== strpos( $history, 'Branched into' ) && false !== strpos( $history, 'the economics' ) && false !== strpos( $history, 'the culture' ) );
settings( array( 'history_heading' => 'All versions', 'branches_heading' => 'Spin-offs' ) );
$history = forkposter_history_html( $idea );
check( 'history headings come from settings', false !== strpos( $history, '>All versions</p>' ) && false !== strpos( $history, '>Spin-offs</p>' ) );
settings( array() );
check( "a branch's history marks it as a branch", false !== strpos( forkposter_history_html( $econ ), 'forkposter-history__kind' ) );

// Every member of a family lists the same versions, whichever branch they sit on.
$h1 = wp_insert_post( array( 'post_title' => 'Tree', 'post_status' => 'publish' ) );
$h2 = forkposter_create_fork( get_post( $h1 ) );
publish( $h2, array( 'post_title' => 'Tree, updated' ) );
$h3 = forkposter_create_fork( get_post( $h2 ), FORKPOSTER_KIND_BRANCH );
publish( $h3, array( 'post_title' => 'Tree, branch of the update' ) );
$h4 = forkposter_create_fork( get_post( $h3 ) );
publish( $h4, array( 'post_title' => 'Tree, branch updated' ) );
$expected = array(
	'versions' => array( $h1, $h2 ),
	'branches' => array( $h3, $h4 ),
);
foreach ( array( $h1, $h2, $h3, $h4 ) as $h ) {
	$history = forkposter_get_history( $h );
	check(
		"history is the whole family from post $h",
		array_map( fn( $posts ) => wp_list_pluck( $posts, 'ID' ), $history ) === $expected
	);
}
check( "the original's history block shows a branch of its update", false !== strpos( forkposter_history_html( $h1 ), 'Tree, branch of the update' ) && false !== strpos( forkposter_history_html( $h1 ), 'Tree, branch updated' ) );

// The series list numbers each part (the original and each branch) once, linking its newest version.
$series = forkposter_get_series( $h3 );
check( 'series has one part per branch, each holding its updates', array_map( fn( $part ) => wp_list_pluck( $part, 'ID' ), $series ) === array( array( $h1, $h2 ), array( $h3, $h4 ) ) );
$series = forkposter_series_html( $h1 );
check( 'series list is one ordered list of the newest version of each part', 1 === substr_count( $series, '<ol>' ) && 2 === substr_count( $series, '<li' ) && false !== strpos( $series, get_permalink( $h2 ) ) && false !== strpos( $series, get_permalink( $h4 ) ) && false === strpos( $series, get_permalink( $h3 ) ) );
check( 'series list marks the part being read', false !== strpos( $series, 'forkposter-history__current"><a href="' . esc_url( get_permalink( $h2 ) ) ) );
check( 'series list on the newest version leaves its own part unlinked', false !== strpos( forkposter_series_html( $h4 ), 'aria-current="page">Tree, branch updated <span' ) );
check( 'series list labels branches', false !== strpos( forkposter_series_html( $h1 ), 'forkposter-history__kind' ) );
check( 'plain series list has no branch labels', false === strpos( forkposter_series_html( $h1, 'class="forkposter-series"', true ), 'forkposter-history__kind' ) );
// Subtitles tell parts with the same title apart.
forkposter_set_subtitle( $h1, '  The roots  ' );
check( 'subtitle is trimmed when saved', 'The roots' === forkposter_get_subtitle( $h1 ) );
check( 'series part falls back to an earlier version\'s subtitle', false !== strpos( forkposter_series_html( $h3 ), 'forkposter-subtitle">— The roots</span>' ) );
forkposter_set_subtitle( $h4, 'The <b>leaves</b>' );
check( 'series list shows the newest version\'s subtitle, without tags', false !== strpos( forkposter_series_html( $h1 ), '— The leaves</span>' ) );
check( 'plain series list still shows subtitles', false !== strpos( forkposter_series_html( $h1, 'class="forkposter-series"', true ), '— The roots</span>' ) );
check( 'history list shows subtitles', false !== strpos( forkposter_history_html( $h2 ), '— The roots</span>' ) && false !== strpos( forkposter_history_html( $h2 ), '— The leaves</span>' ) );
$sub_update = forkposter_create_fork( get_post( $h4 ) );
$sub_branch = forkposter_create_fork( get_post( $h4 ), FORKPOSTER_KIND_BRANCH );
check( 'an update keeps its parent\'s subtitle', 'The leaves' === forkposter_get_subtitle( $sub_update ) );
check( 'a branch starts without a subtitle', '' === forkposter_get_subtitle( $sub_branch ) );
wp_delete_post( $sub_update, true );
wp_delete_post( $sub_branch, true );
forkposter_set_subtitle( $h1, '' );
check( 'clearing the subtitle removes it', ! metadata_exists( 'post', $h1, FORKPOSTER_META_SUBTITLE ) );
forkposter_set_subtitle( $h4, '' );

$GLOBALS['post'] = get_post( $h1 );
setup_postdata( $GLOBALS['post'] );
check( 'series block and shortcode render', false !== strpos( do_blocks( '<!-- wp:forkposter/series /-->' ), 'wp-block-forkposter-series' ) && false !== strpos( do_shortcode( '[forkposter_series]' ), 'In this series' ) );
check( 'plain option reaches the block and shortcode', false === strpos( do_blocks( '<!-- wp:forkposter/series {"plainTitles":true} /-->' ), 'forkposter-history__kind' ) && false === strpos( do_shortcode( '[forkposter_series plain="1"]' ), 'forkposter-history__kind' ) );
wp_reset_postdata();
check( 'dashboard status is "Branched"', 'branched' === forkposter_version_status( get_post( $idea ) )[1] );
check( 'post list state is "Branched"', isset( forkposter_post_states( array(), get_post( $idea ) )['forkposter_branched'] ) );

simulate_query( array( 'post_type' => 'post' ) );
$GLOBALS['wp_query']->is_feed = true;
$GLOBALS['post']               = get_post( $idea );
setup_postdata( $GLOBALS['post'] );
check( 'feed title prefixed "[Branched]"', 0 === strpos( apply_filters( 'the_title_rss', 'Big idea' ), '[Branched]' ) );
wp_reset_postdata();

simulate_query( array( 'p' => $econ ) );
ob_start();
do_action( 'wp_head' );
$head = ob_get_clean();
check( 'a branch is not marked as a version of the original', false === strpos( $head, 'predecessor-version' ) );
check( 'a branch is still "based on" the original', false !== strpos( $head, '"isBasedOn"' ) );
wp_reset_postdata();

$copy = wp_insert_post( array( 'post_title' => 'Copy of Big idea', 'post_status' => 'publish' ) );
add_post_meta( $copy, FORKPOSTER_META_BRANCHED_INTO, $econ );
check( 'a copied branch link is ignored', ! forkposter_is_branched( $copy ) );

// An update and branches together.
$update = forkposter_create_fork( get_post( $idea ) );
publish( $update, array( 'post_title' => 'Big idea, revisited' ) );
check( 'with an update too: original points at it', forkposter_get_successor( $idea )->ID === $update );
check( 'with an update too: branches still listed', 2 === count( forkposter_get_branches( $idea ) ) );
check( 'with an update too: badge is "Earlier version"', false !== strpos( forkposter_badge_html( $idea ), 'forkposter-badge--superseded' ) );
$notice = forkposter_notices_html( $idea, 'single' );
check( 'with an update too: notice has both lines', false !== strpos( $notice, get_permalink( $update ) ) && false !== strpos( $notice, 'new directions' ) );

// Switching kinds after publishing.
update_post_meta( $culture, FORKPOSTER_META_KIND, FORKPOSTER_KIND_UPDATE );
check( 'branch switched to update leaves the branch list', wp_list_pluck( forkposter_get_branches( $idea ), 'ID' ) === array( $econ ) );
check( 'newest update still wins', forkposter_get_successor( $idea )->ID === $update );
update_post_meta( $culture, FORKPOSTER_META_KIND, FORKPOSTER_KIND_BRANCH );
check( 'switched back, it is listed again', wp_list_pluck( forkposter_get_branches( $idea ), 'ID' ) === array( $econ, $culture ) );

// Unpublishing.
wp_update_post( array( 'ID' => $update, 'post_status' => 'draft' ) );
check( 'update unpublished: back to "Branched"', 'branched' === forkposter_role( $idea )['key'] );
wp_trash_post( $econ );
wp_update_post( array( 'ID' => $culture, 'post_status' => 'draft' ) );
check( 'all branches gone: original restored', ! forkposter_has_moved_on( $idea ) );
check( 'state term removed', ! has_term( FORKPOSTER_TERM_SUPERSEDED, FORKPOSTER_TAXONOMY, $idea ) );
check( 'optional tag removed', ! has_term( 'superseded', 'post_tag', $idea ) );

// Classic editor: changing the kind of a draft fork.
ob_start();
forkposter_render_meta_box( get_post( $culture ) );
$box = ob_get_clean();
check( 'meta box shows the kind, branch selected', (bool) preg_match( '#value="branch"\s+checked#', $box ) );
$_POST = array(
	'forkposter_meta_box_nonce' => wp_create_nonce( 'forkposter_save_meta_box' ),
	'forkposter_kind'           => 'update',
);
forkposter_save_meta_box( $culture, get_post( $culture ) );
check( 'meta box saves the kind', FORKPOSTER_KIND_UPDATE === forkposter_get_kind( $culture ) );
$_POST = array();

// ---------------------------------------------------------------------------
section( 'Branching scheduled posts' );
settings( array() );

$part1 = wp_insert_post( array( 'post_title' => 'Part one', 'post_status' => 'future', 'post_date' => gmdate( 'Y-m-d H:i:s', time() + DAY_IN_SECONDS ) ) );
check( 'scheduled post is scheduled', 'future' === get_post_status( $part1 ) );
check( 'scheduled post can be branched', forkposter_can_fork( $part1, FORKPOSTER_KIND_BRANCH ) );
check( 'scheduled post cannot be updated', ! forkposter_can_fork( $part1, FORKPOSTER_KIND_UPDATE ) );
$draft = wp_insert_post( array( 'post_title' => 'Just a draft', 'post_status' => 'draft' ) );
check( 'draft still cannot be branched', ! forkposter_can_fork( $draft, FORKPOSTER_KIND_BRANCH ) );

$actions = forkposter_row_actions( array(), get_post( $part1 ) );
check( 'post list offers only Branch on a scheduled post', isset( $actions['forkposter_branch'] ) && ! isset( $actions['forkposter_fork'] ) );
ob_start();
forkposter_render_meta_box( get_post( $part1 ) );
$box = ob_get_clean();
check( 'meta box offers only branching on a scheduled post', false !== strpos( $box, 'kind=branch' ) && false === strpos( $box, 'kind=update' ) );

$part2 = forkposter_create_fork( get_post( $part1 ), FORKPOSTER_KIND_BRANCH );
check( 'branch of a scheduled post is a draft branch', 'draft' === get_post_status( $part2 ) && forkposter_is_branch( $part2 ) );
check( 'scheduled original untouched while the branch is a draft', ! forkposter_has_moved_on( $part1 ) );

$request = new WP_REST_Request( 'POST', "/forkposter/v1/posts/$part1/fork" );
check( 'REST refuses an update of a scheduled post', 403 === rest_do_request( $request )->get_status() );
$request->set_param( 'kind', 'branch' );
$response = rest_do_request( $request );
check( 'REST branches a scheduled post', 201 === $response->get_status() );
wp_delete_post( (int) ( $response->get_data()['id'] ?? 0 ), true );
$data = rest_do_request( new WP_REST_Request( 'GET', "/wp/v2/posts/$part1" ) )->get_data();
check( 'REST reports can_branch but not can_fork for a scheduled post', true === $data['forkposter']['can_branch'] && false === $data['forkposter']['can_fork'] );

// Both go live in order: part one (as the scheduler would), then part two.
wp_publish_post( $part1 );
check( 'part one is live', 'publish' === get_post_status( $part1 ) );
publish( $part2, array( 'post_title' => 'Part two' ) );
check( 'once both are live, part one lists part two', wp_list_pluck( forkposter_get_branches( $part1 ), 'ID' ) === array( $part2 ) );
check( 'part two links back to part one', false !== strpos( forkposter_notices_html( $part2, 'single' ), get_permalink( $part1 ) ) );

// ---------------------------------------------------------------------------
section( 'Version numbers' );

check( 'next 1 -> 2', '2' === forkposter_next_version( '1' ) );
check( 'next 2.0 -> 3.0', '3.0' === forkposter_next_version( '2.0' ) );
check( 'next 1.4.2 -> 2.0.0', '2.0.0' === forkposter_next_version( '1.4.2' ) );
check( 'next v9 -> v10', 'v10' === forkposter_next_version( 'v9' ) );
check( 'next of a non-number is empty', '' === forkposter_next_version( 'draft' ) );

settings( array() );
$o1 = wp_insert_post( array( 'post_title' => 'Unnumbered', 'post_status' => 'publish' ) );
$o2 = forkposter_create_fork( get_post( $o1 ) );
publish( $o2 );
check( 'off: no numbers assigned', '' === forkposter_get_version( $o1 ) && '' === forkposter_get_version( $o2 ) );
check( 'off: badge has no number', false === strpos( forkposter_badge_html( $o1 ), '·' ) );

settings( array( 'show_versions' => 1 ) );
$n1 = wp_insert_post( array( 'post_title' => 'Remote work', 'post_status' => 'publish' ) );
$n2 = forkposter_create_fork( get_post( $n1 ) );
check( 'unnumbered parent becomes 1', '1' === forkposter_get_version( $n1 ) );
check( 'fork becomes 2', '2' === forkposter_get_version( $n2 ) );
$nb = forkposter_create_fork( get_post( $n1 ) );
check( 'second fork of the same parent becomes 3', '3' === forkposter_get_version( $nb ) );
publish( $n2, array( 'post_title' => 'Remote work, revisited' ) );
forkposter_set_version( $n2, '2.0' );
$n3 = forkposter_create_fork( get_post( $n2 ) );
check( 'fork of 2.0 becomes 3.0', '3.0' === forkposter_get_version( $n3 ) );

check( 'label uses the format', 'v.2.0' === forkposter_version_label( $n2 ) );
check( 'badge on original includes v.1', false !== strpos( forkposter_badge_html( $n1 ), 'Earlier version · v.1' ) );
check( 'badge on fork includes v.2.0', false !== strpos( forkposter_badge_html( $n2 ), 'Revised · v.2.0' ) );
check( "original's notice links to “… (v.2.0)”", false !== strpos( forkposter_notices_html( $n1, 'single' ), 'Remote work, revisited (v.2.0)' ) );
check( "fork's notice links to “… (v.1)”", false !== strpos( forkposter_notices_html( $n2, 'single' ), 'Remote work (v.1)' ) );
$states = forkposter_post_states( array(), get_post( $n1 ) );
check( 'post list state includes the number', 'Earlier version · v.1' === ( $states['forkposter_superseded'] ?? '' ) );

settings( array( 'show_versions' => 1, 'version_format' => 'Version {version}' ) );
check( 'custom format', 'Version 2.0' === forkposter_version_label( $n2 ) );
settings( array( 'show_versions' => 1, 'version_format' => 'Version {Words}' ) );
check( 'words format, title case', 'Version Two Point Zero' === forkposter_version_label( $n2 ) );
check( 'words format, lowercase and capitals', 'twenty-one' === forkposter_format_version( '{words}', '21' ) && 'ONE HUNDRED FIVE' === forkposter_format_version( '{WORDS}', '105' ) );
check( 'words and numerals together', '3 (three)' === forkposter_format_version( '{version} ({words})', '3' ) );
settings( array( 'show_versions' => 1, 'branch_format' => 'b{version}' ) );
check( 'branch format leaves updates alone', 'v.2.0' === forkposter_version_label( $n2 ) );
update_post_meta( $n2, FORKPOSTER_META_KIND, FORKPOSTER_KIND_BRANCH );
check( 'branch format applies to branches', 'b2.0' === forkposter_version_label( $n2 ) );
check( 'branch format applies to the branched original', 'b1' === forkposter_version_label( $n1 ) && false !== strpos( forkposter_badge_html( $n1 ), 'Branched · b1' ) );
settings( array( 'show_versions' => 1, 'branch_format' => 'Branch {WORDS}' ) );
check( 'branch format takes word codes', 'Branch TWO POINT ZERO' === forkposter_version_label( $n2 ) );
settings( array( 'show_versions' => 1, 'branch_format' => 'b{version}' ) );
$o1 = wp_insert_post( array( 'post_title' => 'Lone original', 'post_status' => 'publish' ) );
forkposter_set_version( $o1, '1' );
$o2 = forkposter_create_fork( get_post( $o1 ), FORKPOSTER_KIND_BRANCH );
wp_update_post( array( 'ID' => $o2, 'post_status' => 'future', 'post_date' => gmdate( 'Y-m-d H:i:s', time() + WEEK_IN_SECONDS ), 'edit_date' => true ) );
check( 'a scheduled branch leaves the original on the version format on the site', 'v.1' === forkposter_version_label( $o1 ) );
require_once ABSPATH . 'wp-admin/includes/class-wp-screen.php';
require_once ABSPATH . 'wp-admin/includes/screen.php';
$GLOBALS['current_screen'] = WP_Screen::get( 'posts_page_forkposter-versions' );
check( 'a scheduled branch puts the original on the branch format in the admin', 'b1' === forkposter_version_label( $o1 ) && 'b2' === forkposter_version_label( $o2 ) );
unset( $GLOBALS['current_screen'] );
simulate_query( array( 'p' => $o2, 'preview' => 'true' ) );
check( 'previewing the scheduled branch shows the original as it will be at launch', 'b1' === forkposter_version_label( $o1 ) && false !== strpos( forkposter_notices_html( $o2, 'single' ), 'Lone original (b1)' ) );
check( 'previewing the scheduled branch shows its branch badge', false !== strpos( forkposter_badge_html( $o2 ), 'Branch · b2' ) );
check( 'previewing the scheduled branch lists it in the history', wp_list_pluck( forkposter_get_history( $o1 )['branches'], 'ID' ) === array( $o2 ) );
check( 'a preview changes nothing stored', array() === get_post_meta( $o1, FORKPOSTER_META_BRANCHED_INTO ) && ! has_term( FORKPOSTER_TERM_SUPERSEDED, FORKPOSTER_TAXONOMY, $o1 ) );
simulate_query( array( 'p' => $o1 ) );
check( 'outside the preview the site is unchanged', 'v.1' === forkposter_version_label( $o1 ) && '' === forkposter_badge_html( $o2 ) );
wp_publish_post( $o2 ); // What WP-Cron does when the scheduled time comes.
check( 'once the scheduled branch goes live, the site matches what the admin showed', 'b1' === forkposter_version_label( $o1 ) && 'b2' === forkposter_version_label( $o2 ) && false !== strpos( forkposter_badge_html( $o1 ), 'Branched · b1' ) );
settings( array( 'show_versions' => 1 ) );
check( 'empty branch format falls back to the version format', 'v.2.0' === forkposter_version_label( $n2 ) );
update_post_meta( $n2, FORKPOSTER_META_KIND, FORKPOSTER_KIND_UPDATE );
settings( array( 'show_versions' => 1 ) );

$GLOBALS['post'] = get_post( $n2 );
setup_postdata( $GLOBALS['post'] );
$history = do_shortcode( '[forkposter_history]' );
check( 'history shortcode lists numbered versions', false !== strpos( $history, 'Remote work (v.1)' ) && false !== strpos( $history, '(v.2.0)' ) );
$block = do_blocks( '<!-- wp:forkposter/history /-->' );
check( 'history block renders on a post with versions', false !== strpos( $block, 'wp-block-forkposter-history' ) );
wp_reset_postdata();
$solo = wp_insert_post( array( 'post_title' => 'Standalone', 'post_status' => 'publish' ) );
check( 'history renders nothing on a post without versions', '' === forkposter_history_html( $solo ) );
check( 'series renders nothing on a post without branches', '' === forkposter_series_html( $solo ) && '' === forkposter_series_html( $n2 ) );

// ---------------------------------------------------------------------------
section( 'Classic editor meta box' );

ob_start();
forkposter_render_meta_box( get_post( $n2 ) );
$box = ob_get_clean();
check( 'version field shows the stored number', false !== strpos( $box, 'name="forkposter_version" value="2.0"' ) );
update_post_meta( $n2, FORKPOSTER_META_NOTE, 'keep me' );
$_POST = array(
	'forkposter_meta_box_nonce' => wp_create_nonce( 'forkposter_save_meta_box' ),
	'forkposter_version'        => ' 2.1 ',
);
forkposter_save_meta_box( $n2, get_post( $n2 ) );
check( 'saving trims the number', '2.1' === forkposter_get_version( $n2 ) );
check( 'saving without the note field keeps the note', 'keep me' === get_post_meta( $n2, FORKPOSTER_META_NOTE, true ) );
check( 'meta box shows the subtitle field on a fork', false !== strpos( $box, 'name="forkposter_subtitle"' ) );
$_POST = array(
	'forkposter_meta_box_nonce' => wp_create_nonce( 'forkposter_save_meta_box' ),
	'forkposter_subtitle'       => ' Second look ',
);
forkposter_save_meta_box( $n2, get_post( $n2 ) );
check( 'meta box saves the subtitle', 'Second look' === forkposter_get_subtitle( $n2 ) );
forkposter_set_subtitle( $n2, '' );
ob_start();
forkposter_render_meta_box( get_post( $solo ) );
check( 'meta box hides the subtitle field on a post without versions', false === strpos( ob_get_clean(), 'forkposter_subtitle' ) );
$_POST = array();
forkposter_set_version( $n2, '2.0' );

// ---------------------------------------------------------------------------
section( 'Block editor data' );

$registered = get_registered_meta_keys( 'post', 'post' );
check( 'version meta is exposed to the block editor', ! empty( $registered[ FORKPOSTER_META_VERSION ]['show_in_rest'] ) );
check( 'note meta is exposed to the block editor', ! empty( $registered[ FORKPOSTER_META_NOTE ]['show_in_rest'] ) );
check( 'subtitle meta is exposed to the block editor', ! empty( $registered[ FORKPOSTER_META_SUBTITLE ]['show_in_rest'] ) );
check( 'version meta is kept in revisions', ! empty( $registered[ FORKPOSTER_META_VERSION ]['revisions_enabled'] ) );
$data = forkposter_editor_data( get_post( $n2 ) );
check( 'panel data names the parent', $data['parent'] && $data['parent']['id'] === $n1 );
check( 'panel data includes a compare link', false !== strpos( $data['compareUrl'], 'from=' . $n1 ) );

// ---------------------------------------------------------------------------
section( 'REST API' );
settings( array( 'show_versions' => 1 ) );

$r1 = wp_insert_post( array( 'post_title' => 'App original', 'post_status' => 'publish' ) );

$request = new WP_REST_Request( 'POST', "/forkposter/v1/posts/$r1/fork" );
$request->set_param( 'kind', 'branch' );
$response = rest_do_request( $request );
$r2       = (int) ( $response->get_data()['id'] ?? 0 );
check( 'fork endpoint creates a draft', 201 === $response->get_status() && 'draft' === get_post_status( $r2 ) );
check( 'fork endpoint sets the kind', forkposter_is_branch( $r2 ) );
check( 'fork endpoint responds with the post in edit context', isset( $response->get_data()['content']['raw'] ) );
check( 'fork endpoint points to the new post', false !== strpos( $response->get_headers()['Location'] ?? '', "/wp/v2/posts/$r2" ) );
check( 'draft forks cannot be forked', 403 === rest_do_request( new WP_REST_Request( 'POST', "/forkposter/v1/posts/$r2/fork" ) )->get_status() );

publish( $r2 );
$data = rest_do_request( new WP_REST_Request( 'GET', "/wp/v2/posts/$r1" ) )->get_data();
check( 'post field shows the original as branched', 'branched' === $data['forkposter']['state'] && array( $r2 ) === wp_list_pluck( $data['forkposter']['branches'], 'id' ) );
check( 'post field shows the version', '1' === $data['forkposter']['version'] );
$data = rest_do_request( new WP_REST_Request( 'GET', "/wp/v2/posts/$r2" ) )->get_data();
check( 'post field shows the fork’s parent and kind', $r1 === $data['forkposter']['parent']['id'] && 'branch' === $data['forkposter']['kind'] );
check( 'parent meta is exposed', $r1 === $data['meta'][ FORKPOSTER_META_PARENT ] );

$request = new WP_REST_Request( 'POST', "/wp/v2/posts/$r2" );
$request->set_param( 'meta', array( FORKPOSTER_META_PARENT => $v1 ) );
check( 'parent meta cannot be changed', 403 === rest_do_request( $request )->get_status() && $r1 === forkposter_get_parent_id( $r2 ) );
$request = new WP_REST_Request( 'POST', "/wp/v2/posts/$r2" );
$request->set_param( 'meta', array( FORKPOSTER_META_PARENT => $r1, FORKPOSTER_META_NOTE => 'From the app' ) );
check( 'saving the unchanged parent alongside other meta works', 200 === rest_do_request( $request )->get_status() && 'From the app' === get_post_meta( $r2, FORKPOSTER_META_NOTE, true ) );

$request = new WP_REST_Request( 'GET', '/forkposter/v1/families' );
$request->set_param( 'post', $r2 );
$families = rest_do_request( $request )->get_data();
check( 'families endpoint finds the family', 1 === count( $families ) && $r1 === $families[0]['root'] );
check( 'families endpoint lists versions in tree order', array( $r1, $r2 ) === wp_list_pluck( $families[0]['versions'], 'id' ) && $r1 === $families[0]['versions'][1]['parent'] );

wp_set_current_user( 0 );
check( 'families endpoint needs a login', 401 === rest_do_request( new WP_REST_Request( 'GET', '/forkposter/v1/families' ) )->get_status() );
check( 'fork endpoint needs a login', 401 === rest_do_request( new WP_REST_Request( 'POST', "/forkposter/v1/posts/$r1/fork" ) )->get_status() );
wp_set_current_user( 1 );

// ---------------------------------------------------------------------------
section( 'Search engine hints' );

$v2_url = get_permalink( $n2 );
simulate_query( array( 'p' => $n2 ) );
ob_start();
do_action( 'wp_head' );
$head = ob_get_clean();
check( 'fork links to its predecessor', false !== strpos( $head, 'rel="predecessor-version" href="' . get_permalink( $n1 ) . '"' ) );
check( 'fork outputs isBasedOn structured data', (bool) preg_match( '#"isBasedOn":\{[^}]*"url":"' . preg_quote( get_permalink( $n1 ), '#' ) . '"#', $head ) );
check( 'structured data includes the version', false !== strpos( $head, '"version":"2.0"' ) );
wp_reset_postdata();

// ---------------------------------------------------------------------------
section( 'Page cache clearing' );

$purged = array();
add_action(
	'forkposter_purge_post',
	function ( $post_id ) use ( &$purged ) {
		$purged[] = $post_id;
	}
);
$c1 = wp_insert_post( array( 'post_title' => 'Cache v1', 'post_status' => 'publish' ) );
$c2 = forkposter_create_fork( get_post( $c1 ) );
publish( $c2 );
check( 'publishing a fork clears the original', in_array( $c1, $purged, true ) );
$purged = array();
$c3     = forkposter_create_fork( get_post( $c2 ) );
publish( $c3 );
check( 'publishing v3 clears v2 and v1', in_array( $c2, $purged, true ) && in_array( $c1, $purged, true ) );
$purged = array();
wp_update_post( array( 'ID' => $c3, 'post_status' => 'draft' ) );
check( 'unpublishing a fork clears the earlier versions', in_array( $c2, $purged, true ) && in_array( $c1, $purged, true ) );
$before = did_action( 'forkposter_purge_all' );
settings( array( 'show_versions' => 1, 'old_label' => 'Older take' ) );
check( 'changing settings clears everything', did_action( 'forkposter_purge_all' ) > $before );
settings( array( 'show_versions' => 1 ) );

// ---------------------------------------------------------------------------
section( 'Badge colors' );

settings( array() );
check( 'no colors: no inline CSS', '' === forkposter_badge_color_css() );
$clean = forkposter_sanitize_settings( array( 'badge_color' => '#AA0000', 'badge_background' => 'red; } body { display:none' ) );
check( 'valid hex color is kept', '#AA0000' === $clean['badge_color'] );
check( 'invalid color is dropped', '' === $clean['badge_background'] );
settings( array( 'badge_color' => '#aa0000', 'badge_background' => '#fff' ) );
$css = forkposter_badge_color_css();
check( 'colors become custom properties', false !== strpos( $css, '--forkposter-badge-color:#aa0000' ) && false !== strpos( $css, '--forkposter-badge-background:#fff' ) );
check( 'custom colors are not faded', false !== strpos( $css, '--forkposter-badge-opacity:1' ) );
settings( array() );

// ---------------------------------------------------------------------------
section( 'Duplicate post plugins' );

$excluded = apply_filters( 'duplicate_post_excludelist_filter', array() );
check( 'Duplicate Post skips the parent and superseded links', in_array( FORKPOSTER_META_PARENT, $excluded, true ) && in_array( FORKPOSTER_META_SUPERSEDED_BY, $excluded, true ) );
check( 'Duplicate Post skips the state taxonomy', in_array( FORKPOSTER_TAXONOMY, apply_filters( 'duplicate_post_taxonomies_excludelist_filter', array() ), true ) );

// A plugin that copies every meta field of an earlier version.
$copy = wp_insert_post( array( 'post_title' => 'Copy of Cache v1', 'post_status' => 'publish' ) );
update_post_meta( $copy, FORKPOSTER_META_SUPERSEDED_BY, $c2 );
check( 'a copied "replaced by" link is ignored', ! forkposter_is_superseded( $copy ) && null === forkposter_get_latest( $copy ) );
check( 'the real original is unaffected', forkposter_get_successor( $c1 )->ID === $c2 );

settings( array( 'extra_tag' => 'superseded' ) );
$t1 = wp_insert_post( array( 'post_title' => 'Tagged v1', 'post_status' => 'publish' ) );
$t2 = forkposter_create_fork( get_post( $t1 ) );
publish( $t2 );
$plain_copy = wp_insert_post( array( 'post_title' => 'Plain copy', 'post_status' => 'draft', 'tags_input' => array( 'superseded' ) ) );
do_action( 'dp_duplicate_post', $plain_copy, get_post( $t1 ), 'draft' );
check( 'plain copy loses the optional tag', ! has_term( 'superseded', 'post_tag', $plain_copy ) );
$rewrite_copy = wp_insert_post( array( 'post_title' => 'Rewrite copy', 'post_status' => 'draft', 'tags_input' => array( 'superseded' ) ) );
update_post_meta( $rewrite_copy, '_dp_is_rewrite_republish_copy', $t1 );
do_action( 'dp_duplicate_post', $rewrite_copy, get_post( $t1 ), 'draft' );
check( 'Rewrite & Republish copy keeps it', has_term( 'superseded', 'post_tag', $rewrite_copy ) );

// ---------------------------------------------------------------------------
section( 'Outbooks' );
settings( array( 'show_versions' => 1 ) );

$ob1 = wp_insert_post( array( 'post_title' => 'Book piece', 'post_status' => 'publish' ) );
update_post_meta( $ob1, '_outbooks_note', 'Written the week of the flood.' );
update_post_meta( $ob1, '_outbooks_exclude', '1' );
$ob2 = forkposter_create_fork( get_post( $ob1 ) );
check( 'forks keep the book note and exclude flag', 'Written the week of the flood.' === get_post_meta( $ob2, '_outbooks_note', true ) && '1' === get_post_meta( $ob2, '_outbooks_exclude', true ) );
check( 'outline labels an unpublished fork', array( 'Fork · v.2' ) === apply_filters( 'outbooks_outline_post_labels', array(), get_post( $ob2 ) ) );
publish( $ob2 );
check( 'outline labels the earlier version', array( 'Earlier version · v.1' ) === apply_filters( 'outbooks_outline_post_labels', array(), get_post( $ob1 ) ) );
check( 'outline labels the revision', array( 'Revised · v.2' ) === apply_filters( 'outbooks_outline_post_labels', array(), get_post( $ob2 ) ) );
$solo = wp_insert_post( array( 'post_title' => 'Unforked', 'post_status' => 'publish' ) );
check( 'outline leaves other posts alone', array( 'x' ) === apply_filters( 'outbooks_outline_post_labels', array( 'x' ), get_post( $solo ) ) );

$doc = new DOMDocument( '1.0', 'UTF-8' );
$doc->loadHTML( '<?xml encoding="UTF-8"?><html><body><div id="outbooks-root">' . forkposter_notices_html( $ob1, 'single' ) . '<p>Body text.</p>' . forkposter_history_html( $ob1, 'class="wp-block-forkposter-history forkposter-history"' ) . '<p class="forkposter-noticeboard">Keep me.</p></div></body></html>' );
$root = $doc->getElementById( 'outbooks-root' );
$before = $doc->saveHTML( $root );
check( 'book content starts with a notice and history', false !== strpos( $before, '<aside' ) && false !== strpos( $before, '<nav' ) );
do_action( 'outbooks_process_dom', $root, $doc, true );
$out = $doc->saveHTML( $root );
check( 'notices and history are removed from books', false === strpos( $out, '<aside' ) && false === strpos( $out, '<nav' ) && false !== strpos( $out, 'Body text.' ) );
check( 'only whole class names are matched', false !== strpos( $out, 'Keep me.' ) );

// ---------------------------------------------------------------------------
section( 'Uninstall' );

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	define( 'WP_UNINSTALL_PLUGIN', 'forkposter/forkposter.php' );
}
include WP_PLUGIN_DIR . '/forkposter/uninstall.php';

global $wpdb;
$left = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE meta_key LIKE '\\_forkposter\\_%'" );
check( 'all plugin meta removed', 0 === $left );
check( 'settings removed', false === get_option( FORKPOSTER_OPTION ) );
check( 'state terms removed', 0 === count( get_terms( array( 'taxonomy' => FORKPOSTER_TAXONOMY, 'hide_empty' => false ) ) ) );
check( 'optional tag removed from earlier versions', ! has_term( 'superseded', 'post_tag', $t1 ) );
check( 'posts themselves kept', 'publish' === get_post_status( $t1 ) && 'publish' === get_post_status( $t2 ) );

// ---------------------------------------------------------------------------
restore_error_handler();
section( 'PHP warnings from plugin code' );
check( 'none' . ( $fp_php_errors ? ': ' . implode( '; ', array_unique( $fp_php_errors ) ) : '' ), ! $fp_php_errors );

echo "\n" . ( $fp_failures ? "$fp_failures FAILED" : 'ALL PASSED' ) . "\n";
