<?php
/**
 * The page's note from RankRush, at the top of the RankRush box on every post, page, product and category:
 *
 *   - a status line: which AI engines cite this page, for which searches ("keep these sections"), or that none do;
 *   - the page's Actions card: what to change and why, as RankRush's plan has it this week.
 *
 * RankRush decides both and pushes them; the plugin stores and shows them (CLAUDE.md rule 1). Stored as private
 * meta `_rankrush_page` written with update_metadata(), never through /wp/v2, so a push never moves a page's
 * modified date.
 *
 *   POST /rankrush/v1/page-notes { pages: [{ url, note }] }   (edit_others_posts)
 *        → { saved, cleared, unmatched: [url] }
 *        Replaces the whole set: a page that had a note and is not in this call loses it. At most 2,000 pages.
 *   note: { v: 1, at, cited: { searches: [string], engines: [token], total }, card: { title, sub, items:
 *          [guidance item] } | null, app_url }
 *   /status features += "page_notes"
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

const RANKRUSH_META_PAGE          = '_rankrush_page';
const RANKRUSH_PAGE_NOTES_INDEX   = 'rankrush_page_notes_index';
const RANKRUSH_PAGE_NOTES_MAX     = 2000;
const RANKRUSH_NOTE_SEARCHES_SHOWN = 5;

/**
 * A note as stored, or null when it carries nothing to show.
 *
 * @param mixed $note What the app sent.
 * @return array|null
 */
function rankrush_sanitize_page_note( $note ) {
	if ( ! is_array( $note ) ) {
		return null;
	}
	$cited    = isset( $note['cited'] ) && is_array( $note['cited'] ) ? $note['cited'] : array();
	$searches = array();
	foreach ( array_slice( (array) ( $cited['searches'] ?? array() ), 0, 20 ) as $search ) {
		$text = rankrush_clean_text( $search );
		if ( '' !== $text ) {
			$searches[] = $text;
		}
	}
	$engines = array();
	foreach ( array_slice( (array) ( $cited['engines'] ?? array() ), 0, 10 ) as $engine ) {
		if ( is_string( $engine ) && preg_match( '/^[a-z_]{2,24}$/', $engine ) ) {
			$engines[] = $engine;
		}
	}
	$card = null;
	if ( isset( $note['card'] ) && is_array( $note['card'] ) && ! empty( $note['card']['title'] ) ) {
		$items = json_decode( (string) rankrush_sanitize_guidance( wp_json_encode( (array) ( $note['card']['items'] ?? array() ) ) ), true );
		$card  = array(
			'title' => sanitize_text_field( (string) $note['card']['title'] ),
			'sub'   => isset( $note['card']['sub'] ) ? sanitize_text_field( (string) $note['card']['sub'] ) : '',
			'items' => is_array( $items ) ? $items : array(),
		);
	}
	if ( ! $searches && ! $card && empty( $note['cited'] ) ) {
		return null;
	}
	$app_url = isset( $note['app_url'] ) ? esc_url_raw( (string) $note['app_url'], array( 'https' ) ) : '';
	return array(
		'v'       => 1,
		'at'      => isset( $note['at'] ) ? sanitize_text_field( (string) $note['at'] ) : gmdate( 'Y-m-d\TH:i:s\Z' ),
		'cited'   => array(
			'searches' => $searches,
			'engines'  => array_values( array_unique( $engines ) ),
			'total'    => max( count( $searches ), (int) ( $cited['total'] ?? 0 ) ),
		),
		'card'    => $card,
		'app_url' => $app_url,
	);
}

/** The stored note of a post or term, or null. */
function rankrush_page_note( $object, $id ) {
	$note = json_decode( (string) get_metadata( $object, (int) $id, RANKRUSH_META_PAGE, true ), true );
	return is_array( $note ) ? $note : null;
}

/** An engine token as people know it. */
function rankrush_engine_label( $engine ) {
	$labels = array(
		'chatgpt'      => 'ChatGPT',
		'gemini'       => 'Gemini',
		'ai_overviews' => 'Google AI Overviews',
		'ai_mode'      => 'Google AI Mode',
		'perplexity'   => 'Perplexity',
		'claude'       => 'Claude',
		'copilot'      => 'Copilot',
	);
	return isset( $labels[ $engine ] ) ? $labels[ $engine ] : $engine;
}

/** The status line: who cites this page for what, or that nobody does yet. */
function rankrush_page_note_status( $cited ) {
	$searches = (array) ( $cited['searches'] ?? array() );
	if ( ! $searches ) {
		return __( 'AI does not cite this page yet for the searches RankRush tracks.', 'rankrush-seo-and-ai-visibility' );
	}
	$engines = array_map( 'rankrush_engine_label', (array) ( $cited['engines'] ?? array() ) );
	$total   = max( count( $searches ), (int) ( $cited['total'] ?? 0 ) );
	$shown   = array_map(
		function ( $search ) {
			return '“' . $search . '”';
		},
		array_slice( $searches, 0, RANKRUSH_NOTE_SEARCHES_SHOWN )
	);
	$list    = implode( ', ', $shown ) . ( $total > count( $shown ) ? ' …' : '' );
	return sprintf(
		/* translators: 1: AI engines ("ChatGPT, Google AI Overviews"), 2: a number of searches, 3: the searches */
		_n( 'Cited by %1$s for %2$s search: %3$s. Keep what this page says about it.', 'Cited by %1$s for %2$s searches: %3$s. Keep what this page says about them.', $total, 'rankrush-seo-and-ai-visibility' ),
		$engines ? implode( ', ', $engines ) : __( 'AI', 'rankrush-seo-and-ai-visibility' ),
		number_format_i18n( $total ),
		$list
	);
}

/**
 * The note at the top of the box.
 *
 * @param array|null $note         rankrush_page_note().
 * @param bool       $has_guidance The From RankRush panel already lists this card's changes (a revision is in flight):
 *                                 the card then shows its title and why only.
 */
function rankrush_render_page_note( $note, $has_guidance ) {
	if ( ! is_array( $note ) ) {
		return;
	}
	$card = isset( $note['card'] ) && is_array( $note['card'] ) ? $note['card'] : null;
	?>
	<div class="rankrush-section rankrush-note">
		<p class="rankrush-note__status"><?php echo esc_html( rankrush_page_note_status( (array) ( $note['cited'] ?? array() ) ) ); ?></p>
		<?php if ( $card ) : ?>
			<h3 class="rankrush-heading"><?php esc_html_e( 'This week in RankRush', 'rankrush-seo-and-ai-visibility' ); ?></h3>
			<p class="rankrush-note__card"><strong><?php echo esc_html( $card['title'] ); ?></strong></p>
			<?php if ( '' !== $card['sub'] ) : ?>
				<p class="description"><?php echo esc_html( $card['sub'] ); ?></p>
			<?php endif; ?>
			<?php if ( ! $has_guidance && ! empty( $card['items'] ) ) : ?>
				<ul class="rankrush-guidance">
					<?php foreach ( $card['items'] as $item ) : ?>
						<li><?php rankrush_render_guidance_head( $item ); ?></li>
					<?php endforeach; ?>
				</ul>
			<?php endif; ?>
		<?php endif; ?>
		<p class="description">
			<?php
			/* translators: %s: how long ago, e.g. "3 hours ago" */
			echo esc_html( sprintf( __( 'From RankRush, updated %s.', 'rankrush-seo-and-ai-visibility' ), rankrush_time_ago( $note['at'] ?? '' ) ) );
			?>
			<?php if ( ! empty( $note['app_url'] ) ) : ?>
				<a href="<?php echo esc_url( $note['app_url'] ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'Open in RankRush', 'rankrush-seo-and-ai-visibility' ); ?></a>
			<?php endif; ?>
		</p>
	</div>
	<?php
}

/**
 * Store the whole set of notes: each page's note on its post or term, and the note removed from every page that had
 * one and is not in this set.
 *
 * @param array $pages [{ url, note }].
 * @return array { saved, cleared, unmatched }
 */
function rankrush_save_page_notes( $pages ) {
	$saved     = array();
	$unmatched = array();
	foreach ( array_slice( (array) $pages, 0, RANKRUSH_PAGE_NOTES_MAX ) as $page ) {
		$url    = is_array( $page ) && isset( $page['url'] ) ? esc_url_raw( (string) $page['url'] ) : '';
		$note   = rankrush_sanitize_page_note( is_array( $page ) ? ( $page['note'] ?? null ) : null );
		$target = '' !== $url && $note ? rankrush_url_to_object( $url, rankrush_taxonomies() ) : null;
		if ( ! $target ) {
			if ( '' !== $url && count( $unmatched ) < 50 ) {
				$unmatched[] = $url;
			}
			continue;
		}
		update_metadata( $target['object'], $target['id'], RANKRUSH_META_PAGE, wp_slash( wp_json_encode( $note ) ) );
		$saved[ $target['object'] . ':' . $target['id'] ] = true;
	}
	$cleared = 0;
	foreach ( (array) get_option( RANKRUSH_PAGE_NOTES_INDEX, array() ) as $ref ) {
		if ( isset( $saved[ $ref ] ) ) {
			continue;
		}
		list( $object, $id ) = array_pad( explode( ':', (string) $ref, 2 ), 2, '0' );
		if ( in_array( $object, array( 'post', 'term' ), true ) && delete_metadata( $object, (int) $id, RANKRUSH_META_PAGE ) ) {
			++$cleared;
		}
	}
	update_option( RANKRUSH_PAGE_NOTES_INDEX, array_keys( $saved ), false );
	return array(
		'saved'     => count( $saved ),
		'cleared'   => $cleared,
		'unmatched' => $unmatched,
	);
}

function rankrush_rest_page_notes( WP_REST_Request $request ) {
	$params = (array) $request->get_json_params();
	if ( ! isset( $params['pages'] ) || ! is_array( $params['pages'] ) ) {
		return new WP_Error( 'rankrush_bad_notes', __( 'Send { "pages": [ { "url", "note" } ] }.', 'rankrush-seo-and-ai-visibility' ), array( 'status' => 400 ) );
	}
	return rankrush_save_page_notes( $params['pages'] );
}

add_action(
	'rest_api_init',
	function () {
		register_rest_route(
			'rankrush/v1',
			'/page-notes',
			array(
				'methods'             => 'POST',
				'callback'            => 'rankrush_rest_page_notes',
				'permission_callback' => function () {
					return current_user_can( 'edit_others_posts' );
				},
			)
		);
	}
);

rankrush_add_feature( 'page_notes', '__return_true' );
