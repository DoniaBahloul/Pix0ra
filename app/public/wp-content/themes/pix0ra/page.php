<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
get_header();
?>
<main class="px-section">
	<div class="px-container">
		<?php if ( have_posts() ) : while ( have_posts() ) : the_post(); ?>
			<article style="max-width:760px;">
				<h1 style="margin-bottom:16px;"><?php the_title(); ?></h1>
				<div style="color:var(--muted);"><?php the_content(); ?></div>
			</article>
		<?php endwhile; endif; ?>
	</div>
</main>
<?php
get_footer();
