<?php
/**
 * Pix0ra theme functions and assets.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

add_action( 'after_setup_theme', function () {
	add_theme_support( 'title-tag' );
	add_theme_support( 'post-thumbnails' );
	register_nav_menus( array(
		'primary' => 'Primary Menu',
	) );
} );

add_action( 'wp_enqueue_scripts', function () {
	wp_enqueue_style(
		'pix0ra-fonts',
		'https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600&family=JetBrains+Mono:wght@400;500;600&family=Pixelify+Sans:wght@500;600;700&display=swap',
		array(),
		null
	);

	wp_enqueue_style(
		'pix0ra-style',
		get_stylesheet_uri(),
		array( 'pix0ra-fonts' ),
		'1.0.0'
	);

	wp_enqueue_script(
		'pix0ra-app',
		get_template_directory_uri() . '/assets/app.js',
		array(),
		'1.0.0',
		true
	);

	wp_localize_script(
		'pix0ra-app',
		'Pix0raConfig',
		array(
			'orderEndpoint' => esc_url_raw( rest_url( 'pix0ra/v1/order' ) ),
			'nonce'         => wp_create_nonce( 'wp_rest' ),
		)
	);
} );
