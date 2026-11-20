<?php

defined( 'ABSPATH' ) || exit;

		$settings = CX_Sidrena_Settings::instance();
		$export   = CX_Sidrena_Export::instance();
		$archive  = CX_Sidrena_Archive::instance();
		CX_Sidrena_Archive::no_db_cache();
		$places = CX_Sidrena_Poslovnice::instance();
		$rows   = $places->form_rows();
		$loaded = array();
		foreach ( $rows as $i => $row ) {
			$rows[ $i ]['pohrana'] = $archive->next_pohrana( $row['oznaka'], $row );
			$rows[ $i ]['vlastiti'] = $places->has_offer( array_merge( $row, array( 'dodjela' => 'odabrani', 'products' => array() ) ) );
			if ( '' !== $row['id'] ) {
				$loaded[] = $row['id'];
			}
		}
		$web_next = $archive->next_pohrana( $settings->normalize_oznaka( (string) $settings->get( 'file_oznaka', '001' ) ) ?: '001' );
		$json = wp_json_encode( $rows, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT );
		if ( ! is_string( $json ) ) {
			$json = '';
		}
		$loaded_json = wp_json_encode( $loaded );
		if ( ! is_string( $loaded_json ) ) {
			$loaded_json = '[]';
		}
		$woo = CX_Sidrena_Plugin::woocommerce_active();

		?>
		<?php ?>
		<div id="sidrena-poslovnice-refused" class="cx-field__msg sidrena-poslovnice__refused" role="alert" hidden></div>
		<?php ?>
		<div id="sidrena-poslovnice-unreadable" class="cx-field__msg sidrena-poslovnice__refused" role="alert" hidden>
			<?php
			echo wp_kses(
				sprintf(
					esc_html__( 'The outlets did not load, so they cannot be edited or saved here right now. Your saved outlets and their price lists have not changed. Refresh the page. If this message comes back, %1$stell us%2$s.', 'cx-sidrena' ),
					'<a href="' . esc_url( CX_Sidrena_Admin_Status::report_links()['bug']['url'] ) . '" target="_blank" rel="noopener noreferrer">',
					'</a>'
				),
				array( 'a' => array( 'href' => array(), 'target' => array(), 'rel' => array() ) )
			);
			?>
		</div>
		<div class="sidrena-cijena-callout">
			<span class="dashicons dashicons-info-outline" aria-hidden="true"></span>
			<p>
				<?php
				echo esc_html(
					sprintf(
						__( 'The Pravilnik (NN 132/2026-1584) requires a price list for each outlet. The webshop is the first outlet. If you also sell elsewhere, for example in a shop, add that outlet below. Each outlet has its own public price list at a permanent address and its own archive: a price list stays public for 15 days after a newer one replaces it, as the Pravilnik requires. Assign manual items (services, shipping) to an outlet with the choice above the table in %s. Removing an outlet also deletes its manual items, and the archive of its price lists stays.', 'cx-sidrena' ),
						$woo ? __( 'Additional items', 'cx-sidrena' ) : __( 'Products', 'cx-sidrena' )
					)
				);
				?>
			</p>
		</div>

		<form method="post" action="<?php echo esc_url( $this->get_settings_tab_url( 'poslovnice' ) ); ?>" id="sidrena-poslovnice-form">
			<?php wp_nonce_field( 'sidrena_cijena_save_poslovnice', 'sidrena_cijena_poslovnice_nonce' ); ?>
			<input type="hidden" name="sidrena_cijena_action" value="save_poslovnice" />
			<input type="hidden" name="sidrena_cijena_poslovnice_json" id="sidrena-poslovnice-json" value="<?php echo esc_attr( $json ); ?>" />
			<input type="hidden" name="sidrena_cijena_poslovnice_loaded" id="sidrena-poslovnice-loaded" value="<?php echo esc_attr( $loaded_json ); ?>" />
			<?php ?>
			<input type="hidden" name="sidrena_cijena_poslovnice_ok" id="sidrena-poslovnice-ok" value="" />
			<input type="hidden" name="sidrena_cijena_poslovnice_cleared" id="sidrena-poslovnice-cleared" value="" />

			<section class="sidrena-cijena-card">
				<div class="sidrena-cijena-card__head">
					<h2><?php echo esc_html__( 'Webshop', 'cx-sidrena' ); ?></h2>
					<p><?php echo esc_html__( 'The webshop\'s price list is at the permanent address /sidrena-cijena.xml (or .csv). It has all published products and the manual items that are not assigned to another outlet.', 'cx-sidrena' ); ?></p>
				</div>

				<article class="sidrena-poslovnica sidrena-poslovnica--webshop">
					<div class="sidrena-poslovnica__grid">
						<p class="sidrena-poslovnica__field">
							<label for="sidrena_cijena_file_oblik"><?php echo esc_html__( 'Outlet type', 'cx-sidrena' ); ?></label>
							<input type="text" class="regular-text" id="sidrena_cijena_file_oblik" name="sidrena_cijena_file_oblik" value="<?php echo esc_attr( (string) $settings->get( 'file_oblik', 'webshop' ) ); ?>" />
							<span class="description"><?php echo esc_html__( 'Goes into the file name exactly as written, e.g. webshop.', 'cx-sidrena' ); ?></span>
						</p>
						<p class="sidrena-poslovnica__field">
							<label for="sidrena_cijena_file_oznaka"><?php echo esc_html__( 'Outlet label', 'cx-sidrena' ); ?></label>
							<input type="text" class="small-text" id="sidrena_cijena_file_oznaka" name="sidrena_cijena_file_oznaka" value="<?php echo esc_attr( (string) $settings->get( 'file_oznaka', '001' ) ); ?>" />
							<span class="cx-field__msg js-msg" id="sidrena_cijena_file_oznaka-msg" hidden></span>
							<span class="description"><?php echo esc_html__( 'E.g. 001: letters without diacritics, digits and hyphens. Goes into the file name.', 'cx-sidrena' ); ?></span>
						</p>
						<p class="sidrena-poslovnica__field">
							<label for="sidrena_cijena_file_pohrana"><?php echo esc_html__( 'Next storage number', 'cx-sidrena' ); ?></label>
							<input type="number" class="small-text" id="sidrena_cijena_file_pohrana" name="sidrena_cijena_file_pohrana" min="<?php echo esc_attr( (string) (int) $web_next ); ?>" step="1" value="<?php echo esc_attr( (string) (int) $web_next ); ?>" />
							<span class="description"><?php echo esc_html__( 'Goes up by one with each new price list file. You can raise it, but not lower it.', 'cx-sidrena' ); ?></span>
						</p>
					</div>
					<p class="description">
						<?php
						echo esc_html(
							sprintf(
								__( 'Next official name: %s', 'cx-sidrena' ),
								$export->legal_filename()
							)
						);
						?>
					</p>

					<div class="sidrena-poslovnice">
						<div class="sidrena-poslovnice__head">
							<h3><?php echo esc_html__( 'Additional outlets', 'cx-sidrena' ); ?></h3>
							<button type="button" class="button button-secondary" id="sidrena-poslovnica-add">
								<span class="dashicons dashicons-plus-alt2" aria-hidden="true"></span>
								<?php echo esc_html__( 'Add outlet', 'cx-sidrena' ); ?>
							</button>
						</div>
						<p class="description"><?php echo esc_html__( 'Each outlet\'s price list is at the permanent address /sidrena-cijena-LABEL.xml (or .csv).', 'cx-sidrena' ); ?></p>
						<div id="sidrena-poslovnice"></div>
					</div>
				</article>
			</section>

			<?php $this->render_save_button( __( 'Save outlets', 'cx-sidrena' ) ); ?>
			<p id="sidrena-poslovnice-saveoff" class="description" hidden><?php echo esc_html__( 'Saving is off because not everything loaded. See the message above.', 'cx-sidrena' ); ?></p>
		</form>
		<?php
