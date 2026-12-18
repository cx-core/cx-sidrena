<?php

defined( 'ABSPATH' ) || exit;

class CX_Sidrena_Admin_Save {

	private static $instance = null;

	const KEPT_MONTH = 'cx_sidrena_kept_month';

	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}

		return self::$instance;
	}

	private static function asked( $want ) {
		return isset( $_POST['sidrena_cijena_action'] ) && $want === $_POST['sidrena_cijena_action'];
	}

	private static function posted_list( $field ) {
		$sent = isset( $_POST[ $field ] ) ? wp_unslash( $_POST[ $field ] ) : '[]';

		return json_decode( is_string( $sent ) ? $sent : '', true );
	}

	private static function remove_places( $posted, $loaded, $webshop, &$removed ) {
		$places = CX_Sidrena_Poslovnice::instance();
		$plan   = $places->plan_from_form( $posted, $loaded, $webshop );
		if ( is_wp_error( $plan ) ) {
			return $plan;
		}
		$codes = array_values( array_filter( array_map( 'strval', $plan['deleted'] ), 'strlen' ) );
		if ( array() === $codes ) {
			return null;
		}
		$lists = array(
			'catalog' => CX_Sidrena_Catalog::instance(),
			'upit'    => CX_Sidrena_Upit::instance(),
		);
		$done  = array();
		$ok    = true;
		foreach ( $lists as $list => $store ) {
			$split = $store->split_places( $codes );
			if ( null === $split ) {
				$ok = false;
				break;
			}
			if ( array() === $split['gone'] ) {
				continue;
			}
			if ( true !== $store->write_left( $split['left'], $split['read'] ) ) {
				$ok = false;
				break;
			}
			$done[ $list ] = $split;
		}
		if ( $ok && $places->write_plan( $plan ) ) {
			foreach ( $codes as $code ) {
				$removed[ $code ] = array();
			}
			if ( isset( $done['catalog'] ) ) {
				foreach ( $done['catalog']['gone'] as $row ) {
					$own = CX_Sidrena_Poslovnice::code_key( CX_Sidrena_Catalog::instance()->row_poslovnica( $row ) );
					foreach ( $codes as $code ) {
						if ( CX_Sidrena_Poslovnice::code_key( $code ) === $own ) {
							$removed[ $code ][] = $row;
							break;
						}
					}
				}
			}
			return array(
				'saved'   => $plan['written'],
				'deleted' => $plan['deleted'],
				'renamed' => $plan['renamed'],
				'gone'    => ( isset( $done['catalog'] ) ? count( $done['catalog']['gone'] ) : 0 ) + ( isset( $done['upit'] ) ? count( $done['upit']['gone'] ) : 0 ),
			);
		}
		foreach ( array_reverse( $done, true ) as $list => $split ) {
			$back = CX_Sidrena_Data_Store::read_if_sha( $list, hash( 'sha256', serialize( array_values( $split['left'] ) ) ) );
			if ( null !== $back ) {
				$lists[ $list ]->write_left( self::with_gone( $split['left'], $split['gone'] ), $back );
			}
		}

		return new WP_Error( 'cx_outlet_error', 'zauzeto' );
	}

	private static function with_gone( $left, $gone ) {
		$all = array();
		$n   = count( $left ) + count( $gone );
		$l   = 0;
		for ( $i = 0; $i < $n; $i++ ) {
			$all[] = isset( $gone[ $i ] ) ? $gone[ $i ] : $left[ $l++ ];
		}

		return $all;
	}

	private static function outlet_back( $error, $result = null, $was = null ) {
		if ( ! isset( $_POST['cx_screen'] ) || 'outlet' !== $_POST['cx_screen'] ) {
			return;
		}
		$code = isset( $_POST['cx_outlet'] ) ? sanitize_text_field( wp_unslash( $_POST['cx_outlet'] ) ) : 'webshop';
		$at   = isset( $_POST['cx_outlet_at'] ) ? (int) $_POST['cx_outlet_at'] : -1;
		$sent = isset( $_POST['sidrena_cijena_poslovnice_json'] ) ? json_decode( (string) wp_unslash( $_POST['sidrena_cijena_poslovnice_json'] ), true ) : null;
		$web  = isset( $_POST['sidrena_cijena_file_oznaka'] ) ? (string) wp_unslash( $_POST['sidrena_cijena_file_oznaka'] ) : '';
		$here = array( 'section' => 'outlet', 'outlet' => $code );
		if ( '' !== $error ) {
			$typed = is_array( $sent ) && isset( $sent[ $at ]['oznaka'] ) && is_scalar( $sent[ $at ]['oznaka'] ) ? (string) $sent[ $at ]['oznaka'] : '';
			CX_Sidrena_Admin::back( 'pricelist', $here, array( 'bad', self::outlet_refused_text( $error, $at, $typed, $web ), 'cx-pl-o-errs' ) );
		}
		if ( is_array( $was ) ) {
			foreach ( (array) $result['deleted'] as $gone ) {
				if ( CX_Sidrena_Poslovnice::code_key( $gone ) === CX_Sidrena_Poslovnice::code_key( $was['oznaka'] ) ) {
					$name = '' !== (string) $was['naziv'] ? (string) $was['naziv'] : (string) $was['oznaka'];
					$n    = isset( $result['gone'] ) ? (int) $result['gone'] : 0;
					$text = sprintf( __( 'Place of sale %s was removed.', 'cx-sidrena' ), $name );
					if ( $n > 0 ) {
						$text .= ' ' . sprintf( __( 'Additional items deleted: %d.', 'cx-sidrena' ), $n );
					}
					CX_Sidrena_Admin::back( 'pricelist', array(), array( 'ok', $text, '' ) );
				}
			}
		}
		if ( 'webshop' === $code && ! is_array( $was ) ) {
			CX_Sidrena_Admin::back( 'pricelist', $here, array( 'ok', __( 'Saved. The price list is refreshed within a minute.', 'cx-sidrena' ), '' ) );
		}
		$saved = isset( $result['saved'][ $at ] ) ? $result['saved'][ $at ] : null;
		$to    = is_array( $saved ) ? (string) $saved['oznaka'] : $code;
		if ( ! is_array( $was ) && is_array( $saved ) ) {
			$url  = wp_parse_url( CX_Sidrena_Feed_Files::instance()->get_public_url( '', $to ) );
			$path = ( isset( $url['path'] ) ? $url['path'] : '/' ) . ( isset( $url['query'] ) ? '?' . $url['query'] : '' );
			$name = '' !== (string) $saved['naziv'] ? (string) $saved['naziv'] : $to;
			CX_Sidrena_Admin::back( 'pricelist', array( 'section' => 'outlet', 'outlet' => $to ), array( 'ok', sprintf( __( 'Saved. %1$s has its own price list at %2$s.', 'cx-sidrena' ), $name, $path ), '' ) );
		}
		CX_Sidrena_Admin::back( 'pricelist', array( 'section' => 'outlet', 'outlet' => $to ), array( 'ok', __( 'Saved. The place\'s price list is refreshed within a minute.', 'cx-sidrena' ), '' ) );
	}

	private static function outlet_refused_text( $error, $at, $typed, $web ) {
		$opts  = CX_Sidrena_Settings::instance();
		$code  = strtoupper( $opts->normalize_oznaka( $typed ) );
		$mine  = array();
		$other = array();
		foreach ( explode( '|', $error ) as $part ) {
			if ( 'zauzeto' === $part ) {
				return __( 'Nothing was changed, because the places of sale were being saved somewhere else at the same moment, for example in another browser tab. What you entered is still here. Try again.', 'cx-sidrena' );
			}
			if ( 'nepotvrdeno' === $part ) {
				return __( 'The places of sale are not saved, because the page did not confirm that it had loaded all places, and saving could have deleted the ones it did not show. Your saved places have not changed. Refresh the page and make your changes again.', 'cx-sidrena' );
			}
			if ( 0 === strpos( $part, 'isti:' ) ) {
				$place = CX_Sidrena_Poslovnice::instance()->get_by_oznaka( substr( $part, 5 ) );
				return sprintf( __( 'Not saved: %s has its own price list, so the same price list for all places of sale can\'t be turned on. Turn it off and save again.', 'cx-sidrena' ), is_array( $place ) && '' !== (string) $place['naziv'] ? (string) $place['naziv'] : substr( $part, 5 ) );
			}
			if ( 'oznaka:webshop' === $part ) {
				$mine[] = sprintf( __( 'Another place of sale already has the label %s. Enter another label for the webshop: the address of the webshop\'s price list has no label, so it stays the same.', 'cx-sidrena' ), $opts->normalize_oznaka( $web ) );
				continue;
			}
			if ( 1 !== preg_match( '/^(adresa|vrsta|oznaka|arhiva|rijec):(\d+)$/', $part, $m ) ) {
				continue;
			}
			if ( (int) $m[2] !== $at ) {
				$other[ 'arhiva' === $m[1] ? 'oznaka' : $m[1] ] = true;
				continue;
			}
			switch ( $m[1] ) {
				case 'adresa':
					$mine[] = __( 'Enter the address. It goes into the official name of this place\'s price list file.', 'cx-sidrena' );
					break;
				case 'vrsta':
					$mine[] = __( 'Enter the type, e.g. prodavaonica. It goes into the official name of this place\'s price list file.', 'cx-sidrena' );
					break;
				case 'arhiva':
					$mine[] = sprintf( __( 'Old price lists in the archive have the label %s, so this place of sale would show them in its archive. Enter another one, or leave the field empty for the next free number.', 'cx-sidrena' ), $code );
					break;
				case 'rijec':
					$mine[] = sprintf( __( 'A place of sale can\'t have the label %s, because that word stands for the webshop. Enter another one, or leave the field empty for the next free number.', 'cx-sidrena' ), $code );
					break;
				default:
					$mine[] = __( 'The webshop, another place of sale or old price lists in the archive already have the label you entered, or the place has published a price list in the meantime, so its label no longer changes.', 'cx-sidrena' );
			}
		}
		$why = array(
			'adresa' => __( 'A place of sale without an address can\'t be saved, because the address goes into the official name of its price list file.', 'cx-sidrena' ),
			'vrsta'  => __( 'A place of sale without a type can\'t be saved, because the type goes into the official name of its price list file.', 'cx-sidrena' ),
			'oznaka' => __( 'The webshop, another place of sale or old price lists in the archive already have the label you entered, or the place has published a price list in the meantime, so its label no longer changes.', 'cx-sidrena' ),
			'rijec'  => __( 'A place of sale can\'t have the label WEBSHOP, because that word stands for the webshop.', 'cx-sidrena' ),
		);
		foreach ( array_keys( $other ) as $kind ) {
			$mine[] = $why[ $kind ];
		}

		return implode( ' ', array_unique( $mine ) );
	}

	public function save_places() {
		if ( ! self::asked( 'save_poslovnice' ) ) {
			return;
		}

		if ( ! CX_Sidrena_Plugin::current_user_can_manage() ) {
			return;
		}

		check_admin_referer( 'sidrena_cijena_save_poslovnice', 'sidrena_cijena_poslovnice_nonce' );

		$posted  = self::posted_list( 'sidrena_cijena_poslovnice_json' );

		$ok      = isset( $_POST['sidrena_cijena_poslovnice_ok'] ) && '1' === $_POST['sidrena_cijena_poslovnice_ok'];
		$cleared = isset( $_POST['sidrena_cijena_poslovnice_cleared'] ) && '1' === $_POST['sidrena_cijena_poslovnice_cleared'];
		if ( ! $ok || ! is_array( $posted ) || ( ! $cleared && CX_Sidrena_Poslovnice::instance()->form_empties( $posted ) ) ) {
			self::outlet_back( 'nepotvrdeno' );
			wp_safe_redirect( self::settings_url( 'cx-outlets', array( 'updated' => false, 'cx_outlet_error' => 'nepotvrdeno' ) ) );
			exit;
		}
		$loaded  = null;
		if ( isset( $_POST['sidrena_cijena_poslovnice_loaded'] ) ) {
			$loaded = json_decode( (string) wp_unslash( $_POST['sidrena_cijena_poslovnice_loaded'] ), true );
			$loaded = is_array( $loaded ) ? $loaded : array();
		}
		$webshop = isset( $_POST['sidrena_cijena_file_oznaka'] ) ? (string) wp_unslash( $_POST['sidrena_cijena_file_oznaka'] ) : (string) CX_Sidrena_Settings::instance()->get( 'file_oznaka', '001' );

		$shop     = CX_Sidrena_Settings::instance();
		$isti_was = $shop->is_isti_cjenik();
		$isti     = (string) $shop->get( 'isti_cjenik', 'no' );
		if ( isset( $_POST['sidrena_cijena_isti_cjenik_shown'] ) ) {
			$isti = isset( $_POST['sidrena_cijena_isti_cjenik'] ) && 'yes' === $_POST['sidrena_cijena_isti_cjenik'] ? 'yes' : 'no';
		}
		if ( 'yes' === $isti && 'yes' !== $shop->get( 'isti_cjenik', 'no' ) ) {
			$own = CX_Sidrena_Poslovnice::instance()->first_with_own_rows();
			if ( null !== $own ) {
				self::outlet_back( 'isti:' . $own['oznaka'] );
				wp_safe_redirect( self::settings_url( 'cx-outlets', array( 'updated' => false, 'cx_outlet_error' => rawurlencode( 'isti:' . $own['oznaka'] ) ) ) );
				exit;
			}
		}

		$removed = array();
		$was     = isset( $_POST['cx_screen'], $_POST['cx_outlet'] ) && 'outlet' === $_POST['cx_screen'] ? CX_Sidrena_Poslovnice::instance()->get_by_oznaka( sanitize_text_field( wp_unslash( $_POST['cx_outlet'] ) ) ) : null;
		$result  = self::remove_places( $posted, $loaded, $webshop, $removed );
		if ( null === $result ) {
			$result = CX_Sidrena_Poslovnice::instance()->save_from_form( $posted, $loaded, $webshop );
		}
		if ( is_wp_error( $result ) ) {
			self::outlet_back( $result->get_error_message() );
			wp_safe_redirect( self::settings_url( 'cx-outlets', array( 'updated' => false, 'cx_outlet_error' => rawurlencode( $result->get_error_message() ) ) ) );
			exit;
		}
		$saved = $result['saved'];
		foreach ( $saved as $place ) {
			if ( '' === $place['id'] ) {
				continue;
			}
			CX_Sidrena_Archive::instance()->raise_pohrana( $place['id'], $place['pohrana'] );
		}

		foreach ( $removed as $oznaka => $gone ) {
			CX_Sidrena_Catalog::instance()->record_removed( $gone, (string) $oznaka );
		}
		if ( array() !== $removed && class_exists( 'CX_Sidrena_Export' ) ) {
			CX_Sidrena_Export::instance()->queue_public_xml();
		}
		foreach ( $result['renamed'] as $from => $to ) {
			CX_Sidrena_Catalog::instance()->move_poslovnica( (string) $from, (string) $to );
			CX_Sidrena_Upit::instance()->move_poslovnica( (string) $from, (string) $to );
		}
		if ( class_exists( 'CX_Sidrena_Bulk_Import' ) ) {
			CX_Sidrena_Bulk_Import::forget_gone_places( $result['deleted'], $result['renamed'] );
		}

		$isti = array() === $saved ? 'no' : $isti;
		if ( $isti !== (string) $shop->get( 'isti_cjenik', 'no' ) && ! isset( $_POST['sidrena_cijena_file_oblik'] ) ) {
			$shop->save( array( 'isti_cjenik' => $isti ) );
		}
		$web   = static function ( $field ) {
			return isset( $_POST[ $field ] ) ? wp_unslash( $_POST[ $field ] ) : null;
		};
		$oblik = $web( 'sidrena_cijena_file_oblik' );
		if ( null !== $oblik ) {
			$code   = $web( 'sidrena_cijena_file_oznaka' );
			$record = array(
				'isti_cjenik' => $isti,
				'file_oblik'  => $oblik,
				'file_oznaka' => null === $code ? '001' : $code,
			);
			$number = $web( 'sidrena_cijena_file_pohrana' );
			if ( null !== $number ) {
				CX_Sidrena_Archive::instance()->raise_pohrana( '', (int) $number );
			}
			$address = $web( 'sidrena_cijena_file_adresa' );
			if ( null !== $address ) {
				$record['file_adresa'] = $address;
			}
			$shop->save( $record );
		}
		if ( $isti_was !== $shop->is_isti_cjenik() ) {
			CX_Sidrena_Archive::instance()->mark_switch( ! $isti_was );
		}

		CX_Sidrena_Export::instance()->queue_public_xml();

		self::outlet_back( '', $result, $was );
		wp_safe_redirect( self::settings_url( 'cx-outlets', array( 'updated' => 'outlets' ) ) );
		exit;
	}

	const PARTS = array(
		'basic'      => array( 'file_oib', 'legal_kind', 'file_adresa', 'cjenik_link' ),
		'appearance' => array( 'prefix', 'tooltip', 'enable_tooltip', 'date_style', 'line_color', 'discount_badge' ),
		'advanced'   => array( 'export_format', 'feed_dostupnost', 'daily_xml', 'auto_display', 'brand_taxonomy', 'brand_manual', 'enable_cjm', 'default_date' ),
	);

	private static function settings_url( $anchor = '', $args = array() ) {
		return add_query_arg( array_merge( array( 'page' => 'sidrena-cijena', 'tab' => 'settings', 'updated' => '1' ), $args ), admin_url( 'admin.php' ) ) . ( '' !== $anchor ? '#' . $anchor : '' );
	}

	private function basic_fields() {
		$names = array(
			'cx_file_oib'    => 'sidrena_cijena_file_oib',
			'cx_legal_kind'  => 'sidrena_cijena_legal_kind',
			'cx_file_adresa' => 'sidrena_cijena_file_adresa',
		);
		foreach ( $names as $from => $to ) {
			if ( isset( $_POST[ $from ] ) ) {
				$_POST[ $to ] = $_POST[ $from ];
			}
		}
		if ( isset( $_POST['cx_kind_shown'], $_POST['sidrena_cijena_legal_kind'] ) && ! CX_Sidrena_Settings::instance()->legal_kind_chosen()
			&& sanitize_key( wp_unslash( $_POST['cx_kind_shown'] ) ) === sanitize_key( wp_unslash( $_POST['sidrena_cijena_legal_kind'] ) ) ) {
			unset( $_POST['sidrena_cijena_legal_kind'] );
		}
		if ( class_exists( 'CX_Sidrena_Dates' ) && false !== get_option( CX_Sidrena_Dates::PROGRESS_OPTION, false ) ) {
			unset( $_POST['cx_pick'], $_POST['cx_own'], $_POST['cx_razred'], $_POST['cx_dates_other'], $_POST['cx_dates'] );
		}
		$draws = isset( $_POST['cx_pick'] );
		if ( $draws && class_exists( 'CX_Sidrena_Admin_Setup' ) ) {
			$empty = CX_Sidrena_Admin_Setup::dates_from_post();
			if ( null !== $empty ) {
				$t = CX_Sidrena_Admin_Setup::texts();
				CX_Sidrena_Admin::back( 'settings', array( 'section' => 'basic' ), array( 'bad', $t['ownEmpty'], 'cx-wz-row-' . $empty ) );
			}
		}
	}

	public function handle_main_settings_save() {
		if ( ! self::asked( 'save_main_settings' ) ) {
			return;
		}

		if ( ! CX_Sidrena_Plugin::current_user_can_manage() ) {
			return;
		}

		check_admin_referer( 'cx_sidrena_settings', 'cx_sidrena_settings_nonce' );

		$part = isset( $_POST['cx_part'] ) ? sanitize_key( wp_unslash( $_POST['cx_part'] ) ) : '';
		$part = isset( self::PARTS[ $part ] ) ? $part : '';
		if ( 'basic' === $part ) {
			$this->basic_fields();
		}

		$text = function ( $key, $default = '' ) {
			return isset( $_POST[ $key ] ) ? sanitize_text_field( wp_unslash( $_POST[ $key ] ) ) : $default;
		};
		$tick = static function ( $key ) {
			return isset( $_POST[ $key ] ) ? 'yes' : 'no';
		};
		$area = static function ( $key ) {
			return isset( $_POST[ $key ] ) ? sanitize_textarea_field( wp_unslash( $_POST[ $key ] ) ) : '';
		};

		$payload = array(
			'prefix'         => $text( 'sidrena_cijena_prefix' ),
			'tooltip'        => $area( 'sidrena_cijena_tooltip' ),
			'enable_tooltip' => $tick( 'sidrena_cijena_enable_tooltip' ),
			'default_date'   => $text( 'sidrena_cijena_default_date' ),
			'date_style'     => $text( 'sidrena_cijena_date_style', 'plain' ),
			'enable_cjm'     => $tick( 'sidrena_cijena_enable_cjm' ),
			'brand_manual'   => $text( 'sidrena_cijena_brand_manual' ),
			'export_format'  => $text( 'sidrena_cijena_public_format', 'xml' ),
			'daily_xml'      => $tick( 'cx_sidrena_daily_xml' ),
			'file_adresa'    => $text( 'sidrena_cijena_file_adresa' ),
			'cjenik_link'    => $tick( 'cx_cjenik_link' ),
		);

		if ( isset( $_POST['cx_line_color_mode'] ) ) {
			$payload['line_color'] = 'own' === $text( 'cx_line_color_mode' ) ? $text( 'cx_line_color' ) : '';
		}

		$payload['feed_dostupnost'] = isset( $_POST['cx_feed_dostupnost'] ) ? 'yes' : 'no';

		if ( isset( $_POST['cx_archive_keep_days'] ) ) {
			$payload['archive_keep_days'] = (int) $_POST['cx_archive_keep_days'];
		}

		$has_products = CX_Sidrena_Plugin::woocommerce_active();
		if ( $has_products ) {
			$payload = array_merge(
				$payload,
				array(
					'brand_taxonomy' => $text( 'sidrena_cijena_brand_taxonomy' ),
					'auto_display'   => $tick( 'sidrena_cijena_auto_display' ),
				)
			);

			if ( isset( $_POST['cx_discount_badge'] ) && class_exists( 'CX_Sidrena_Badge' ) ) {
				$badge  = $text( 'cx_discount_badge' );
				$stored = (string) CX_Sidrena_Settings::instance()->get( CX_Sidrena_Badge::SETTING, '' );
				if ( '' !== $stored || CX_Sidrena_Badge::default_mode() !== $badge ) {
					$payload[ CX_Sidrena_Badge::SETTING ] = $badge;
				}
			}
		}

		$oib_flag  = '';
		$oib_typed = '';
		if ( isset( $_POST['sidrena_cijena_file_oib'] ) ) {
			$oib_raw = $text( 'sidrena_cijena_file_oib' );
			$shop      = CX_Sidrena_Settings::instance();
			$oib_kind  = CX_Sidrena_Settings::clean_legal_kind( $text( 'sidrena_cijena_legal_kind' ) );
			$oib_check = CX_Sidrena_Settings::check_legal_id( $oib_raw, '' !== $oib_kind ? $oib_kind : ( $shop->legal_kind_chosen() ? $shop->legal_kind() : '' ) );
			if ( '' !== $oib_kind ) {
				$payload[ CX_Sidrena_Settings::LEGAL_KIND_KEY ] = $oib_kind;
			}
			if ( CX_Sidrena_Settings::LEGAL_ID_REFUSED === $oib_check['status'] ) {
				$flags    = array( 'oib' => 'refused_oib', 'oib_fizicka' => 'refused_fizicka' );
				$oib_flag = isset( $flags[ $oib_check['reason'] ] ) ? $flags[ $oib_check['reason'] ] : 'refused_digits';
				$oib_typed = 'oib' === $oib_check['reason'] ? CX_Sidrena_Settings::clean_legal_id( $oib_raw ) : $oib_raw;
			} else {
				$payload['file_oib'] = $oib_check['value'];
				if ( CX_Sidrena_Settings::LEGAL_ID_WARN === $oib_check['status'] ) {
					$oib_flag  = 'warn';
					$oib_typed = $oib_check['value'];
				}
			}
		}

		$n30_changed = false;
		if ( in_array( $part, array( '', 'appearance' ), true ) && isset( $_POST['cx_n30_present'] ) && $has_products && function_exists( 'cx_sidrena_n30_display_enabled' ) ) {
			$n30_want = isset( $_POST['cx_n30_display'] );
			if ( cx_sidrena_n30_display_enabled() !== $n30_want ) {
				update_option( 'cx_sidrena_n30_display', $n30_want ? 'yes' : 'no', true );
				$n30_changed = true;
			}
		}

		$dates = in_array( $part, array( '', 'basic' ), true ) ? $this->save_dates() : null;

		if ( '' !== $part ) {
			$payload = array_intersect_key( $payload, array_flip( self::PARTS[ $part ] ) );
		}

		$store       = CX_Sidrena_Settings::instance();
		$first       = '' !== $part && ! CX_Sidrena_Export::instance()->ever_published();
		$name_before = CX_Sidrena_Archive::instance()->current_name_key();
		$was         = $store->all();
		$id_before   = $store->legal_id();
		if ( 'appearance' === $part && isset( $payload['tooltip'], $was['tooltip'] ) && CX_Sidrena_Settings::DEFAULT_TOOLTIP === $payload['tooltip'] && CX_Sidrena_Settings::OLD_DEFAULT_TOOLTIP === $was['tooltip'] ) {
			$payload['tooltip'] = $was['tooltip'];
		}
		$store->save( $payload );
		$first = $first && $store->legal_id() !== $id_before;
		CX_Sidrena_Export::instance()->sync_daily_schedule();
		$queued = CX_Sidrena_Archive::instance()->current_name_key() !== $name_before || $n30_changed;
		if ( 'advanced' === $part && ! $queued ) {
			$now = CX_Sidrena_Settings::instance()->all();
			foreach ( array( 'feed_dostupnost', 'brand_taxonomy', 'brand_manual', 'enable_cjm', 'default_date' ) as $key ) {
				$queued = $queued || ( $was[ $key ] ?? null ) !== ( $now[ $key ] ?? null );
			}
		}
		if ( $queued ) {
			CX_Sidrena_Export::instance()->queue_public_xml();
		}

		if ( '' !== $part ) {
			CX_Sidrena_Admin_Settings::saved( $part, $dates, $oib_flag, $oib_typed, $queued, $first );
		}

		if ( is_wp_error( $dates ) ) {
			wp_safe_redirect( self::settings_url( 'cx-dates', array( 'updated' => '1', 'cx_dates_error' => $dates->get_error_code() ) ) );
			exit;
		}

		$back = self::settings_url();
		if ( '' !== $oib_flag ) {
			$typed = function_exists( 'mb_substr' ) ? mb_substr( $oib_typed, 0, 40, 'UTF-8' ) : substr( $oib_typed, 0, 40 );
			$back  = self::settings_url( 'cx-oib-row', array( 'updated' => '1', 'cx_oib' => $oib_flag, 'cx_oib_typed' => rawurlencode( $typed ) ) );
		} elseif ( isset( $_POST['cx_regenerate'] ) ) {
			$back = self::settings_url( 'cx-options' );
		}

		if ( isset( $_POST['cx_regenerate'] ) ) {
			$front = CX_Sidrena_Export::front_build_url( $back, 'sidrena_xml' );
			if ( '' !== $front ) {
				wp_safe_redirect( $front );
				exit;
			}
			$back = add_query_arg( 'sidrena_xml', CX_Sidrena_Export::instance()->owner_build(), $back );
		}

		wp_safe_redirect( $back );
		exit;
	}

	public function save_dates() {
		if ( ! class_exists( 'CX_Sidrena_Dates' ) || ! isset( $_POST['cx_dates_other'] ) ) {
			return null;
		}
		$posted = isset( $_POST['cx_dates'] ) && is_array( $_POST['cx_dates'] ) ? wp_unslash( $_POST['cx_dates'] ) : array();
		$other  = sanitize_text_field( wp_unslash( $_POST['cx_dates_other'] ) );
		$razred = isset( $_POST['cx_razred'] ) && is_array( $_POST['cx_razred'] ) ? array_map( 'sanitize_text_field', wp_unslash( $_POST['cx_razred'] ) ) : array();

		$map     = array();
		$eff     = array();
		$changed = false;
		foreach ( CX_Sidrena_Dates::rows() as $row ) {
			$id = (int) $row['term_id'];
			if ( 0 === $id ) {
				$changed = $changed || $other !== $row['date'];
				continue;
			}
			$parent  = (int) $row['parent'];
			$inherit = $parent && isset( $eff[ $parent ] ) ? $eff[ $parent ] : $other;
			$keep = ! isset( $posted[ $id ] ) && ! empty( $row['drugi'] ) && ! empty( $row['set'] );
			$date = isset( $posted[ $id ] ) ? sanitize_text_field( (string) $posted[ $id ] ) : ( $keep ? (string) $row['date'] : $inherit );
			if ( $keep && ! isset( $razred[ $id ] ) && '' !== (string) $row['razred'] ) {
				$razred[ $id ] = (string) $row['razred'];
			}
			if ( ! $parent || ! isset( $eff[ $parent ] ) || $date !== $inherit ) {
				$map[ $id ] = $date;
			}
			$eff[ $id ] = $date;
			$changed    = $changed || $date !== $row['date'];
		}

		$state = CX_Sidrena_Dates::state();
		if ( ! $changed && in_array( $state['state'], array( 'saved', 'taken' ), true ) ) {
			return false;
		}
		$result = CX_Sidrena_Dates::save( $map, $other, null, $razred );

		return is_wp_error( $result ) ? $result : true;
	}

	public function handle_export_bazna() {
		if ( ! isset( $_GET['cx_export_bazna'], $_GET['page'] ) || 'sidrena-cijena' !== $_GET['page'] ) {
			return;
		}

		if ( ! CX_Sidrena_Plugin::current_user_can_manage() || ! CX_Sidrena_Plugin::woocommerce_active() ) {
			return;
		}

		check_admin_referer( 'cx_sidrena_export_bazna' );

		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="bazna-cijene-' . wp_date( 'Y-m-d' ) . '.csv"' );
		echo CX_Sidrena_Import::export_csv();
		exit;
	}

	public static function kept_month_url( $ym ) {
		$query = array(
			'action' => self::KEPT_MONTH,
			'ym'     => (string) $ym,
		);

		return wp_nonce_url( add_query_arg( $query, admin_url( 'admin-post.php' ) ), self::KEPT_MONTH );
	}

	public function handle_kept_month() {
		check_admin_referer( self::KEPT_MONTH );
		$owner = CX_Sidrena_Plugin::current_user_can_manage();
		if ( ! $owner ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'cx-sidrena' ), '', array( 'response' => 403 ) );
		}
		$ym     = isset( $_GET['ym'] ) && is_string( $_GET['ym'] ) ? sanitize_text_field( wp_unslash( $_GET['ym'] ) ) : '';
		$months = CX_Sidrena_Archive::instance()->kept_months();
		if ( 1 !== preg_match( '/^\d{4}-\d{2}$/', $ym ) || empty( $months[ $ym ] ) ) {
			wp_die( esc_html__( 'There are no saved price lists for this month.', 'cx-sidrena' ), '', array( 'response' => 404, 'back_link' => true ) );
		}

		$engine = (string) apply_filters( 'cx_sidrena_zip_engine', '' );
		$native = class_exists( 'ZipArchive' ) && 'pclzip' !== $engine;
		$utf8   = PHP_VERSION_ID >= 80000;
		$work   = trailingslashit( get_temp_dir() ) . 'cx-sidrena-zip-' . wp_generate_password( 16, false );
		$zip    = $work . '.zip';
		register_shutdown_function( array( __CLASS__, 'remove_zip_work' ), $work, $zip );
		if ( ! wp_mkdir_p( $work ) ) {
			wp_die( esc_html__( 'The archive could not be made on this server.', 'cx-sidrena' ), '', array( 'response' => 500, 'back_link' => true ) );
		}

		$as = array();
		if ( ! $native ) {
			$twins = array();
			foreach ( $months[ $ym ] as $kept ) {
				$twins[ remove_accents( (string) $kept['name'] ) ][] = (string) $kept['name'];
			}
			foreach ( $twins as $clean => $kept_names ) {
				usort( $kept_names, 'strcmp' );
				$dot = strrpos( $clean, '.' );
				foreach ( $kept_names as $i => $kept_name ) {
					$more             = 0 === $i ? '' : ' (' . ( $i + 1 ) . ')';
					$as[ $kept_name ] = false === $dot ? $clean . $more : substr( $clean, 0, $dot ) . $more . substr( $clean, $dot );
				}
			}
		}

		$entries = array();
		$n       = 0;
		foreach ( $months[ $ym ] as $kept ) {
			$name = $native ? (string) $kept['name'] : $as[ (string) $kept['name'] ];
			$body = self::kept_as_public( (string) $kept['path'] );
			$path = $work . '/' . sprintf( '%05d', ++$n );
			if ( ! is_string( $body ) || false === file_put_contents( $path, $body ) ) {
				wp_die( esc_html__( 'The archive could not be made on this server.', 'cx-sidrena' ), '', array( 'response' => 500, 'back_link' => true ) );
			}
			unset( $body );
			$entries[ $name ] = $path;
		}

		$made = $native ? self::zip_native( $zip, $entries, $utf8 ) : self::zip_pclzip( $zip, $work, $entries );
		if ( ! $made || ! is_readable( $zip ) ) {
			wp_die( esc_html__( 'The archive could not be made on this server.', 'cx-sidrena' ), '', array( 'response' => 500, 'back_link' => true ) );
		}

		nocache_headers();
		CX_Sidrena_Page_Cache::raw_response();
		$file = 'cjenici-' . $ym . '.zip';
		header( 'Content-Type: application/zip' );
		header( 'Content-Disposition: attachment; filename="' . $file . '"' );
		header( 'Content-Length: ' . (string) filesize( $zip ) );
		readfile( $zip );
		exit;
	}

	private static function kept_as_public( $path ) {
		$stored = file_get_contents( $path );
		$packed = '.gz' === substr( $path, -3 );
		if ( ! is_string( $stored ) || ! $packed ) {
			return $stored;
		}

		return function_exists( 'gzdecode' ) ? @gzdecode( $stored ) : false;
	}

	private static function zip_native( $zip, $entries, $utf8 ) {
		$archive = new ZipArchive();
		if ( true !== $archive->open( $zip, ZipArchive::CREATE | ZipArchive::OVERWRITE ) ) {
			return false;
		}
		foreach ( $entries as $name => $path ) {
			$added = $utf8 ? $archive->addFile( $path, $name, 0, 0, ZipArchive::FL_OVERWRITE | ZipArchive::FL_ENC_UTF_8 ) : $archive->addFile( $path, $name );
			if ( ! $added ) {
				$archive->close();
				return false;
			}
		}

		return $archive->close();
	}

	private static function zip_pclzip( $zip, $work, $entries ) {
		require_once ABSPATH . 'wp-admin/includes/class-pclzip.php';
		$named = $work . '/named';
		if ( ! wp_mkdir_p( $named ) ) {
			return false;
		}
		$list = array();
		foreach ( $entries as $name => $path ) {
			$to = $named . '/' . $name;
			if ( ! rename( $path, $to ) ) {
				return false;
			}
			$list[] = $to;
		}
		$archive = new PclZip( $zip );

		return 0 !== $archive->create( $list, PCLZIP_OPT_REMOVE_PATH, $named );
	}

	public static function remove_zip_work( $work, $zip ) {
		foreach ( array( $work . '/named', $work ) as $dir ) {
			foreach ( is_dir( $dir ) ? (array) scandir( $dir ) : array() as $leaf ) {
				if ( is_file( $dir . '/' . $leaf ) ) {
					wp_delete_file( $dir . '/' . $leaf );
				}
			}
			if ( is_dir( $dir ) ) {
				rmdir( $dir );
			}
		}
		if ( is_file( $zip ) ) {
			wp_delete_file( $zip );
		}
	}

	private static function has_rows( $rows, $fields ) {
		foreach ( $rows as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			foreach ( $fields as $key ) {
				if ( isset( $row[ $key ] ) && is_scalar( $row[ $key ] ) && '' !== trim( (string) $row[ $key ] ) ) {
					return true;
				}
			}
		}

		return false;
	}

	private static function place_code_in( $rows, $code ) {
		foreach ( $rows as $row ) {
			$oznaka = is_array( $row ) ? (string) call_user_func( $code, $row ) : '';
			if ( '' !== $oznaka && is_array( CX_Sidrena_Poslovnice::instance()->get_by_oznaka( $oznaka ) ) ) {
				return $oznaka;
			}
		}

		return '';
	}

	public function handle_base_retry() {
		if ( ! self::asked( 'retry_catalog_base' ) ) {
			return;
		}

		if ( ! CX_Sidrena_Plugin::current_user_can_manage() ) {
			return;
		}

		check_admin_referer( 'cx_sidrena_base_retry', 'cx_sidrena_base_retry_nonce' );

		CX_Sidrena_Catalog::instance()->ask_retry();
		$tab  = isset( $_POST['cx_tab'] ) && 'status' === $_POST['cx_tab'] ? 'status' : 'settings';
		$was  = isset( $_POST['cx_base_was'] ) ? (string) wp_unslash( $_POST['cx_base_was'] ) : '';
		$back = array( 'cx_base' => 'asked' );
		if ( 0 !== CX_Sidrena_Catalog::ymd( $was ) ) {
			$back['cx_base_was'] = CX_Sidrena_Money::normalize_date( $was );
		}
		wp_safe_redirect( CX_Sidrena_Admin::url( $tab, $back ) );
		exit;
	}

	private static function items_back( $error, $unpub = 0, $nobazna = 0 ) {
		if ( ! isset( $_POST['cx_screen'] ) || 'items' !== $_POST['cx_screen'] ) {
			return;
		}
		$place = isset( $_POST['cx_outlet'] ) ? sanitize_text_field( wp_unslash( $_POST['cx_outlet'] ) ) : '';
		$args = array( 'section' => 'items' );
		if ( '' !== $place ) {
			$args['outlet'] = $place;
		}
		if ( '' !== $error ) {
			CX_Sidrena_Admin::back( 'pricelist', $args, array( 'bad', CX_Sidrena_Admin::items_refused_text( $error ), '' ) );
		}
		if ( 0 === $unpub && 0 === $nobazna ) {
			CX_Sidrena_Admin::back( 'pricelist', $args, array( 'ok', __( 'Saved. The price list is refreshed within a minute.', 'cx-sidrena' ), '' ) );
		}
		$texts = array();
		foreach ( CX_Sidrena_Admin::items_saved( $unpub, $nobazna ) as $notice ) {
			$texts[] = $notice[1];
		}
		CX_Sidrena_Admin::back( 'pricelist', $args, array( 'warn', implode( ' ', $texts ), '' ) );
	}

	public function save_items() {
		if ( ! self::asked( 'save_catalog' ) ) {
			return;
		}

		if ( ! CX_Sidrena_Plugin::current_user_can_manage() ) {
			return;
		}

		check_admin_referer( 'sidrena_cijena_save_catalog', 'sidrena_cijena_catalog_nonce' );

		$flag = static function ( $key ) {
			return isset( $_POST[ $key ] ) && '1' === $_POST[ $key ];
		};
		$sent_catalog = self::posted_list( 'sidrena_cijena_catalog_json' );
		$sent_upit    = self::posted_list( 'sidrena_cijena_upit_json' );
		$sent_sha     = isset( $_POST['sidrena_cijena_catalog_sha'] ) && is_string( $_POST['sidrena_cijena_catalog_sha'] ) ? (string) wp_unslash( $_POST['sidrena_cijena_catalog_sha'] ) : '';
		$refused      = ! $flag( 'sidrena_cijena_catalog_loaded' ) || ! is_array( $sent_catalog ) || ! is_array( $sent_upit )
			|| 1 !== preg_match( '/^[0-9a-f]{64}$/', $sent_sha )
			|| ( ! $flag( 'sidrena_cijena_catalog_cleared' ) && ! self::has_rows( $sent_catalog, array( 'naziv', 'sku', 'marka', 'url', 'cijena_redovna', 'cijena_akcijska', 'naziv_posebnog_oblika', 'jedinica_mjere', 'cijena_jedinice_mjere', 'sidrena_cijena', 'sidrena_datum', 'cjm_suffix' ) ) && array() !== CX_Sidrena_Catalog::instance()->all() )
			|| ( ! $flag( 'sidrena_cijena_upit_cleared' ) && ! self::has_rows( $sent_upit, array( 'naziv', 'kriteriji' ) ) && array() !== CX_Sidrena_Upit::instance()->all() );
		if ( $refused ) {
			self::items_back( 'unloaded' );
			wp_safe_redirect( self::settings_url( 'cx-items', array( 'updated' => false, 'cx_items_error' => 'unloaded' ) ) );
			exit;
		}

		if ( ! hash_equals( CX_Sidrena_Catalog::instance()->stored_sha(), $sent_sha ) ) {
			self::items_back( 'changed' );
			wp_safe_redirect( self::settings_url( 'cx-items', array( 'updated' => false, 'cx_items_error' => 'changed' ) ) );
			exit;
		}

		if ( CX_Sidrena_Settings::instance()->is_isti_cjenik() ) {
			$code = self::place_code_in( $sent_catalog, array( CX_Sidrena_Catalog::instance(), 'row_poslovnica' ) );
			$code = '' !== $code ? $code : self::place_code_in( $sent_upit, array( CX_Sidrena_Upit::instance(), 'row_poslovnica' ) );
			if ( '' !== $code ) {
				self::items_back( 'isti:' . $code );
				wp_safe_redirect( self::settings_url( 'cx-items', array( 'updated' => false, 'cx_items_error' => rawurlencode( 'isti:' . $code ) ) ) );
				exit;
			}
		}

		CX_Sidrena_Catalog::instance()->save( $sent_catalog, true );
		CX_Sidrena_Upit::instance()->save( $sent_upit, true );

		$unpub   = count( CX_Sidrena_Catalog::instance()->unpublished_services() );
		$nobazna = CX_Sidrena_Catalog::instance()->goods_without_bazna();
		self::items_back( '', $unpub, $nobazna );
		wp_safe_redirect(
			self::settings_url(
				'cx-items',
				array(
					'updated'    => 'items',
					'cx_unpub'   => $unpub > 0 ? $unpub : false,
					'cx_nobazna' => $nobazna > 0 ? $nobazna : false,
				)
			)
		);
		exit;
	}
}
