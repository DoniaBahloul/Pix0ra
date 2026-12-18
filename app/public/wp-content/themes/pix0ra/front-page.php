<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
get_header();

$catalog    = class_exists( 'Pix0ra_Dolibarr' ) ? Pix0ra_Dolibarr::instance()->get_catalog() : array(
	'source'     => 'demo',
	'currency'   => 'TND',
	'categories' => array(),
	'products'   => array(),
);
$products   = $catalog['products'] ?? array();
$categories = $catalog['categories'] ?? array();
$currency   = $catalog['currency'] ?? 'TND';
$in_stock_count = count( array_filter( $products, function ( $p ) { return (float) ( $p['stock'] ?? 0 ) > 0; } ) );
?>

<main>
	<section class="px-hero">
		<div class="px-container px-hero-grid">
			<div>
				<span class="px-eyebrow">New Season · Sfax Streetwear</span>
				<h1>Built for the street. Cut for everyday wear.</h1>
				<p>
					Welcome to <strong>Pix0ra</strong> — curated heavyweight essentials, utility cargos, and limited drops
					connected directly to our live inventory.
				</p>
				<div class="px-hero-actions">
					<a href="#catalog" class="px-btn px-btn-primary">Browse Collection</a>
					<a href="#studio" class="px-btn px-btn-ghost">About Pix0ra</a>
				</div>
			</div>

			<div class="px-hero-card">
				<span class="px-eyebrow" style="margin-bottom:0;">Live Catalog Snapshot</span>
				<h2 style="font-size:1.45rem;">Pix0ra Drop 01</h2>
				<p style="margin:0;color:var(--muted);font-size:0.9rem;">
					Real-time stock visibility, instant category filtering, and direct order requests.
				</p>
				<div class="px-stat-row">
					<div class="px-stat">
						<strong><?php echo count( $products ); ?></strong>
						<span>Pieces</span>
					</div>
					<div class="px-stat">
						<strong><?php echo $in_stock_count; ?></strong>
						<span>In Stock</span>
					</div>
					<div class="px-stat">
						<strong><?php echo esc_html( $currency ); ?></strong>
						<span>Local Pricing</span>
					</div>
				</div>
			</div>
		</div>
	</section>

	<section class="px-section" id="catalog">
		<div class="px-container">
			<div class="px-section-head">
				<div>
					<h2>Collection</h2>
					<p class="px-section-sub">Filter by category, search by name or reference, and reserve your size.</p>
				</div>
			</div>

			<div class="px-toolbar">
				<div class="px-pills" id="pxCategoryPills">
					<button type="button" class="px-pill is-active" data-cat="all">All</button>
					<?php foreach ( $categories as $cat ) : ?>
						<button type="button" class="px-pill" data-cat="<?php echo esc_attr( strtolower( $cat['label'] ) ); ?>">
							<?php echo esc_html( $cat['label'] ); ?>
						</button>
					<?php endforeach; ?>
				</div>

				<div class="px-search-wrap">
					<label class="px-check">
						<input type="checkbox" id="pxInStockOnly">
						<span>In stock only</span>
					</label>
					<input type="search" id="pxSearchInput" class="px-input" placeholder="Search pieces or ref...">
				</div>
			</div>

			<div class="px-grid" id="pxProductGrid">
				<?php if ( empty( $products ) ) : ?>
					<div class="px-empty">
						Aucun produit Dolibarr disponible pour le moment. Ajoutez des produits en vente dans Dolibarr pour les afficher ici.
					</div>
				<?php else : ?>
				<?php foreach ( $products as $item ) :
					$stock       = (float) ( $item['stock'] ?? 0 );
					$stock_class = $stock <= 0 ? 'is-out' : ( $stock <= 5 ? 'is-low' : 'is-in' );
					$stock_label = $stock <= 0 ? 'Out of stock' : ( $stock <= 5 ? 'Low stock (' . (int) $stock . ')' : 'In stock (' . (int) $stock . ')' );
					$cat_slug    = strtolower( $item['category'] ?? 'collection' );
					$search_hay  = strtolower( ( $item['label'] ?? '' ) . ' ' . ( $item['ref'] ?? '' ) . ' ' . ( $item['description'] ?? '' ) . ' ' . $cat_slug );
				?>
					<article class="px-card"
						data-cat="<?php echo esc_attr( $cat_slug ); ?>"
						data-stock="<?php echo esc_attr( $stock ); ?>"
						data-search="<?php echo esc_attr( $search_hay ); ?>">
						<div class="px-card-media">
							<?php if ( ! empty( $item['badge'] ) ) : ?>
								<span class="px-badge"><?php echo esc_html( $item['badge'] ); ?></span>
							<?php endif; ?>
							<span class="px-stock <?php echo esc_attr( $stock_class ); ?>"><?php echo esc_html( $stock_label ); ?></span>
							<?php if ( ! empty( $item['image'] ) ) : ?>
								<img class="px-card-img" src="<?php echo esc_url( $item['image'] ); ?>" alt="<?php echo esc_attr( $item['label'] ?? '' ); ?>" loading="lazy">
							<?php else : ?>
								<span class="px-card-monogram">PIX0RA</span>
							<?php endif; ?>
						</div>
						<div class="px-card-body">
							<div class="px-card-meta">
								<span><?php echo esc_html( $item['category'] ?? 'Collection' ); ?></span>
								<span><?php echo esc_html( $item['ref'] ?? '' ); ?></span>
							</div>
							<h3 class="px-card-title"><?php echo esc_html( $item['label'] ?? '' ); ?></h3>
							<p class="px-card-desc"><?php echo esc_html( $item['description'] ?? '' ); ?></p>
							<div class="px-card-foot">
								<div class="px-price">
									<?php echo esc_html( number_format( (float) ( $item['price'] ?? 0 ), 2 ) ); ?>
									<small><?php echo esc_html( $currency ); ?></small>
								</div>
								<button
									type="button"
									class="px-btn px-btn-primary px-order-btn"
									data-id="<?php echo esc_attr( $item['id'] ?? 0 ); ?>"
									data-ref="<?php echo esc_attr( $item['ref'] ?? '' ); ?>"
									data-label="<?php echo esc_attr( $item['label'] ?? '' ); ?>"
									data-price="<?php echo esc_attr( number_format( (float) ( $item['price'] ?? 0 ), 2 ) . ' ' . $currency ); ?>">
									Order
								</button>
							</div>
						</div>
					</article>
				<?php endforeach; ?>
				<?php endif; ?>
			</div>
		</div>
	</section>

	<section class="px-band" id="studio">
		<div class="px-container px-band-grid">
			<div class="px-feature">
				<h3>Heavyweight Fabrics</h3>
				<p>Selected cottons, French terry, and utility blends built to keep their structure wash after wash.</p>
			</div>
			<div class="px-feature">
				<h3>Live Stock Sync</h3>
				<p>Connected directly to Dolibarr inventory so prices and availability stay aligned with our Sfax store.</p>
			</div>
			<div class="px-feature">
				<h3>Fast Local Pickup &amp; Delivery</h3>
				<p>Reserve any piece online in seconds for in-store pickup in Sfax or nationwide delivery across Tunisia.</p>
			</div>
		</div>
	</section>

	<?php $doli_users = class_exists( 'Pix0ra_Dolibarr' ) ? Pix0ra_Dolibarr::instance()->get_users() : array(); ?>
	<section class="px-band px-contact-section" id="contact">
		<div class="px-container">
			<div class="px-contact-head">
				<div>
					<h2 class="px-section-title">Contact &amp; Équipe</h2>
					<p class="px-section-sub">Utilisateurs synchronisés depuis Dolibarr ERP</p>
				</div>
			</div>
			<?php if ( ! empty( $doli_users ) ) : ?>
				<div class="px-team-grid">
					<?php foreach ( $doli_users as $member ) :
						$parts    = preg_split( '/\s+/', trim( $member['name'] ) );
						$initials = '';
						foreach ( array_slice( $parts, 0, 2 ) as $part ) {
							$initials .= strtoupper( substr( $part, 0, 1 ) );
						}
					?>
						<article class="px-team-card">
							<div class="px-team-avatar"><?php echo esc_html( $initials ?: 'PX' ); ?></div>
							<div class="px-team-info">
								<h3><?php echo esc_html( $member['name'] ); ?></h3>
								<p class="px-team-role">
									<?php echo esc_html( ! empty( $member['job'] ) ? $member['job'] : '@' . $member['login'] ); ?>
								</p>
								<div class="px-team-links">
									<?php if ( ! empty( $member['email'] ) ) : ?>
										<a href="mailto:<?php echo esc_attr( $member['email'] ); ?>"><?php echo esc_html( $member['email'] ); ?></a>
									<?php endif; ?>
									<?php if ( ! empty( $member['phone'] ) ) : ?>
										<a href="tel:<?php echo esc_attr( $member['phone'] ); ?>"><?php echo esc_html( $member['phone'] ); ?></a>
									<?php endif; ?>
								</div>
							</div>
						</article>
					<?php endforeach; ?>
				</div>
			<?php else : ?>
				<p class="px-section-sub">Aucun utilisateur Dolibarr disponible pour le moment.</p>
			<?php endif; ?>
		</div>
	</section>
</main>

<?php
get_footer();
