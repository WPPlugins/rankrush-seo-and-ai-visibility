<?php
/**
 * The one table every admin screen prints (wp-admin's own list-table look).
 *
 *   rankrush_admin_table( $columns, $rows, $empty = '' )
 *
 * $columns: a list of columns, each
 *   label  the header text
 *   text   callable( $row ): string, printed escaped
 *   href   callable( $row ): string, optional: the text becomes a link to it (new tab), '' for no link
 *   code   bool, optional: the text in <code>
 *   render callable( $row ), optional, instead of text: prints the cell itself and must escape what it prints
 *          (row actions, a share bar)
 *   num    bool, optional: a number column (right-aligned)
 *   warn   callable( $row ): bool, optional: highlight the cell
 *   width  string, optional: a CSS width for the column, e.g. '9em'
 *   class  string, optional: a class on the column's header and cells
 * $rows: the rows, any shape the callables read.
 * $empty: the line shown when there are no rows ('' prints nothing).
 *
 * Paged screens put rankrush_admin_tablenav() above and below it, with the links from rankrush_admin_paging().
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** The class a column's header and cells carry. */
function rankrush_admin_column_class( $column ) {
	return trim( ( ! empty( $column['num'] ) ? 'num ' : '' ) . ( isset( $column['class'] ) ? (string) $column['class'] : '' ) );
}

function rankrush_admin_table( $columns, $rows, $empty = '' ) {
	if ( ! $rows && '' === $empty ) {
		return;
	}
	?>
	<table class="wp-list-table widefat fixed striped rankrush-table">
		<thead>
			<tr>
				<?php foreach ( $columns as $column ) : ?>
					<th scope="col" class="<?php echo esc_attr( rankrush_admin_column_class( $column ) ); ?>"<?php echo ! empty( $column['width'] ) ? ' style="width:' . esc_attr( $column['width'] ) . '"' : ''; ?>><?php echo esc_html( $column['label'] ); ?></th>
				<?php endforeach; ?>
			</tr>
		</thead>
		<tbody>
			<?php if ( ! $rows ) : ?>
				<tr><td colspan="<?php echo esc_attr( (string) count( $columns ) ); ?>"><?php echo esc_html( $empty ); ?></td></tr>
			<?php endif; ?>
			<?php foreach ( $rows as $row ) : ?>
				<tr>
					<?php foreach ( $columns as $column ) : ?>
						<?php
						$class = rankrush_admin_column_class( $column );
						if ( ! empty( $column['warn'] ) && call_user_func( $column['warn'], $row ) ) {
							$class .= ' rankrush-table__warn';
						}
						?>
						<td class="<?php echo esc_attr( trim( $class ) ); ?>">
							<?php
							if ( ! empty( $column['render'] ) ) {
								call_user_func( $column['render'], $row );
							} else {
								$text = (string) call_user_func( $column['text'], $row );
								$href = ! empty( $column['href'] ) ? (string) call_user_func( $column['href'], $row ) : '';
								$text = ! empty( $column['code'] ) ? '<code>' . esc_html( $text ) . '</code>' : esc_html( $text );
								if ( '' !== $href ) {
									echo '<a href="' . esc_url( $href ) . '" target="_blank" rel="noopener">' . $text . '</a>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- $text is escaped just above.
								} else {
									echo $text; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped just above.
								}
							}
							?>
						</td>
					<?php endforeach; ?>
				</tr>
			<?php endforeach; ?>
		</tbody>
	</table>
	<?php
}

/**
 * The page links of a paged screen ('' when everything fits on one page).
 *
 * @param int    $total    Rows in all.
 * @param int    $per_page Rows a page.
 * @param int    $current  The page shown.
 * @param string $base     The screen's URL (filters included); `paged` is added. A fragment ("#pages") is kept at the end.
 */
function rankrush_admin_paging( $total, $per_page, $current, $base ) {
	$pages = (int) ceil( $total / max( 1, $per_page ) );
	if ( $pages <= 1 ) {
		return '';
	}
	$parts = explode( '#', $base, 2 );
	return (string) paginate_links(
		array(
			'base'    => add_query_arg( 'paged', '%#%', $parts[0] ) . ( isset( $parts[1] ) ? '#' . $parts[1] : '' ),
			'format'  => '',
			'current' => min( max( 1, $current ), $pages ),
			'total'   => $pages,
		)
	);
}

/**
 * The bar above (with the row count) or below a paged table.
 *
 * @param string $paging     rankrush_admin_paging().
 * @param string $count_text "120 pages", shown on the top bar only; '' on the bottom bar.
 */
function rankrush_admin_tablenav( $paging, $count_text = '' ) {
	if ( '' === $count_text ) {
		if ( '' !== $paging ) {
			echo '<div class="tablenav bottom"><div class="tablenav-pages">' . wp_kses_post( $paging ) . '</div></div>';
		}
		return;
	}
	echo '<div class="tablenav top"><div class="tablenav-pages"><span class="displaying-num">' . esc_html( $count_text ) . '</span> ' . wp_kses_post( $paging ) . '</div><br class="clear" /></div>';
}

/**
 * The column every log screen shows a stored page path in: a link to the page on this site, or the overflow bucket
 * worded when the path is $overflow.
 *
 * @param string $label    The header.
 * @param string $overflow The module's overflow path ('*').
 * @return array A rankrush_admin_table() column reading $row['path'].
 */
function rankrush_admin_path_column( $label, $overflow = '*' ) {
	return array(
		'label' => $label,
		'text'  => function ( $row ) use ( $overflow ) {
			return $overflow === $row['path'] ? __( 'Other pages (past the new pages one day keeps)', 'rankrush-seo-and-ai-visibility' ) : $row['path'];
		},
		'href'  => function ( $row ) use ( $overflow ) {
			return $overflow === $row['path'] ? '' : rankrush_path_url( $row['path'] );
		},
	);
}

/**
 * A number column reading $row[ $key ].
 *
 * @param string $label    The header.
 * @param string $key      The row key.
 * @param bool   $warn_any Highlight the cell when the count is above 0 (errors, unverified reads).
 */
function rankrush_admin_count_column( $label, $key, $warn_any = false ) {
	$column = array(
		'label' => $label,
		'num'   => true,
		'text'  => function ( $row ) use ( $key ) {
			return rankrush_admin_number( $row[ $key ] );
		},
	);
	if ( $warn_any ) {
		$column['warn'] = function ( $row ) use ( $key ) {
			return (int) $row[ $key ] > 0;
		};
	}
	return $column;
}

/** A count as shown in a table. */
function rankrush_admin_number( $value ) {
	return number_format_i18n( (int) $value );
}

/**
 * The line above a table: a total and its split, e.g. "41 calls. chatgpt: 30 claude: 11".
 *
 * @param string $total The total, already worded ("41 calls.").
 * @param array  $by    name => count.
 */
function rankrush_admin_breakdown( $total, $by ) {
	$parts = array( $total );
	foreach ( (array) $by as $name => $count ) {
		$parts[] = $name . ': ' . rankrush_admin_number( $count );
	}
	echo '<p>' . esc_html( implode( ' ', $parts ) ) . '</p>';
}

/** A result count, where 0 is the signal: "none found". */
function rankrush_admin_results( $value ) {
	return 0 === (int) $value ? __( 'none found', 'rankrush-seo-and-ai-visibility' ) : rankrush_admin_number( $value );
}
