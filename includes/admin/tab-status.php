<?php

defined( 'ABSPATH' ) || exit;

$scan      = $status->scan();
$takeover  = $status->takeover_view();
$running   = $status->running_fill();
$n_missing = count( $scan['missing'] );
$setup     = $status->setup_row();
?>
<div class="cx-status-wrap">
<div class="notice inline cx-fill-notice" id="cx-fill-notice" role="status" hidden><p></p></div>
<div class="cx-status" id="cx-status">

	<?php if ( isset( $_GET['cx_updated'] ) ) : ?>
		<?php if ( '1' === $_GET['cx_updated'] ) : ?>
			<?php ?>
			<p class="cx-flash cx-flash--ok" data-anchor="cx-card"><?php echo esc_html( __( 'The price list has been built and published.', 'cx-sidrena' ) . CX_Sidrena_Admin::fallback_text() ); ?></p>
		<?php elseif ( 'b2b' === $_GET['cx_updated'] ) : ?>
			<div class="notice notice-info is-dismissible"><p><?php echo esc_html( CX_Sidrena_Export::b2b_message() ); ?></p></div>
		<?php elseif ( 'nobazna' === $_GET['cx_updated'] ) : ?>
			<?php ?>
			<div class="notice notice-error is-dismissible"><p><?php echo esc_html( CX_Sidrena_Export::no_bazna_message() ); ?></p></div>
		<?php elseif ( 'nooib' === $_GET['cx_updated'] ) : ?>
			<?php ?>
			<div class="notice notice-error is-dismissible"><p><?php echo esc_html( CX_Sidrena_Export::no_legal_id_message() ); ?></p></div>
		<?php elseif ( 'busy' === $_GET['cx_updated'] ) : ?>
			<?php ?>
			<div class="notice notice-info is-dismissible"><p><?php echo esc_html__( 'The price list is being generated right now. As soon as that is done, it will be generated once more.', 'cx-sidrena' ); ?></p></div>
		<?php elseif ( '0' === $_GET['cx_updated'] ) : ?>
			<div class="notice notice-error is-dismissible"><p><?php echo esc_html( __( 'The public price list was not built: a file could not be written. Check that WordPress may write to the uploads folder.', 'cx-sidrena' ) . ' ' . CX_Sidrena_Admin::retry_text() ); ?></p></div>
		<?php else : ?>
			<div class="notice notice-error is-dismissible"><p><?php echo esc_html( __( 'The public price list was not generated.', 'cx-sidrena' ) . ' ' . CX_Sidrena_Admin::retry_text() ); ?></p></div>
		<?php endif; ?>
	<?php endif; ?>

	<?php if ( $setup ) : ?>
		<?php ?>
		<div class="cx-top-row" id="cx-setup-row">
			<span class="cx-row__ic cx-row__ic--info" aria-hidden="true">i</span>
			<p class="cx-top-row__text"><b><?php echo esc_html__( 'Setup is not finished.', 'cx-sidrena' ); ?></b> <span class="cx-top-row__muted"><?php echo esc_html__( 'The guide takes you through three steps, from the OIB to the look.', 'cx-sidrena' ); ?></span></p>
			<a class="button" href="<?php echo esc_url( $setup['url'] ); ?>"><?php echo esc_html__( 'Continue the setup', 'cx-sidrena' ); ?></a>
		</div>
	<?php endif; ?>

	<?php if ( $takeover ) : ?>
		<?php ?>
		<div class="cx-top-row cx-takeover" id="cx-takeover">
			<span class="cx-row__ic cx-row__ic--info" aria-hidden="true">i</span>
			<div class="cx-takeover__body">
				<?php  ?>
				<p class="cx-takeover__title"><b><?php echo esc_html( sprintf( __( 'Cx-sidrena has taken over the data of the plugin “%s”.', 'cx-sidrena' ), $takeover['from'] ) ); ?></b></p>
				<?php  ?>
				<p class="cx-top-row__muted"><?php echo esc_html( sprintf( __( 'Settings: %1$d. Price list and archive files: %2$d. Bazna cijena values, dates and price history on products stay as they are, and the public price list stays at the same address.', 'cx-sidrena' ), $takeover['options'], $takeover['files'] ) ); ?></p>
				<?php if ( '' !== $takeover['off'] ) : ?>
					<?php  ?>
					<p class="cx-top-row__muted"><?php echo esc_html( sprintf( __( 'Switched off: %s. Cx-sidrena does the same, and two such plugins switched on together would show prices twice.', 'cx-sidrena' ), $takeover['off'] ) ); ?></p>
				<?php endif; ?>
				<?php if ( 'running' === $takeover['marks'] ) : ?>
					<p class="cx-top-row__muted"><?php echo esc_html__( 'The move from products is still running.', 'cx-sidrena' ); ?></p>
				<?php elseif ( $takeover['marks'] ) : ?>
					<details class="cx-takeover__marks">
						<summary><?php echo esc_html__( 'What was moved from products', 'cx-sidrena' ); ?> <span class="cx-tag"><?php echo esc_html__( 'new in 0.5', 'cx-sidrena' ); ?></span></summary>
						<table class="cx-takeover__table">
							<thead><tr>
								<th scope="col"><?php echo esc_html__( 'Field', 'cx-sidrena' ); ?></th>
								<th scope="col"><?php echo esc_html__( 'Moved', 'cx-sidrena' ); ?></th>
								<th scope="col"><?php echo esc_html__( 'Already set here', 'cx-sidrena' ); ?></th>
								<th scope="col"><?php echo esc_html__( 'Not moved', 'cx-sidrena' ); ?></th>
							</tr></thead>
							<tbody>
								<?php foreach ( $takeover['marks'] as $mark ) : ?>
									<tr>
										<th scope="row"><?php echo esc_html( $mark['what'] ); ?></th>
										<td><?php echo esc_html( (string) $mark['moved'] ); ?></td>
										<td><?php echo esc_html( (string) $mark['kept'] ); ?></td>
										<td><?php echo esc_html( $mark['not'] ); ?></td>
									</tr>
								<?php endforeach; ?>
							</tbody>
						</table>
					</details>
				<?php endif; ?>
			</div>
			<a class="button" href="<?php echo esc_url( wp_nonce_url( add_query_arg( 'cx_sidrena_takeover_seen', '1', CX_Sidrena_Admin_Status::url() ), 'cx_sidrena_takeover_seen' ) ); ?>"><?php echo esc_html__( 'Close', 'cx-sidrena' ); ?></a>
		</div>
	<?php endif; ?>

	<?php
	$hero     = $status->hero();
	$pub_row  = $status->published_row();
	$out_row  = $status->outside_row();
	$tell_url = CX_Sidrena_Admin_Status::report_links()['bug']['url'];
	$icon     = static function ( $level ) {
		return 'green' === $level ? '✓' : ( 'grey' === $level ? '–' : '!' );
	};
	$buttons  = static function ( array $keys, $main ) use ( $status ) {
		echo $status->buttons_html( $keys, $main );
	};
	?>
	<div class="cx-status__cols cx-status__cols--two">
	<div class="cx-status__main">
		<?php ?>
		<?php echo $status->card_html( $hero ); ?>

		<h3 class="cx-status__law"><?php echo esc_html__( 'What the law asks of your shop', 'cx-sidrena' ); ?></h3>
		<div class="cx-rows">
			<?php
			echo $status->row_html( $status->legal_row() );
			?>
				<?php if ( null !== $pub_row ) : ?>
					<div class="cx-row cx-row--<?php echo esc_attr( $pub_row['level'] ); ?>" id="cx-row-published" data-level="<?php echo esc_attr( $pub_row['level'] ); ?>">
						<span class="cx-row__ic" aria-hidden="true"><?php echo esc_html( $icon( $pub_row['level'] ) ); ?></span>
						<div class="cx-row__lab">
							<b class="cx-row__title"><?php echo esc_html( $pub_row['title'] ); ?></b>
							<?php if ( '' !== $pub_row['text'] ) : ?>
								<div class="cx-row__desc"><?php echo esc_html( $pub_row['text'] ); ?></div>
							<?php endif; ?>
						</div>
						<div class="cx-row__ctl"><?php $buttons( $pub_row['buttons'], false ); ?></div>
					</div>
				<?php endif; ?>
				<?php if ( null !== $out_row ) : ?>
					<div class="cx-row cx-row--<?php echo esc_attr( $out_row['level'] ); ?>" id="cx-row-outside" data-level="<?php echo esc_attr( $out_row['level'] ); ?>" aria-live="polite">
						<span class="cx-row__ic" aria-hidden="true"><?php echo esc_html( $icon( $out_row['level'] ) ); ?></span>
						<div class="cx-row__lab">
							<b class="cx-row__title"><?php echo esc_html__( 'Customers can open the price list', 'cx-sidrena' ); ?> <span class="cx-tag"><?php echo esc_html__( 'new in 0.5', 'cx-sidrena' ); ?></span></b>
							<div class="cx-row__desc"><?php echo esc_html( $out_row['text'] ); ?></div>
							<?php if ( '' !== $out_row['pending'] ) : ?>
								<div class="cx-row__desc cx-row__pending"><?php echo esc_html( $out_row['pending'] ); ?></div>
							<?php endif; ?>
							<p class="cx-row__said" role="status" hidden></p>
						</div>
						<div class="cx-row__ctl">
							<button type="button" class="button cx-outside-check"><?php echo $out_row['checked'] ? esc_html__( 'Check again', 'cx-sidrena' ) : esc_html__( 'Check now', 'cx-sidrena' ); ?></button>
							<?php if ( $out_row['tell'] ) : ?>
								<a class="button cx-tell-link" href="<?php echo esc_url( $tell_url ); ?>"><?php echo esc_html__( 'Tell us', 'cx-sidrena' ); ?></a>
							<?php endif; ?>
						</div>
					</div>
				<?php endif; ?>
			<?php
			$others = $status->problem_rows( array( 'two_cat', 'late' ), CX_Sidrena_Admin_Status::FIX_ROWS );
			$attn   = $n_missing > 0 || $others['rows'];
			echo $status->row_html( $status->bazna_row(), $attn ? 'cx-attention' : '' );
			?>
			<?php if ( $attn ) : ?>
				<?php ?>
				<div class="cx-row__nest" id="cx-attention" hidden>
					<?php if ( $n_missing > 0 ) : ?>
						<div class="cx-fix cx-fix--row" id="cx-fix-nest"></div>
					<?php endif; ?>
					<?php if ( $others['rows'] ) : ?>
						<?php if ( $n_missing > 0 ) : ?>
							<?php  ?>
							<h4 class="cx-row__nest-title"><?php echo esc_html( sprintf( __( 'To check (%d)', 'cx-sidrena' ), count( $others['rows'] ) + $others['more'] ) ); ?></h4>
						<?php endif; ?>
						<table class="widefat striped cx-status__table">
							<thead><tr>
								<th><?php echo esc_html__( 'Product', 'cx-sidrena' ); ?></th>
								<th><?php echo esc_html__( 'Problem', 'cx-sidrena' ); ?></th>
								<th><?php echo esc_html__( 'Fix', 'cx-sidrena' ); ?></th>
							</tr></thead>
							<tbody>
								<?php foreach ( $others['rows'] as $row ) : ?>
									<tr data-id="<?php echo esc_attr( (string) $row['id'] ); ?>" data-problem="<?php echo esc_attr( $row['problem'] ); ?>">
										<td><a href="<?php echo esc_url( $row['edit'] ); ?>"><?php echo esc_html( $row['name'] ); ?></a></td>
										<td><?php echo esc_html( CX_Sidrena_Admin_Status::problem_text( $row['problem'] ) ); ?></td>
										<td>
											<?php if ( 'two_cat' === $row['problem'] ) : ?>
												<button type="button" class="button cx-keep-earlier" data-id="<?php echo esc_attr( (string) $row['id'] ); ?>"><?php echo esc_html__( 'Keep earlier', 'cx-sidrena' ); ?></button>
											<?php else : ?>
												<a class="button" href="<?php echo esc_url( $row['edit'] ); ?>"><?php echo esc_html__( 'Open product', 'cx-sidrena' ); ?></a>
											<?php endif; ?>
										</td>
									</tr>
								<?php endforeach; ?>
							</tbody>
						</table>
						<?php if ( $others['more'] > 0 ) : ?>
							<?php  ?>
							<p class="cx-fix__more"><?php echo esc_html( sprintf( _n( 'and %d more product', 'and %d more products', $others['more'], 'cx-sidrena' ), $others['more'] ) ); ?> · <a href="<?php echo esc_url( add_query_arg( array( 'post_type' => 'product', 'cx_bazna_filter' => 'attention' ), admin_url( 'edit.php' ) ) ); ?>"><?php echo esc_html__( 'See them all in Products', 'cx-sidrena' ); ?></a></p>
						<?php endif; ?>
					<?php endif; ?>
				</div>
			<?php endif; ?>
			<?php
			if ( $display ) {
				$display_html = $status->row_html( $status->display_row( $display ) );
				echo '' !== $display_html ? $display_html : '<div id="cx-row-display" hidden></div>';
				echo $status->row_html( $status->cjenik_twice_row() );
			}
			echo $status->row_html( $status->n30_row() );
			echo $status->row_html( $status->places_row() );
			foreach ( $status->extra_rows() as $extra ) {
				echo $status->row_html( $extra );
			}
			$base_view = CX_Sidrena_Admin::base_step_view();
			$base_on   = null !== $base_view && 'success' !== $base_view[0];
			?>
			<?php if ( $base_on ) : ?>
				<div class="cx-row cx-row--yellow" id="cx-base-step" data-level="yellow">
					<span class="cx-row__ic" aria-hidden="true">!</span>
					<div class="cx-row__lab"><span class="cx-row__desc"><?php echo esc_html( $base_view[1] ); ?></span></div>
					<div class="cx-row__ctl"><?php echo $base_view[2] ? CX_Sidrena_Admin::base_retry_button( 'button' ) : ''; ?></div>
				</div>
			<?php endif; ?>
		</div>
		<?php
		if ( $base_on && $base_view[2] ) {
			CX_Sidrena_Admin::base_retry_form( 'status' );
		}
		$remind = $status->reminder_rows();
		?>
		<?php if ( $remind['rows'] ) : ?>
			<?php ?>
			<h3 class="cx-status__law cx-status__remind-title"><?php echo esc_html__( 'Reminder', 'cx-sidrena' ); ?></h3>
			<div class="cx-rows" id="cx-remind">
				<?php foreach ( $remind['rows'] as $row ) : ?>
					<div class="cx-row cx-row--grey" data-level="grey" data-id="<?php echo esc_attr( (string) $row['id'] ); ?>">
						<span class="cx-row__ic cx-row__ic--info" aria-hidden="true">i</span>
						<div class="cx-row__lab">
							<span class="cx-row__title"><?php echo esc_html( $row['name'] ); ?></span>
							<span class="cx-row__desc"><?php echo esc_html( CX_Sidrena_Admin_Status::problem_text( 'n30_reminder' ) ); ?></span>
						</div>
						<div class="cx-row__ctl"><a class="button" href="<?php echo esc_url( $row['edit'] ); ?>"><?php echo esc_html__( 'Open product', 'cx-sidrena' ); ?></a></div>
					</div>
				<?php endforeach; ?>
			</div>
			<?php if ( $remind['more'] > 0 ) : ?>
				<?php  ?>
				<p class="cx-fix__more"><?php echo esc_html( sprintf( _n( 'and %d more product', 'and %d more products', $remind['more'], 'cx-sidrena' ), $remind['more'] ) ); ?></p>
			<?php endif; ?>
		<?php endif; ?>
		<?php $recent = $status->recent_changes(); ?>
		<?php if ( $recent ) : ?>
			<?php ?>
			<h3 class="cx-status__law cx-status__recent-title"><?php echo esc_html__( 'Recent changes', 'cx-sidrena' ); ?> <span class="cx-tag"><?php echo esc_html__( 'new in 0.5', 'cx-sidrena' ); ?></span></h3>
			<div class="cx-rows" id="cx-recent">
				<?php foreach ( $recent as $r ) : ?>
					<div class="cx-row cx-row--grey cx-recent__row" data-level="grey">
						<span class="cx-row__ic cx-row__ic--info cx-recent__ic" aria-hidden="true"><?php echo esc_html( $r['icon'] ); ?></span>
						<div class="cx-row__lab">
							<span class="cx-row__title cx-recent__what"><?php echo esc_html( $r['title'] ); ?></span>
							<span class="cx-row__desc"><?php echo esc_html( $r['detail'] ); ?></span>
						</div>
						<span class="cx-recent__when"><?php echo esc_html( $r['when'] ); ?></span>
					</div>
				<?php endforeach; ?>
			</div>
		<?php endif; ?>
	</div>
	<aside class="cx-status__side">
		<?php if ( CX_Sidrena_Plugin::woocommerce_active() && ! CX_Sidrena_Settings::instance()->is_b2b_only() ) : ?>
			<?php ?>
			<section class="cx-side-card" id="cx-customer-view">
				<div class="cx-side-card__head">
					<h2><?php echo esc_html__( 'How customers see it', 'cx-sidrena' ); ?></h2>
					<a class="cx-side-card__more" href="<?php echo esc_url( add_query_arg( array( 'page' => 'sidrena-cijena', 'tab' => 'settings' ), admin_url( 'admin.php' ) ) . '#cx-label' ); ?>"><?php echo esc_html__( 'Change the look', 'cx-sidrena' ); ?> ›</a>
				</div>
				<div class="cx-side-card__preview" id="cx-preview-one"></div>
			</section>
		<?php endif; ?>
		<?php
		$links = $status->public_links();
		if ( $links ) :
			?>
			<section class="cx-side-card" id="cx-public-links">
				<div class="cx-side-card__head">
					<h2><?php echo esc_html__( 'Public price list', 'cx-sidrena' ); ?></h2>
					<a class="cx-side-card__more" href="<?php echo esc_url( add_query_arg( array( 'page' => 'sidrena-cijena', 'tab' => 'settings' ), admin_url( 'admin.php' ) ) . '#cx-public' ); ?>"><?php echo esc_html__( 'Price list', 'cx-sidrena' ); ?> ›</a>
				</div>
				<?php foreach ( $links as $link ) : ?>
					<div class="cx-side-card__row">
						<div class="cx-side-card__lab">
							<b><?php echo esc_html( $link['name'] ); ?></b>
							<span class="cx-side-card__url"><?php echo esc_html( $link['url'] ); ?></span>
						</div>
						<?php if ( $link['copy'] ) : ?>
							<?php  ?>
							<button type="button" class="button" data-cx-copy="<?php echo esc_attr( $link['url'] ); ?>" data-cx-toast="<?php echo esc_attr( sprintf( __( 'Copied: %s. Paste it to the inspection or to a price comparison service.', 'cx-sidrena' ), $link['url'] ) ); ?>"><?php echo esc_html__( 'Copy', 'cx-sidrena' ); ?></button>
						<?php else : ?>
							<a class="button" href="<?php echo esc_url( $link['url'] ); ?>" target="_blank" rel="noopener noreferrer"><?php echo esc_html__( 'Open', 'cx-sidrena' ); ?></a>
						<?php endif; ?>
					</div>
				<?php endforeach; ?>
			</section>
		<?php endif; ?>
		<p class="cx-status__report">
			<?php foreach ( CX_Sidrena_Admin_Status::report_links() as $key => $link ) : ?>
				<a href="<?php echo esc_url( $link['url'] ); ?>"<?php echo 'mail' === $key ? '' : ' target="_blank" rel="noopener noreferrer"'; ?>><?php echo esc_html( $link['label'] ); ?></a><?php echo 'mail' === $key ? '' : ' · '; ?>
			<?php endforeach; ?>
		</p>
	</aside>
	</div>

	<div class="cx-fill-progress" id="cx-fill-progress" data-job="<?php echo esc_attr( $running ? (string) $running['job'] : '' ); ?>"<?php echo $running ? '' : ' hidden'; ?>>
		<?php ?>
		<p><span class="cx-fill-progress__text"><?php echo esc_html( CX_Sidrena_Admin_Status::bar_text( $running ? $status->running_label() : '' ) ); ?></span>
			<span class="cx-fill-progress__count"><?php echo $running ? esc_html( (int) $running['processed'] . ' / ' . (int) $running['total'] ) : ''; ?></span></p>
		<progress max="<?php echo esc_attr( (string) ( $running ? max( 1, (int) $running['total'] ) : 1 ) ); ?>" value="<?php echo esc_attr( (string) ( $running ? (int) $running['processed'] : 0 ) ); ?>"></progress>
		<p class="description"><?php echo esc_html__( 'You may close this page. The work continues, and this bar shows it again when you come back.', 'cx-sidrena' ); ?></p>
	</div>

	<?php if ( $n_missing > 0 ) : ?>
		<?php ?>
		<script type="application/json" id="cx-fix-data"><?php echo wp_json_encode( $status->fix_data(), JSON_HEX_TAG | JSON_HEX_AMP ); ?></script>
	<?php endif; ?>

</div>

</div>
