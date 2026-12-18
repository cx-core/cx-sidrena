<?php

defined( 'ABSPATH' ) || exit;

class CX_Sidrena_Activator {

	const FILL_PROMPT_OPTION = 'cx_sidrena_fill_prompt';

	public static function queue_fill_prompt() {
		$autoload = false;
		update_option( self::FILL_PROMPT_OPTION, 'yes', $autoload );
	}

	public static function skip_parent_types() {
		return array(
			'variable',
			'grouped',
			'variable-subscription',
		);
	}

	public static function catalog_stats() {
		global $wpdb;

		$parents = self::skip_parent_types();
		$marks   = implode( ', ', array_fill( 0, count( $parents ), '%s' ) );
		$terms   = "SELECT 1 FROM {$wpdb->term_relationships} AS rel
			JOIN {$wpdb->term_taxonomy} AS tax ON tax.term_taxonomy_id = rel.term_taxonomy_id AND tax.taxonomy = 'product_type'
			JOIN {$wpdb->terms} AS term ON term.term_id = tax.term_id
			WHERE rel.object_id = item.ID";

		$query = "SELECT COUNT(*) AS counted,
				SUM( CASE WHEN EXISTS (
					SELECT 1 FROM {$wpdb->postmeta} AS bazna
					WHERE bazna.post_id = item.ID AND bazna.meta_key = %s AND bazna.meta_value <> ''
				) THEN 1 ELSE 0 END ) AS with_bazna
			FROM {$wpdb->posts} AS item
			WHERE item.post_type IN ( 'product', 'product_variation' )
				AND item.post_status IN ( 'publish', 'private', 'draft', 'pending', 'inherit' )
				AND EXISTS (
					SELECT 1 FROM {$wpdb->postmeta} AS reg
					WHERE reg.post_id = item.ID AND reg.meta_key = '_regular_price' AND reg.meta_value <> ''
				)
				AND ( NOT EXISTS ( {$terms} ) OR EXISTS ( {$terms} AND term.slug NOT IN ( {$marks} ) ) )";

		$args   = array_merge( array( CX_SIDRENA_META_PRICE ), $parents );
		$totals = $wpdb->get_row( $wpdb->prepare( $query, $args ), ARRAY_A );

		$eligible = is_array( $totals ) ? (int) $totals['counted'] : 0;
		$filled   = is_array( $totals ) ? (int) $totals['with_bazna'] : 0;

		return array(
			'eligible' => $eligible,
			'filled'   => $filled,
			'missing'  => $eligible - $filled,
		);
	}
}
