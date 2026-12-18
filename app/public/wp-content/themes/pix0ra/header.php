<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
$catalog = class_exists( 'Pix0ra_Dolibarr' ) ? Pix0ra_Dolibarr::instance()->get_catalog() : array( 'source' => 'demo' );
$is_live = ( isset( $catalog['source'] ) && 'dolibarr' === $catalog['source'] );
?>
<!doctype html>
<html <?php language_attributes(); ?>>
<head>
	<meta charset="<?php bloginfo( 'charset' ); ?>">
	<meta name="viewport" content="width=device-width, initial-scale=1">
	<link rel="icon" type="image/jpeg" href="<?php echo esc_url( get_template_directory_uri() . '/assets/images/pixora-logo-square.jpg' ); ?>">
	<?php wp_head(); ?>
</head>
<body <?php body_class(); ?>>
<?php wp_body_open(); ?>
<header class="px-header">
	<div class="px-container px-header-inner">
		<a class="px-logo" href="<?php echo esc_url( home_url( '/' ) ); ?>">
			<img class="px-logo-img" src="<?php echo esc_url( get_template_directory_uri() . '/assets/images/pixora-logo-wide.jpg' ); ?>" alt="<?php bloginfo( 'name' ); ?>">
			<span class="px-logo-tag">SFAX</span>
		</a>
		<nav class="px-nav" aria-label="Primary">
			<a href="#catalog">Collection</a>
			<a href="#studio">Studio</a>
			<a href="#contact">Contact</a>
			<?php if ( current_user_can( 'manage_options' ) ) : ?>
				<a href="<?php echo esc_url( admin_url( 'options-general.php?page=pix0ra-dolibarr' ) ); ?>">Dolibarr API</a>
			<?php endif; ?>
		</nav>
		<div class="px-status-pill" title="<?php echo $is_live ? 'Synced with Dolibarr ERP' : 'Preview Catalog (awaiting Dolibarr connection)'; ?>">
			<span class="px-dot <?php echo $is_live ? '' : 'is-demo'; ?>"></span>
			<span><?php echo $is_live ? 'Dolibarr Live' : 'Preview Mode'; ?></span>
		</div>
	</div>
</header>
