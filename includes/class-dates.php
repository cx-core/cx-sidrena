<?php

defined( 'ABSPATH' ) || exit;

final class CX_Sidrena_Dates {

	const OPTION = 'cx_sidrena_dates';

	const CHOICES = array( '10.09.2026.', '02.05.2025.' );

	const KEYWORDS = array(
		'hrana', 'prehran', 'namirnic', 'mlijek', 'mlijecn', 'kruh', 'pekar', 'tjestenin', 'slatkis', 'cokolad', 'grickal',
		'zacin', 'konzerv', 'voce', 'povrc', 'meso', 'mesn', 'sok', 'pice', 'napit', 'kava', 'caj', 'vino', 'pivo', 'alkohol',
		'kozmet', 'njega', 'sampon', 'krem', 'sapun', 'parfem', 'dezodor', 'losion', 'balzam', 'sminka', 'toalet', 'pelen',
		'maramic', 'zubn', 'brijanj', 'higijen', 'deterdz', 'ciscen', 'dezinf', 'pranj', 'rublj', 'kucanstv', 'domacinstv',
		'food', 'grocer', 'snack', 'dairy', 'bakery', 'sweets', 'chocolate', 'spice', 'juice', 'drink', 'beverage', 'coffee',
		'wine', 'beer', 'cosmetic', 'skincare', 'shampoo', 'cream', 'soap', 'perfume', 'deodorant', 'lotion', 'makeup',
		'toilet', 'diaper', 'nappies', 'tissue', 'toothpaste', 'shaving', 'hygiene', 'detergent', 'cleaning', 'disinfect',
		'laundry', 'dishwash', 'household',
		'whisk', 'viski', 'vodk', 'votk', 'liker', 'liqueur', 'liquor', 'rakij', 'konjak', 'konjac', 'cognac', 'brandy',
		'pjenus', 'sampanj', 'champag', 'prosecc', 'tonic', 'tonik', 'tequil', 'tekil', 'mezcal', 'pelinkov', 'travaric',
		'sljivovic', 'absint', 'vermut', 'vermouth', 'aperitiv', 'cider', 'jabukovac', 'koktel', 'cocktail', 'zestok',
		'lozovac', 'orahovac', 'visnjevac', 'komovic', 'grapp', 'sherry',
	);

	const KEYWORDS_WHOLE = array(
		'lice', 'lica', 'tijelo', 'tijela', 'kosa', 'kose', 'kosu', 'usne', 'nokti', 'noktiju',
		'body', 'face', 'hair', 'lips', 'skin', 'nails', 'tea',
		'rum', 'ruma', 'rumu', 'rumom', 'rumovi', 'rumova', 'rumove', 'rumovima',
		'gin', 'ginu', 'ginom', 'ginovi', 'ginova', 'ginove', 'ginovima',
		'dzin', 'dzina', 'dzinu', 'dzinom', 'dzinovi', 'dzinova', 'dzinove', 'dzinovima',
		'pica', 'picu', 'picima', 'vina', 'vinu', 'vinima', 'piva', 'pivu', 'pivima', 'kave', 'kavu', 'kavi', 'kavom',
		'spirits', 'brendi', 'brendija', 'destilat', 'destilati', 'destilata', 'destilatu', 'destilatom', 'destilatima',
		'medica', 'medice', 'medici', 'medicu', 'medicom', 'biska', 'biske', 'biski', 'bisku', 'biskom',
		'prosek', 'proseka', 'proseku', 'prosekom', 'porto', 'sake', 'amaro', 'bitter', 'bitteri',
	);

	const NOT_FOR_PEOPLE = array(
		'uredaj', 'aparat', 'stroj', 'alat', 'oprem', 'dijelov', 'rezervn', 'pribor', 'auto', 'motor', 'vozil', 'bicikl',
		'akvarij', 'jezer', 'ribnjak', 'zivotinj', 'ljubimc', 'za pse', 'za macke', 'za ptice', 'za ribe',
		'equipment', 'device', 'appliance', 'spare', 'accessor', 'vehicle', 'aquarium', 'pond',
	);

	const NOT_FOR_PEOPLE_WHOLE = array(
		'pet', 'pets', 'dog', 'dogs', 'cat', 'cats', 'tool', 'tools', 'car', 'cars',
		'case', 'casi', 'casu', 'casom', 'casama', 'casica', 'casice', 'casicu', 'casicom', 'casicama',
		'kotao', 'kotla', 'kotlu', 'kotlom', 'kotlovi', 'kotlova', 'kotlove', 'kotlovima',
	);

	const MIXED = array(
		'poklon', 'gift', 'paket', 'akcij', 'snizen', 'rasprodaj', 'razno', 'ostal', 'nekategoriz', 'uncategoriz', 'outlet',
		'bundle',
	);

	const MIXED_WHOLE = array( 'set', 'sets', 'novo', 'sale', 'mix', 'misc', 'other', 'others' );

	const SETUP_HOOK = 'cx_sidrena_dates_setup';

	const PROGRESS_OPTION = 'cx_sidrena_dates_takeover';

	const CRON_BUDGET  = 20;
	const ADMIN_BUDGET = 8;

	const STATUSES = array( 'publish', 'private', 'draft', 'pending', 'future' );

	private static $cache = array();

	public static function register() {
		add_action( 'init', array( __CLASS__, 'maybe_setup' ), 99 );
		add_action( self::SETUP_HOOK, array( __CLASS__, 'run_cron' ) );
		add_action( 'created_product_cat', array( __CLASS__, 'flush_cache' ) );
		add_action( 'edited_product_cat', array( __CLASS__, 'flush_cache' ) );
		add_action( 'edited_term_taxonomies', array( __CLASS__, 'flush_cache' ) );
		add_action( 'set_object_terms', array( __CLASS__, 'on_set_terms' ), 10, 6 );
		add_action( 'edit_terms', array( __CLASS__, 'before_term_edit' ), 10, 3 );
		add_action( 'edited_term', array( __CLASS__, 'after_term_edit' ), 10, 3 );
		add_action( 'pre_delete_term', array( __CLASS__, 'before_term_delete' ), 10, 2 );
		add_action( 'delete_term', array( __CLASS__, 'after_term_delete' ), 10, 3 );
	}

	public static function flush_cache() {
		self::$cache = array();
	}

	public static function get() {
		$o = get_option( self::OPTION, null );
		if ( ! is_array( $o ) ) {
			return null;
		}
		$map = array();
		foreach ( isset( $o['map'] ) && is_array( $o['map'] ) ? $o['map'] : array() as $term => $date ) {
			$map[ (int) $term ] = (string) $date;
		}
		$choices = isset( $o['choices'] ) && is_array( $o['choices'] ) && $o['choices'] ? array_values( array_map( 'strval', $o['choices'] ) ) : self::CHOICES;

		return array(
			'map'     => $map,
			'other'   => isset( $o['other'] ) ? (string) $o['other'] : $choices[0],
			'choices' => $choices,
			'state'   => isset( $o['state'] ) ? (string) $o['state'] : 'suggested',
			'by'      => isset( $o['by'] ) ? (string) $o['by'] : '',
			'user'    => isset( $o['user'] ) ? (int) $o['user'] : 0,
			'on'      => isset( $o['on'] ) ? (int) $o['on'] : 0,
			'frozen'  => isset( $o['frozen'] ) ? (int) $o['frozen'] : 0,
		);
	}

	public static function choices() {
		$d = self::get();

		return $d ? $d['choices'] : self::CHOICES;
	}

	public static function state() {
		$d = self::get();
		if ( ! $d ) {
			return array( 'state' => 'none', 'by' => '', 'on' => 0 );
		}

		return array( 'state' => $d['state'], 'by' => $d['by'], 'on' => $d['on'] );
	}

	public static function dates_saved() {
		$d = self::get();

		return $d && in_array( $d['state'], array( 'saved', 'taken' ), true );
	}

	public static function maybe_setup() {
		if ( null !== self::get() || ! taxonomy_exists( 'product_cat' ) ) {
			return;
		}
		if ( ! self::came_from_mjdd() && ! self::any_bazna() ) {
			list( $map, $other ) = self::suggest();
			self::store( $map, $other, self::CHOICES, 'suggested', '', 0, 0 );
			return;
		}
		if ( wp_doing_cron() || ( defined( 'WP_CLI' ) && WP_CLI ) ) {
			self::run_take_over( defined( 'WP_CLI' ) && WP_CLI ? 0 : self::CRON_BUDGET );
		} elseif ( is_admin() && function_exists( 'current_user_can' ) && CX_Sidrena_Plugin::current_user_can_manage() ) {
			self::run_take_over( self::ADMIN_BUDGET );
		} else {
			self::schedule_setup( 0 );
		}
	}

	private static function schedule_setup( $delay ) {
		if ( ! wp_next_scheduled( self::SETUP_HOOK ) ) {
			wp_schedule_single_event( time() + (int) $delay, self::SETUP_HOOK );
		}
	}

	public static function run_cron() {
		if ( null === self::get() && taxonomy_exists( 'product_cat' ) ) {
			self::run_take_over( self::CRON_BUDGET );
		}
	}

	public static function run_take_over( $budget, $max_rows = 0 ) {
		if ( null !== self::get() ) {
			return true;
		}
		if ( ! self::lock() ) {
			return false;
		}
		try {
			$done = null !== self::take_over( $budget, $max_rows );
		} finally {
			self::unlock();
		}
		if ( ! $done ) {
			self::schedule_setup( 1 );
		}

		return $done;
	}

	public static function save( array $map, $other, $user = null ) {
		$choices = self::choices();
		$clean   = array();
		foreach ( $map as $term => $date ) {
			$date = CX_Sidrena_History::parse_date( (string) $date );
			if ( ! in_array( $date, $choices, true ) || ! term_exists( (int) $term, 'product_cat' ) ) {
				return new WP_Error( 'bad_date', __( 'The date must be a real date, e.g. 10.9.2026.', 'cx-sidrena' ) );
			}
			$clean[ (int) $term ] = $date;
		}
		$other = CX_Sidrena_History::parse_date( (string) $other );
		if ( ! in_array( $other, $choices, true ) ) {
			return new WP_Error( 'bad_date', __( 'The date must be a real date, e.g. 10.9.2026.', 'cx-sidrena' ) );
		}

		$frozen = self::freeze( $clean, $other, array( 'type' => 'dates' ) )['n'];

		$user = null === $user ? get_current_user_id() : (int) $user;
		$u    = $user ? get_userdata( $user ) : false;
		self::store( $clean, $other, $choices, 'saved', $u ? (string) $u->display_name : '', $user, time() );

		return array( 'frozen' => $frozen );
	}

	private static function store( array $map, $other, array $choices, $state, $by, $user, $on, $frozen = 0 ) {
		ksort( $map );
		update_option(
			self::OPTION,
			array(
				'v'       => 1,
				'map'     => $map,
				'other'   => $other,
				'choices' => array_values( $choices ),
				'state'   => $state,
				'by'      => $by,
				'user'    => $user,
				'on'      => $on,
				'frozen'  => $frozen,
			),
			true
		);
		self::flush_cache();
	}

	public static function suggest() {
		$map   = array();
		$check = array();
		$nfp   = array();
		foreach ( self::categories() as $term ) {
			$id     = (int) $term->term_id;
			$parent = (int) $term->parent;
			$has    = $parent ? self::date_of_category( $parent, $map, self::CHOICES[0] ) : self::CHOICES[0];
			$fmcg   = self::has_word( $term->name, self::KEYWORDS, self::KEYWORDS_WHOLE );
			$own    = self::has_word( $term->name, self::NOT_FOR_PEOPLE, self::NOT_FOR_PEOPLE_WHOLE );
			$mixed  = self::has_word( $term->name, self::MIXED, self::MIXED_WHOLE );
			$above  = $parent && isset( $nfp[ $parent ] );
			if ( $own || $above ) {
				$nfp[ $id ] = true;
			}
			if ( $own ) {
				$want = self::CHOICES[0];
				if ( $fmcg ) {
					$check[ $id ] = true;
				}
			} elseif ( $fmcg && $above ) {
				$want         = self::CHOICES[0];
				$check[ $id ] = true;
			} elseif ( $fmcg ) {
				$want = self::CHOICES[1];
				if ( $mixed ) {
					$check[ $id ] = true;
				}
			} else {
				$want = $has;
				if ( $mixed ) {
					$check[ $id ] = true;
				}
			}
			if ( ! $parent || $want !== $has ) {
				$map[ $id ] = $want;
			}
		}

		return array( $map, self::CHOICES[0], $check );
	}

	private static function has_word( $name, array $starts, array $whole ) {
		$name = strtolower( remove_accents( wp_specialchars_decode( (string) $name, ENT_QUOTES ) ) );
		foreach ( $starts as $word ) {
			if ( preg_match( '/(^|[^a-z])' . preg_quote( $word, '/' ) . '/', $name ) ) {
				return true;
			}
		}
		foreach ( $whole as $word ) {
			if ( preg_match( '/(^|[^a-z])' . preg_quote( $word, '/' ) . '($|[^a-z])/', $name ) ) {
				return true;
			}
		}

		return false;
	}

	public static function take_over( $budget = 0, $max_rows = 0 ) {
		$deadline = $budget > 0 ? microtime( true ) + $budget : 0;
		$legacy  = self::legacy_date();
		$choices = self::CHOICES;
		if ( '' !== $legacy && ! in_array( $legacy, $choices, true ) ) {
			$choices[] = $legacy;
		}

		$votes    = array();
		$products = self::bazna_products();
		self::prime_terms( array_column( $products, 'cat_post' ) );
		foreach ( $products as $p ) {
			$shown = '' !== $p['own'] ? $p['own'] : $legacy;
			if ( ! in_array( $shown, $choices, true ) ) {
				continue;
			}
			foreach ( self::product_categories( $p['cat_post'] ) as $term ) {
				$votes[ $term ][ $shown ] = ( isset( $votes[ $term ][ $shown ] ) ? $votes[ $term ][ $shown ] : 0 ) + 1;
			}
		}
		list( $suggested, $unused ) = self::suggest();
		unset( $unused );
		$other = '' !== $legacy ? $legacy : self::CHOICES[0];
		$map   = array();
		foreach ( self::categories() as $term ) {
			$id = (int) $term->term_id;
			if ( ! empty( $votes[ $id ] ) ) {
				arsort( $votes[ $id ] );
				$want = (string) key( $votes[ $id ] );
			} else {
				$want = self::date_of_category( $id, $suggested, $other );
			}
			$parent = (int) $term->parent;
			if ( ! $parent || self::date_of_category( $parent, $map, $other ) !== $want ) {
				$map[ $id ] = $want;
			}
		}

		$prog = get_option( self::PROGRESS_OPTION, array() );
		$prog = is_array( $prog ) ? $prog : array();
		if ( ! $prog ) {
			$prog = array(
				'last'   => 0,
				'frozen' => 0,
				'base'   => count( self::no_own( $products ) ),
				'at'     => time(),
			);
			update_option( self::PROGRESS_OPTION, $prog, false );
		}
		$after = isset( $prog['last'] ) ? (int) $prog['last'] : 0;
		$sofar = isset( $prog['frozen'] ) ? (int) $prog['frozen'] : 0;
		$base  = isset( $prog['base'] ) ? (int) $prog['base'] : -1;
		$r     = self::freeze(
			$map,
			$other,
			array( 'type' => 'take_over' ),
			$choices,
			array(
				'after'    => $after,
				'deadline' => $deadline,
				'max'      => (int) $max_rows,
				'progress' => static function ( $last, $n ) use ( $sofar, $base ) {
					update_option( self::PROGRESS_OPTION, array( 'last' => (int) $last, 'frozen' => $sofar + (int) $n, 'base' => $base, 'at' => time() ), false );
				},
			)
		);
		$sofar += $r['n'];
		if ( ! $r['done'] ) {
			return null;
		}
		if ( $base >= 0 ) {
			$sofar = max( $sofar, $base - count( self::no_own( self::bazna_products() ) ) );
		}
		self::store( $map, $other, $choices, 'taken', '', 0, time(), $sofar );
		delete_option( self::PROGRESS_OPTION );

		return $sofar;
	}

	private static function prime_terms( array $ids ) {
		foreach ( array_chunk( array_values( array_unique( array_map( 'intval', $ids ) ) ), 500 ) as $chunk ) {
			update_object_term_cache( $chunk, 'product' );
		}
	}

	private static function freeze( array $map, $other, array $context, $choices = null, array $part = array() ) {
		$after    = isset( $part['after'] ) ? (int) $part['after'] : 0;
		$deadline = isset( $part['deadline'] ) ? (float) $part['deadline'] : 0;
		$max      = isset( $part['max'] ) ? (int) $part['max'] : 0;
		$progress = isset( $part['progress'] ) && is_callable( $part['progress'] ) ? $part['progress'] : null;

		$todo = array();
		foreach ( self::bazna_products() as $p ) {
			if ( '' === $p['own'] && $p['id'] > $after ) {
				$todo[] = $p;
			}
		}
		$keep  = get_option( self::OPTION, array() );
		$trial = is_array( $keep ) ? $keep : array();
		$trial['map']   = $map;
		$trial['other'] = $other;
		if ( null !== $choices ) {
			$trial['choices'] = array_values( $choices );
		}
		$swap = static function () use ( $trial ) {
			return $trial;
		};

		$n       = 0;
		$checked = 0;
		$last    = $after;
		foreach ( array_chunk( $todo, 200 ) as $chunk ) {
			$ids = array();
			foreach ( $chunk as $p ) {
				$ids[] = $p['id'];
				$ids[] = $p['cat_post'];
			}
			$ids = array_values( array_unique( $ids ) );
			_prime_post_caches( $ids, false, false );
			self::prime_terms( $ids );
			foreach ( $chunk as $p ) {
				if ( ( $max > 0 && $checked >= $max ) || ( $deadline > 0 && $checked > 0 && microtime( true ) > $deadline ) ) {
					if ( $progress ) {
						call_user_func( $progress, $last, $n );
					}
					return array( 'n' => $n, 'done' => false, 'last' => $last );
				}
				$id   = (int) $p['id'];
				$now  = self::rule_for( $id )['date'];
				add_filter( 'pre_option_' . self::OPTION, $swap );
				try {
					$then = self::rule_for( $id )['date'];
				} finally {
					remove_filter( 'pre_option_' . self::OPTION, $swap );
				}
				if ( $then !== $now ) {
					self::store_own( array( $id ), $now, $context, false );
					++$n;
				}
				++$checked;
				$last = $id;
			}
			if ( $progress ) {
				call_user_func( $progress, $last, $n );
			}
		}

		return array( 'n' => $n, 'done' => true, 'last' => $last );
	}

	private static function store_own( array $ids, $date, array $context, $flush = true ) {
		if ( ! $ids ) {
			return;
		}
		CX_Sidrena_History::with(
			$context,
			static function () use ( $ids, $date ) {
				foreach ( $ids as $id ) {
					update_post_meta( (int) $id, CX_SIDRENA_META_DATE, $date );
				}
			}
		);
		if ( $flush ) {
			self::flush_cache();
		}
	}

	private static function legacy_date() {
		$raw = class_exists( 'CX_Sidrena_Settings' ) ? (string) CX_Sidrena_Settings::instance()->get( 'default_date' ) : '';
		$d   = CX_Sidrena_History::parse_date( $raw );

		return '' !== $d ? $d : self::CHOICES[0];
	}

	private static $pending = array();

	private static $kept = array();

	public static function kept( $id ) {
		return isset( self::$kept[ (int) $id ] ) ? self::$kept[ (int) $id ] : '';
	}

	private static function dated_by_rule( array $products ) {
		global $wpdb;
		$products = array_values( array_filter( array_map( 'intval', $products ) ) );
		if ( ! $products ) {
			return array();
		}
		$in  = "'" . implode( "','", array_map( 'esc_sql', array_merge( self::STATUSES, array( 'inherit' ) ) ) ) . "'";
		$ids = implode( ',', $products );
		$out = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT p.ID FROM {$wpdb->posts} p
				JOIN {$wpdb->postmeta} pr ON pr.post_id = p.ID AND pr.meta_key = %s AND pr.meta_value <> ''
				LEFT JOIN {$wpdb->postmeta} dt ON dt.post_id = p.ID AND dt.meta_key = %s
				WHERE ( ( p.post_type = 'product' AND p.ID IN ({$ids}) ) OR ( p.post_type = 'product_variation' AND p.post_parent IN ({$ids}) ) )
				AND p.post_status IN ({$in}) AND ( dt.meta_value IS NULL OR TRIM( dt.meta_value ) = '' ) ORDER BY p.ID",
				CX_SIDRENA_META_PRICE,
				CX_SIDRENA_META_DATE
			)
		);

		return array_map( 'intval', (array) $out );
	}

	private static function keep_shown( array $before, $reason ) {
		$n = 0;
		self::flush_cache();
		foreach ( $before as $id => $date ) {
			if ( '' !== trim( (string) get_post_meta( (int) $id, CX_SIDRENA_META_DATE, true ) ) ) {
				continue;
			}
			if ( self::date_for( (int) $id )['date'] !== $date ) {
				self::store_own( array( (int) $id ), (string) $date, array( 'type' => 'dates', 'reason' => $reason ) );
				self::$kept[ (int) $id ] = (string) $date;
				++$n;
			}
		}

		return $n;
	}

	public static function on_set_terms( $object_id, $terms, $tt_ids, $taxonomy, $append = false, $old_tt_ids = array() ) {
		unset( $terms, $append );
		if ( 'product_cat' !== $taxonomy ) {
			return;
		}
		$object_id = (int) $object_id;
		self::flush_cache();
		$old = array_map( 'intval', (array) $old_tt_ids );
		$new = array_map( 'intval', (array) $tt_ids );
		sort( $old );
		sort( $new );
		if ( ! $old || $old === $new || null === self::get() || 'product' !== get_post_type( $object_id ) ) {
			return;
		}
		$items = self::dated_by_rule( array( $object_id ) );
		if ( ! $items ) {
			return;
		}
		global $wpdb;
		$old_terms = $wpdb->get_col( 'SELECT term_id FROM ' . $wpdb->term_taxonomy . ' WHERE term_taxonomy_id IN (' . implode( ',', $old ) . ')' );
		$default   = (int) get_option( 'default_product_cat', 0 );
		self::$cache[ 'pc' . $object_id ] = array_values( array_diff( array_map( 'intval', (array) $old_terms ), array( $default ) ) );
		$before                           = array();
		foreach ( $items as $id ) {
			$before[ $id ] = self::date_for( $id )['date'];
		}
		self::keep_shown( $before, 'category changed' );
	}

	private static function shown_below( $term ) {
		global $wpdb;
		$terms = array_merge( array( (int) $term ), array_map( 'intval', (array) get_term_children( (int) $term, 'product_cat' ) ) );
		$tts   = $wpdb->get_col( "SELECT term_taxonomy_id FROM {$wpdb->term_taxonomy} WHERE taxonomy = 'product_cat' AND term_id IN (" . implode( ',', $terms ) . ')' );
		if ( ! $tts ) {
			return array();
		}
		$products = $wpdb->get_col( "SELECT DISTINCT object_id FROM {$wpdb->term_relationships} WHERE term_taxonomy_id IN (" . implode( ',', array_map( 'intval', $tts ) ) . ')' );
		$before   = array();
		self::flush_cache();
		foreach ( self::dated_by_rule( (array) $products ) as $id ) {
			$before[ $id ] = self::date_for( $id )['date'];
		}

		return $before;
	}

	public static function before_term_edit( $term_id, $taxonomy, $args = array() ) {
		if ( 'product_cat' !== $taxonomy || null === self::get() ) {
			return;
		}
		$term = get_term( (int) $term_id, 'product_cat' );
		if ( ! $term instanceof WP_Term || ( is_array( $args ) && isset( $args['parent'] ) && (int) $args['parent'] === (int) $term->parent ) ) {
			return;
		}
		self::$pending[ 'edit' . (int) $term_id ] = self::shown_below( (int) $term_id );
	}

	public static function after_term_edit( $term_id, $tt_id, $taxonomy ) {
		unset( $tt_id );
		if ( 'product_cat' !== $taxonomy ) {
			return;
		}
		$key = 'edit' . (int) $term_id;
		if ( isset( self::$pending[ $key ] ) ) {
			$before = self::$pending[ $key ];
			unset( self::$pending[ $key ] );
			self::keep_shown( $before, 'category moved' );
		}
	}

	public static function before_term_delete( $term_id, $taxonomy ) {
		if ( 'product_cat' === $taxonomy && null !== self::get() ) {
			self::$pending[ 'del' . (int) $term_id ] = self::shown_below( (int) $term_id );
		}
	}

	public static function after_term_delete( $term_id, $tt_id, $taxonomy ) {
		unset( $tt_id );
		if ( 'product_cat' !== $taxonomy ) {
			return;
		}
		$key = 'del' . (int) $term_id;
		if ( isset( self::$pending[ $key ] ) ) {
			$before = self::$pending[ $key ];
			unset( self::$pending[ $key ] );
			self::keep_shown( $before, 'category deleted' );
		}
	}

	private static function lock() {
		global $wpdb;
		$name     = self::OPTION . '_setup.lock';
		$suppress = $wpdb->suppress_errors( true );
		$ins      = $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->options} ( option_name, option_value, autoload ) VALUES ( %s, %s, 'no' )", $name, (string) time() ) );
		$wpdb->suppress_errors( $suppress );
		if ( $ins ) {
			return true;
		}
		$at = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $name ) );
		if ( null === $at || (int) $at > time() - 300 ) {
			return false;
		}

		return 1 === (int) $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND option_value = %s", (string) time(), $name, (string) $at ) );
	}

	private static function unlock() {
		global $wpdb;
		$wpdb->delete( $wpdb->options, array( 'option_name' => self::OPTION . '_setup.lock' ) );
	}

	private static function any_bazna() {
		global $wpdb;
		$in = "'" . implode( "','", array_map( 'esc_sql', array_merge( self::STATUSES, array( 'inherit' ) ) ) ) . "'";

		return (bool) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT 1 FROM {$wpdb->postmeta} pr JOIN {$wpdb->posts} p ON p.ID = pr.post_id
				WHERE pr.meta_key = %s AND pr.meta_value <> '' AND p.post_type IN ('product','product_variation')
				AND p.post_status IN ({$in}) LIMIT 1",
				CX_SIDRENA_META_PRICE
			)
		);
	}

	private static function came_from_mjdd() {
		return CX_Sidrena_History::mjdd_since() > 0;
	}

	private static function categories( $with_products = false ) {
		$key = 'cats' . (int) $with_products;
		if ( isset( self::$cache[ $key ] ) ) {
			return self::$cache[ $key ];
		}
		$terms = get_terms(
			array(
				'taxonomy'   => 'product_cat',
				'hide_empty' => false,
				'orderby'    => 'name',
				'order'      => 'ASC',
			)
		);
		$terms   = is_array( $terms ) ? $terms : array();
		$default = (int) get_option( 'default_product_cat', 0 );
		$by      = array();
		foreach ( $terms as $t ) {
			if ( (int) $t->term_id !== $default ) {
				$by[ (int) $t->parent ][] = $t;
			}
		}
		$out  = array();
		$depths = array();
		$walk   = static function ( $parent, $depth ) use ( &$walk, &$out, &$depths, $by ) {
			foreach ( isset( $by[ $parent ] ) ? $by[ $parent ] : array() as $t ) {
				$depths[ (int) $t->term_id ] = $depth;
				$out[]                       = $t;
				$walk( (int) $t->term_id, $depth + 1 );
			}
		};
		$walk( 0, 0 );
		self::$cache['depth'] = $depths;
		if ( $with_products ) {
			$counts = self::category_counts();
			$out    = array_values(
				array_filter(
					$out,
					static function ( $t ) use ( $counts ) {
						return ! empty( $counts[ (int) $t->term_id ] );
					}
				)
			);
		}
		self::$cache[ $key ] = $out;

		return $out;
	}

	private static function category_counts() {
		if ( isset( self::$cache['counts'] ) ) {
			return self::$cache['counts'];
		}
		global $wpdb;
		$in   = "'" . implode( "','", array_map( 'esc_sql', self::STATUSES ) ) . "'";
		$rows = $wpdb->get_results(
			"SELECT tt.term_id, tr.object_id FROM {$wpdb->term_relationships} tr
			JOIN {$wpdb->term_taxonomy} tt ON tt.term_taxonomy_id = tr.term_taxonomy_id AND tt.taxonomy = 'product_cat'
			JOIN {$wpdb->posts} p ON p.ID = tr.object_id AND p.post_type = 'product' AND p.post_status IN ({$in})"
		);
		$sets = array();
		foreach ( (array) $rows as $r ) {
			$term = (int) $r->term_id;
			foreach ( array_merge( array( $term ), self::ancestors( $term ) ) as $t ) {
				$sets[ $t ][ (int) $r->object_id ] = true;
			}
		}
		$counts = array();
		foreach ( $sets as $t => $ids ) {
			$counts[ $t ] = count( $ids );
		}
		self::$cache['counts'] = $counts;

		return $counts;
	}

	private static function ancestors( $term ) {
		$key = 'anc' . (int) $term;
		if ( ! isset( self::$cache[ $key ] ) ) {
			self::$cache[ $key ] = array_map( 'intval', get_ancestors( (int) $term, 'product_cat', 'taxonomy' ) );
		}

		return self::$cache[ $key ];
	}

	private static function date_of_category( $term, array $map, $fallback ) {
		foreach ( array_merge( array( (int) $term ), self::ancestors( $term ) ) as $t ) {
			if ( isset( $map[ $t ] ) ) {
				return $map[ $t ];
			}
		}

		return $fallback;
	}

	public static function rows() {
		$d      = self::get();
		$map    = $d ? $d['map'] : self::suggest()[0];
		$other  = $d ? $d['other'] : self::CHOICES[0];
		$check  = ( ! $d || 'suggested' === $d['state'] ) ? self::suggest()[2] : array();
		$counts = self::category_counts();
		$rows   = array();
		foreach ( self::categories( true ) as $t ) {
			$id   = (int) $t->term_id;
			$from = 'other';
			foreach ( array_merge( array( $id ), self::ancestors( $id ) ) as $a ) {
				if ( isset( $map[ $a ] ) ) {
					$from = $a;
					break;
				}
			}
			$rows[] = array(
				'term_id'        => $id,
				'name'           => (string) $t->name,
				'parent'         => (int) $t->parent,
				'depth'          => isset( self::$cache['depth'][ $id ] ) ? (int) self::$cache['depth'][ $id ] : 0,
				'count'          => isset( $counts[ $id ] ) ? (int) $counts[ $id ] : 0,
				'date'           => self::date_of_category( $id, $map, $other ),
				'set'            => $from === $id,
				'inherited_from' => $from === $id ? 0 : $from,
				'check'          => isset( $check[ $id ] ),
			);
		}
		$rows[] = array(
			'term_id'        => 0,
			'name'           => 'other',
			'parent'         => 0,
			'depth'          => 0,
			'count'          => self::other_count(),
			'date'           => $other,
			'set'            => true,
			'inherited_from' => 0,
			'check'          => false,
		);

		return $rows;
	}

	private static function other_count() {
		global $wpdb;
		$default = (int) get_option( 'default_product_cat', 0 );
		$in      = "'" . implode( "','", array_map( 'esc_sql', self::STATUSES ) ) . "'";

		return (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$wpdb->posts} p WHERE p.post_type = 'product' AND p.post_status IN ({$in})
				AND NOT EXISTS ( SELECT 1 FROM {$wpdb->term_relationships} tr
					JOIN {$wpdb->term_taxonomy} tt ON tt.term_taxonomy_id = tr.term_taxonomy_id AND tt.taxonomy = 'product_cat'
					WHERE tr.object_id = p.ID AND tt.term_id <> %d )",
				$default
			)
		);
	}

	private static function product_categories( $post ) {
		$key = 'pc' . (int) $post;
		if ( ! isset( self::$cache[ $key ] ) ) {
			$terms   = get_the_terms( (int) $post, 'product_cat' );
			$ids     = is_array( $terms ) ? wp_list_pluck( $terms, 'term_id' ) : array();
			$default = (int) get_option( 'default_product_cat', 0 );
			self::$cache[ $key ] = array_values( array_diff( array_map( 'intval', $ids ), array( $default ) ) );
		}

		return self::$cache[ $key ];
	}

	public static function date_for( $id ) {
		$id   = (int) $id;
		$rule = self::rule_for( $id );
		$own  = trim( (string) get_post_meta( $id, CX_SIDRENA_META_DATE, true ) );
		$out  = array(
			'date'           => $rule['date'],
			'from'           => $rule['from'],
			'rule_date'      => $rule['date'],
			'rule_from'      => $rule['from'],
			'two_categories' => $rule['two'],
		);
		if ( '' !== $own ) {
			$parsed      = CX_Sidrena_History::parse_date( $own );
			$out['date'] = '' !== $parsed ? $parsed : $own;
			$out['from'] = 'own';
			$izvor = get_post_meta( $id, CX_Sidrena_History::IZVOR_META, true );
			if ( $out['date'] === $rule['date'] && is_array( $izvor ) && in_array( isset( $izvor['date_from'] ) ? $izvor['date_from'] : '', array( 'category', 'added', 'other' ), true ) ) {
				$out['from'] = (string) $izvor['date_from'];
			}
		}

		return $out;
	}

	public static function rule_date( $id ) {
		return self::rule_for( (int) $id )['date'];
	}

	private static function rule_for( $id ) {
		$d = self::get();
		if ( ! $d ) {
			return array(
				'date' => self::legacy_date(),
				'from' => 'other',
				'two'  => false,
			);
		}
		$post = (int) ( 'product_variation' === get_post_type( $id ) ? wp_get_post_parent_id( $id ) : $id );
		$cats = self::product_categories( $post );
		$have = array();
		foreach ( $cats as $t ) {
			$have[ self::date_of_category( $t, $d['map'], $d['other'] ) ] = true;
		}
		$have = array_keys( $have );
		usort(
			$have,
			static function ( $a, $b ) {
				return self::ymd( $a ) - self::ymd( $b );
			}
		);
		$date = $have ? $have[0] : $d['other'];
		$from = $have ? 'category' : 'other';

		$added = self::added_date( $id );
		if ( '' !== $added && self::ymd( $added ) > self::ymd( $date ) ) {
			$date = $added;
			$from = 'added';
		}

		return array(
			'date' => $date,
			'from' => $from,
			'two'  => count( $have ) > 1,
		);
	}

	public static function added_date( $id ) {
		$post = get_post( (int) $id );
		if ( ! $post ) {
			return '';
		}
		$ts = '0000-00-00 00:00:00' !== $post->post_date_gmt ? get_post_time( 'U', true, $post ) : get_post_timestamp( $post );

		return $ts ? wp_date( 'd.m.Y.', (int) $ts ) : '';
	}

	private static function ymd( $date ) {
		return preg_match( '/^(\d{1,2})\.(\d{1,2})\.(\d{4})\.?$/', trim( (string) $date ), $m ) ? (int) sprintf( '%04d%02d%02d', $m[3], $m[2], $m[1] ) : 0;
	}

	public static function fills_on_save( $product ) {
		if ( ! $product instanceof WC_Product || ! $product->get_id() ) {
			return false;
		}
		if ( $product->is_type( array( 'variable', 'grouped', 'variable-subscription' ) ) ) {
			return false;
		}
		if ( ! CX_Sidrena_Settings::instance()->is_auto_fill_enabled() ) {
			return false;
		}
		if ( '' !== CX_Sidrena_Product_Meta::instance()->get_price( $product->get_id() ) ) {
			return false;
		}

		return self::is_new( $product->get_id() );
	}

	public static function is_new( $id ) {
		return ! CX_Sidrena_Product_Meta::existed_before_install( (int) $id );
	}

	public static function two_categories( $page = 1, $per_page = 50 ) {
		global $wpdb;
		$in  = "'" . implode( "','", array_map( 'esc_sql', self::STATUSES ) ) . "'";
		$ids = $wpdb->get_col(
			"SELECT tr.object_id FROM {$wpdb->term_relationships} tr
			JOIN {$wpdb->term_taxonomy} tt ON tt.term_taxonomy_id = tr.term_taxonomy_id AND tt.taxonomy = 'product_cat'
			JOIN {$wpdb->posts} p ON p.ID = tr.object_id AND p.post_type = 'product' AND p.post_status IN ({$in})
			GROUP BY tr.object_id HAVING COUNT(*) > 1 ORDER BY tr.object_id"
		);
		$ids = array_map( 'intval', (array) $ids );
		update_object_term_cache( $ids, 'product' );
		$two  = array();
		$kids = array();
		foreach ( $ids as $id ) {
			if ( ! self::rule_for( $id )['two'] ) {
				continue;
			}
			$type = get_the_terms( $id, 'product_type' );
			$var  = is_array( $type ) && in_array( $type[0]->slug, array( 'variable', 'variable-subscription' ), true );
			$two[ $id ] = $var;
			if ( $var ) {
				$kids[ $id ] = array_map( 'intval', get_posts( array( 'post_type' => 'product_variation', 'post_parent' => $id, 'post_status' => 'any', 'fields' => 'ids', 'numberposts' => -1 ) ) );
			}
		}
		$own = self::own_dates( array_merge( array_keys( $two ), $kids ? array_merge( ...array_values( $kids ) ) : array() ) );
		$hit = array();
		foreach ( $two as $id => $var ) {
			if ( $var ) {
				$every = false === array_search( '', array_map( static function ( $k ) use ( $own ) { return isset( $own[ $k ] ) ? $own[ $k ] : ''; }, $kids[ $id ] ), true );
				if ( $kids[ $id ] && $every ) {
					continue;
				}
			} elseif ( isset( $own[ $id ] ) && '' !== $own[ $id ] ) {
				continue;
			}
			$hit[] = $id;
		}
		$per_page = max( 1, (int) $per_page );

		return array(
			'ids'   => array_slice( $hit, ( max( 1, (int) $page ) - 1 ) * $per_page, $per_page ),
			'total' => count( $hit ),
		);
	}

	private static function own_dates( array $ids ) {
		global $wpdb;
		$out = array();
		foreach ( array_chunk( array_values( array_unique( array_map( 'intval', $ids ) ) ), 1000 ) as $chunk ) {
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT post_id, meta_value FROM {$wpdb->postmeta} WHERE meta_key = %s AND post_id IN (" . implode( ',', array_fill( 0, count( $chunk ), '%d' ) ) . ') ORDER BY meta_id ASC',
					array_merge( array( CX_SIDRENA_META_DATE ), $chunk )
				)
			);
			foreach ( (array) $rows as $r ) {
				$id = (int) $r->post_id;
				if ( ! isset( $out[ $id ] ) ) {
					$out[ $id ] = trim( (string) maybe_unserialize( $r->meta_value ) );
				}
			}
		}

		return $out;
	}

	private static function no_own( array $products ) {
		return array_filter(
			$products,
			static function ( $p ) {
				return '' === $p['own'];
			}
		);
	}

	private static function bazna_products() {
		global $wpdb;
		$in   = "'" . implode( "','", array_map( 'esc_sql', array_merge( self::STATUSES, array( 'inherit' ) ) ) ) . "'";
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT p.ID, p.post_type, p.post_parent, dt.meta_value AS own FROM {$wpdb->posts} p
				JOIN {$wpdb->postmeta} pr ON pr.post_id = p.ID AND pr.meta_key = %s AND pr.meta_value <> ''
				LEFT JOIN {$wpdb->postmeta} dt ON dt.post_id = p.ID AND dt.meta_key = %s
				WHERE p.post_type IN ('product','product_variation') AND p.post_status IN ({$in}) ORDER BY p.ID",
				CX_SIDRENA_META_PRICE,
				CX_SIDRENA_META_DATE
			)
		);
		$out = array();
		foreach ( (array) $rows as $r ) {
			$own   = trim( (string) $r->own );
			$p     = CX_Sidrena_History::parse_date( $own );
			$out[] = array(
				'id'       => (int) $r->ID,
				'cat_post' => 'product_variation' === $r->post_type ? (int) $r->post_parent : (int) $r->ID,
				'own'      => '' !== $p ? $p : $own,
			);
		}

		return $out;
	}
}
