<?php
if ( ! defined( 'ABSPATH' ) ) exit;
/**
 * @param array $tests
 * @return array
 */
function pmxi_site_status_tests( $tests ) {
	$tests['direct']['wp_all_import_private_folders'] = array(
		'label' => __( 'WP All Import private folders', 'wp-all-import' ),
		'test'  => 'pmxi_site_status_private_folders',
	);

	return $tests;
}

/**
 * @return array Site Health result
 */
function pmxi_site_status_private_folders() {
	$result = array(
		'label'       => __( 'WP All Import\'s private folders are protected', 'wp-all-import' ),
		'status'      => 'good',
		'badge'       => array(
			'label' => __( 'Security', 'wp-all-import' ),
			'color' => 'blue',
		),
		'description' => '<p>' . __( 'Import logs and import files in the wpallimport/logs and wpallimport/uploads folders cannot be downloaded from the web: a test file in each was blocked. Files in wpallimport/files are not blocked and can be downloaded by anyone who knows their address.', 'wp-all-import' ) . '</p>',
		'actions'     => '',
		'test'        => 'wp_all_import_private_folders',
	);

	$status = PMXI_Plugin::directory_guards_status( true );

	if ( 'exposed' === $status ) {
		$result['label']          = __( 'WP All Import\'s private folders can be downloaded from the web', 'wp-all-import' );
		$result['status']         = 'critical';
		$result['badge']['color'] = 'red';
		$result['description']    = '<p>' . __( 'A test file in the wpallimport/logs or wpallimport/uploads folder could be downloaded from the web, so anyone who knows a file\'s address can download import logs and import files. WP All Import blocks its logs, temp, uploads and history folders with .htaccess rules, which only Apache reads. Ask your host to block them; on nginx, add this to the site\'s server block:', 'wp-all-import' ) . '</p><pre>' . esc_html( PMXI_Plugin::directory_guards_nginx_rules() ) . '</pre>';
	} elseif ( 'unknown' === $status ) {
		$result['label']       = __( 'WP All Import\'s private folders could not be checked', 'wp-all-import' );
		$result['description'] = '<p>' . __( 'The site could not request a test file from its own uploads folder, so it is not known whether the wpallimport/logs and wpallimport/uploads folders can be downloaded from the web.', 'wp-all-import' ) . '</p>';
	}

	return $result;
}
