<?php
/**
 * Template: Admin Success Notice
 * Displayed after the store was connected to a PaymentHood project.
 *
 * Variables provided by render_admin_notices():
 *   $project_label    (string) Name of the project now connected, or its id where it has no name. May be empty.
 *   $project_replaced (bool)   Whether the connect replaced another project.
 */
defined( 'ABSPATH' ) || exit;
?>
<div class="notice notice-success is-dismissible">
	<p><strong>PaymentHood:</strong>
		<?php
		if ( $project_label !== '' ) {
			printf(
				/* translators: %s: name of the PaymentHood project, wrapped in <strong> tags. */
				esc_html__( 'This store is now connected to project %s.', 'paymenthood' ),
				'<strong>' . esc_html( $project_label ) . '</strong>'
			);
		} else {
			esc_html_e( 'Setup completed successfully.', 'paymenthood' );
		}

		if ( $project_replaced ) {
			echo ' ';
			esc_html_e( 'It replaced the project that was connected before.', 'paymenthood' );
		}
		?>
	</p>
</div>
