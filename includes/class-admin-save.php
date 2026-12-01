<?php

defined( 'ABSPATH' ) || exit;

class CX_Sidrena_Admin_Save {

	private static $instance = null;

	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}

		return self::$instance;
	}

	public function handle_poslovnice_save() {
		if ( ! isset( $_POST['sidrena_cijena_action'] ) || 'save_poslovnice' !== $_POST['sidrena_cijena_action'] ) {
			return;
		}

		if ( ! CX_Sidrena_Plugin::current_user_can_manage() ) {
			return;
		}

		check_admin_referer( 'sidrena_cijena_save_poslovnice', 'sidrena_cijena_poslovnice_nonce' );

		$json    = isset( $_POST['sidrena_cijena_poslovnice_json'] ) ? wp_unslash( $_POST['sidrena_cijena_poslovnice_json'] ) : '[]';
		$posted  = json_decode( is_string( $json ) ? $json : '', true );

		$ok      = isset( $_POST['sidrena_cijena_poslovnice_ok'] ) && '1' === $_POST['sidrena_cijena_poslovnice_ok'];
		$cleared = isset( $_POST['sidrena_cijena_poslovnice_cleared'] ) && '1' === $_POST['sidrena_cijena_poslovnice_cleared'];
		if ( ! $ok || ! is_array( $posted ) || ( ! $cleared && CX_Sidrena_Poslovnice::instance()->form_empties( $posted ) ) ) {
			wp_safe_redirect( self::settings_url( 'cx-outlets', array( 'updated' => false, 'cx_outlet_error' => 'nepotvrdeno' ) ) );
			exit;
		}
		$loaded  = null;
		if ( isset( $_POST['sidrena_cijena_poslovnice_loaded'] ) ) {
			$loaded = json_decode( (string) wp_unslash( $_POST['sidrena_cijena_poslovnice_loaded'] ), true );
			$loaded = is_array( $loaded ) ? $loaded : array();
		}
		$webshop = isset( $_POST['sidrena_cijena_file_oznaka'] ) ? (string) wp_unslash( $_POST['sidrena_cijena_file_oznaka'] ) : (string) CX_Sidrena_Settings::instance()->get( 'file_oznaka', '001' );

		$settings = CX_Sidrena_Settings::instance();
		$isti_was = $settings->is_isti_cjenik();
		$isti     = (string) $settings->get( 'isti_cjenik', 'no' );
		if ( isset( $_POST['sidrena_cijena_isti_cjenik_shown'] ) ) {
			$isti = isset( $_POST['sidrena_cijena_isti_cjenik'] ) && 'yes' === $_POST['sidrena_cijena_isti_cjenik'] ? 'yes' : 'no';
		}
		if ( 'yes' === $isti && 'yes' !== $settings->get( 'isti_cjenik', 'no' ) ) {
			$own = CX_Sidrena_Poslovnice::instance()->first_with_own_rows();
			if ( null !== $own ) {
				wp_safe_redirect( self::settings_url( 'cx-outlets', array( 'updated' => false, 'cx_outlet_error' => rawurlencode( 'isti:' . $own['oznaka'] ) ) ) );
				exit;
			}
		}

		$result = CX_Sidrena_Poslovnice::instance()->save_from_form( $posted, $loaded, $webshop );
		if ( is_wp_error( $result ) ) {
			wp_safe_redirect( self::settings_url( 'cx-outlets', array( 'updated' => false, 'cx_outlet_error' => rawurlencode( $result->get_error_message() ) ) ) );
			exit;
		}
		$saved = $result['saved'];
		foreach ( $saved as $outlet ) {
			if ( '' !== $outlet['id'] ) {
				CX_Sidrena_Archive::instance()->raise_pohrana( $outlet['id'], $outlet['pohrana'] );
			}
		}

		foreach ( $result['deleted'] as $oznaka ) {
			if ( '' !== $oznaka ) {
				CX_Sidrena_History::with(
					array( 'reason' => 'outlet:' . $oznaka ),
					static function () use ( $oznaka ) {
						CX_Sidrena_Catalog::instance()->delete_for_poslovnica( $oznaka );
					}
				);
				CX_Sidrena_Upit::instance()->delete_for_poslovnica( $oznaka );
			}
		}
		foreach ( $result['renamed'] as $from => $to ) {
			CX_Sidrena_Catalog::instance()->move_poslovnica( (string) $from, (string) $to );
			CX_Sidrena_Upit::instance()->move_poslovnica( (string) $from, (string) $to );
		}
		if ( class_exists( 'CX_Sidrena_Bulk_Import' ) ) {
			CX_Sidrena_Bulk_Import::forget_gone_places( $result['deleted'], $result['renamed'] );
		}

		$isti = array() === $saved ? 'no' : $isti;
		if ( $isti !== (string) $settings->get( 'isti_cjenik', 'no' ) && ! isset( $_POST['sidrena_cijena_file_oblik'] ) ) {
			$settings->save( array( 'isti_cjenik' => $isti ) );
		}
		if ( isset( $_POST['sidrena_cijena_file_oblik'] ) ) {
			$file = array(
				'isti_cjenik' => $isti,
				'file_oblik'  => wp_unslash( $_POST['sidrena_cijena_file_oblik'] ),
				'file_oznaka' => isset( $_POST['sidrena_cijena_file_oznaka'] ) ? wp_unslash( $_POST['sidrena_cijena_file_oznaka'] ) : '001',
			);
			if ( isset( $_POST['sidrena_cijena_file_pohrana'] ) ) {
				CX_Sidrena_Archive::instance()->raise_pohrana( '', (int) wp_unslash( $_POST['sidrena_cijena_file_pohrana'] ) );
			}
			if ( isset( $_POST['sidrena_cijena_file_adresa'] ) ) {
				$file['file_adresa'] = wp_unslash( $_POST['sidrena_cijena_file_adresa'] );
			}
			CX_Sidrena_Settings::instance()->save( $file );
		}
		if ( $isti_was !== $settings->is_isti_cjenik() ) {
			CX_Sidrena_Archive::instance()->mark_switch( ! $isti_was );
		}

		if ( class_exists( 'CX_Sidrena_Export' ) ) {
			CX_Sidrena_Export::instance()->queue_public_xml();
		}

		wp_safe_redirect( self::settings_url( 'cx-outlets', array( 'updated' => 'outlets' ) ) );
		exit;
	}

	private static function settings_url( $anchor = '', $args = array() ) {
		return add_query_arg( array_merge( array( 'page' => 'sidrena-cijena', 'tab' => 'settings', 'updated' => '1' ), $args ), admin_url( 'admin.php' ) ) . ( '' !== $anchor ? '#' . $anchor : '' );
	}

	public function handle_main_settings_save() {
		if ( ! isset( $_POST['sidrena_cijena_action'] ) || 'save_main_settings' !== $_POST['sidrena_cijena_action'] ) {
			return;
		}

		if ( ! CX_Sidrena_Plugin::current_user_can_manage() ) {
			return;
		}

		check_admin_referer( 'cx_sidrena_settings', 'cx_sidrena_settings_nonce' );

		$text = function ( $key, $default = '' ) {
			return isset( $_POST[ $key ] ) ? sanitize_text_field( wp_unslash( $_POST[ $key ] ) ) : $default;
		};

		$payload = array(
			'prefix'         => $text( 'sidrena_cijena_prefix' ),
			'tooltip'        => isset( $_POST['sidrena_cijena_tooltip'] ) ? sanitize_textarea_field( wp_unslash( $_POST['sidrena_cijena_tooltip'] ) ) : '',
			'enable_tooltip' => isset( $_POST['sidrena_cijena_enable_tooltip'] ) ? 'yes' : 'no',
			'default_date'   => $text( 'sidrena_cijena_default_date' ),
			'date_style'     => $text( 'sidrena_cijena_date_style', 'plain' ),
			'enable_cjm'     => isset( $_POST['sidrena_cijena_enable_cjm'] ) ? 'yes' : 'no',
			'brand_manual'   => $text( 'sidrena_cijena_brand_manual' ),
			'export_format'  => $text( 'sidrena_cijena_public_format', 'xml' ),
			'daily_xml'      => isset( $_POST['cx_sidrena_daily_xml'] ) ? 'yes' : 'no',
			'file_adresa'    => $text( 'sidrena_cijena_file_adresa' ),
			'cjenik_link'    => isset( $_POST['cx_cjenik_link'] ) ? 'yes' : 'no',
		);

		if ( isset( $_POST['cx_line_color_mode'] ) ) {
			$payload['line_color'] = 'own' === $text( 'cx_line_color_mode' ) ? $text( 'cx_line_color' ) : '';
		}

		$payload['feed_dostupnost'] = isset( $_POST['cx_feed_dostupnost'] ) ? 'yes' : 'no';

		if ( isset( $_POST['cx_archive_keep_days'] ) ) {
			$payload['archive_keep_days'] = (int) $_POST['cx_archive_keep_days'];
		}

		if ( CX_Sidrena_Plugin::woocommerce_active() ) {
			$payload['brand_taxonomy'] = $text( 'sidrena_cijena_brand_taxonomy' );
			$payload['auto_display']   = isset( $_POST['sidrena_cijena_auto_display'] ) ? 'yes' : 'no';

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
			$oib_raw   = $text( 'sidrena_cijena_file_oib' );
			$oib_check = CX_Sidrena_Settings::check_legal_id( $oib_raw );
			if ( CX_Sidrena_Settings::LEGAL_ID_REFUSED === $oib_check['status'] ) {
				$oib_flag = 'oib' === $oib_check['reason'] ? 'refused_oib' : 'refused_digits';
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
		if ( isset( $_POST['cx_n30_present'] ) && CX_Sidrena_Plugin::woocommerce_active() && function_exists( 'cx_sidrena_n30_display_enabled' ) ) {
			$n30_want = isset( $_POST['cx_n30_display'] );
			if ( cx_sidrena_n30_display_enabled() !== $n30_want ) {
				update_option( 'cx_sidrena_n30_display', $n30_want ? 'yes' : 'no', true );
				$n30_changed = true;
			}
		}

		$dates = $this->save_dates();

		$name_before = CX_Sidrena_Archive::instance()->current_name_key();
		CX_Sidrena_Settings::instance()->save( $payload );
		CX_Sidrena_Export::instance()->sync_daily_schedule();
		if ( CX_Sidrena_Archive::instance()->current_name_key() !== $name_before || $n30_changed ) {
			CX_Sidrena_Export::instance()->queue_public_xml();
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

	private function save_dates() {
		if ( ! class_exists( 'CX_Sidrena_Dates' ) || ! isset( $_POST['cx_dates_other'] ) ) {
			return null;
		}
		$posted = isset( $_POST['cx_dates'] ) && is_array( $_POST['cx_dates'] ) ? wp_unslash( $_POST['cx_dates'] ) : array();
		$other  = sanitize_text_field( wp_unslash( $_POST['cx_dates_other'] ) );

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
			$date    = isset( $posted[ $id ] ) ? sanitize_text_field( (string) $posted[ $id ] ) : $inherit;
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
		$result = CX_Sidrena_Dates::save( $map, $other );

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
		if ( ! isset( $_POST['sidrena_cijena_action'] ) || 'retry_catalog_base' !== $_POST['sidrena_cijena_action'] ) {
			return;
		}

		if ( ! CX_Sidrena_Plugin::current_user_can_manage() ) {
			return;
		}

		check_admin_referer( 'cx_sidrena_base_retry', 'cx_sidrena_base_retry_nonce' );

		CX_Sidrena_Catalog::instance()->ask_retry();
		$tab  = isset( $_POST['cx_tab'] ) && 'status' === $_POST['cx_tab'] ? 'status' : 'settings';
		$was  = isset( $_POST['cx_base_was'] ) ? (string) wp_unslash( $_POST['cx_base_was'] ) : '';
		$args = array(
			'page'    => 'sidrena-cijena',
			'tab'     => $tab,
			'cx_base' => 'asked',
		);
		if ( 0 !== CX_Sidrena_Catalog::ymd( $was ) ) {
			$args['cx_base_was'] = CX_Sidrena_Money::normalize_date( $was );
		}
		wp_safe_redirect( add_query_arg( $args, admin_url( 'admin.php' ) ) );
		exit;
	}

	public function handle_catalog_save() {
		if ( ! isset( $_POST['sidrena_cijena_action'] ) || 'save_catalog' !== $_POST['sidrena_cijena_action'] ) {
			return;
		}

		if ( ! CX_Sidrena_Plugin::current_user_can_manage() ) {
			return;
		}

		check_admin_referer( 'sidrena_cijena_save_catalog', 'sidrena_cijena_catalog_nonce' );

		$json = isset( $_POST['sidrena_cijena_catalog_json'] ) ? wp_unslash( $_POST['sidrena_cijena_catalog_json'] ) : '[]';
		$upit = isset( $_POST['sidrena_cijena_upit_json'] ) ? wp_unslash( $_POST['sidrena_cijena_upit_json'] ) : '[]';
		$json = is_string( $json ) ? $json : '';
		$upit = is_string( $upit ) ? $upit : '';

		$flag = static function ( $key ) {
			return isset( $_POST[ $key ] ) && '1' === $_POST[ $key ];
		};
		$sent_catalog = json_decode( $json, true );
		$sent_upit    = json_decode( $upit, true );
		$sent_sha     = isset( $_POST['sidrena_cijena_catalog_sha'] ) && is_string( $_POST['sidrena_cijena_catalog_sha'] ) ? (string) wp_unslash( $_POST['sidrena_cijena_catalog_sha'] ) : '';
		$refused      = ! $flag( 'sidrena_cijena_catalog_loaded' ) || ! is_array( $sent_catalog ) || ! is_array( $sent_upit )
			|| 1 !== preg_match( '/^[0-9a-f]{64}$/', $sent_sha )
			|| ( ! $flag( 'sidrena_cijena_catalog_cleared' ) && ! self::has_rows( $sent_catalog, array( 'naziv', 'sku', 'marka', 'url', 'cijena_redovna', 'cijena_akcijska', 'naziv_posebnog_oblika', 'jedinica_mjere', 'cijena_jedinice_mjere', 'sidrena_cijena', 'sidrena_datum', 'cjm_suffix' ) ) && array() !== CX_Sidrena_Catalog::instance()->all() )
			|| ( ! $flag( 'sidrena_cijena_upit_cleared' ) && ! self::has_rows( $sent_upit, array( 'naziv', 'kriteriji' ) ) && array() !== CX_Sidrena_Upit::instance()->all() );
		if ( $refused ) {
			wp_safe_redirect( self::settings_url( 'cx-items', array( 'updated' => false, 'cx_items_error' => 'unloaded' ) ) );
			exit;
		}

		if ( ! hash_equals( CX_Sidrena_Catalog::instance()->stored_sha(), $sent_sha ) ) {
			wp_safe_redirect( self::settings_url( 'cx-items', array( 'updated' => false, 'cx_items_error' => 'changed' ) ) );
			exit;
		}

		if ( CX_Sidrena_Settings::instance()->is_isti_cjenik() ) {
			$code = self::place_code_in( $sent_catalog, array( CX_Sidrena_Catalog::instance(), 'row_poslovnica' ) );
			$code = '' !== $code ? $code : self::place_code_in( $sent_upit, array( CX_Sidrena_Upit::instance(), 'row_poslovnica' ) );
			if ( '' !== $code ) {
				wp_safe_redirect( self::settings_url( 'cx-items', array( 'updated' => false, 'cx_items_error' => rawurlencode( 'isti:' . $code ) ) ) );
				exit;
			}
		}

		CX_Sidrena_Catalog::instance()->save( $sent_catalog, true );
		CX_Sidrena_Upit::instance()->save( $sent_upit, true );

		$unpub   = count( CX_Sidrena_Catalog::instance()->unpublished_services() );
		$nobazna = CX_Sidrena_Catalog::instance()->goods_without_bazna();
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
