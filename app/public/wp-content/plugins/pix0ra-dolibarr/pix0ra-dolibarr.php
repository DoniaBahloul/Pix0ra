<?php
/**
 * Plugin Name: Pix0ra Dolibarr Connect
 * Description: Connects the Pix0ra storefront to Dolibarr REST API for live products, categories, stock, and customer orders/inquiries.
 * Version: 1.0.0
 * Author: Pix0ra
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Pix0ra_Dolibarr {

	const OPTION_KEY       = 'pix0ra_dolibarr_settings';
	const INQUIRIES_OPTION = 'pix0ra_pending_inquiries';
	const LAST_SYNC_OPTION = 'pix0ra_doli_last_sync';
	const TRANSIENT_PRODS   = 'pix0ra_doli_products';
	const TRANSIENT_CATS    = 'pix0ra_doli_categories';
	const TRANSIENT_USERS   = 'pix0ra_doli_users';
	const TRANSIENT_OFFLINE = 'pix0ra_doli_offline';

	private static $instance = null;
	private $catalog_cache   = null;
	private $users_cache     = null;

	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	private function __construct() {
		add_action( 'admin_menu', array( $this, 'register_admin_menu' ) );
		add_action( 'admin_init', array( $this, 'register_settings' ) );
		add_action( 'rest_api_init', array( $this, 'register_rest_routes' ) );
		add_shortcode( 'pix0ra_catalog', array( $this, 'render_catalog_shortcode' ) );

		// WooCommerce <-> Dolibarr synchronization hooks.
		add_action( 'woocommerce_checkout_order_processed', array( $this, 'sync_wc_order_to_dolibarr' ), 20, 1 );
		add_action( 'woocommerce_order_status_processing', array( $this, 'sync_wc_order_to_dolibarr' ), 20, 1 );
		add_action( 'woocommerce_customer_save_address', array( $this, 'sync_wp_customer_to_dolibarr' ), 20, 1 );
		add_action( 'pix0ra_dolibarr_cron_sync', array( $this, 'sync_products_to_woocommerce' ) );
		add_action( 'init', array( $this, 'maybe_schedule_cron' ) );
	}

	public function maybe_schedule_cron() {
		if ( ! wp_next_scheduled( 'pix0ra_dolibarr_cron_sync' ) ) {
			wp_schedule_event( time() + 60, 'hourly', 'pix0ra_dolibarr_cron_sync' );
		}
		if ( class_exists( 'WooCommerce' ) && ! get_option( self::LAST_SYNC_OPTION ) && ! get_transient( 'pix0ra_doli_sync_lock' ) ) {
			set_transient( 'pix0ra_doli_sync_lock', 1, 60 );
			$this->sync_products_to_woocommerce();
		}
	}

	public function get_settings() {
		$defaults = array(
			'base_url'  => 'http://localhost:8080/dolibarr',
			'api_key'   => 'hVKY081zahAP5Cbhz4w73oo9MH9yHU2H',
			'currency'  => 'TND',
			'cache_ttl' => 15,
		);
		$saved = get_option( self::OPTION_KEY, array() );
		return wp_parse_args( is_array( $saved ) ? $saved : array(), $defaults );
	}

	public function register_admin_menu() {
		add_options_page(
			'Pix0ra Dolibarr',
			'Pix0ra Dolibarr',
			'manage_options',
			'pix0ra-dolibarr',
			array( $this, 'render_settings_page' )
		);
	}

	public function register_settings() {
		register_setting( 'pix0ra_dolibarr_group', self::OPTION_KEY, array( $this, 'sanitize_settings' ) );
	}

	public function sanitize_settings( $input ) {
		return array(
			'base_url'  => esc_url_raw( untrailingslashit( trim( $input['base_url'] ?? '' ) ) ),
			'api_key'   => sanitize_text_field( trim( $input['api_key'] ?? '' ) ),
			'currency'  => sanitize_text_field( trim( $input['currency'] ?? 'TND' ) ),
			'cache_ttl' => max( 0, absint( $input['cache_ttl'] ?? 300 ) ),
		);
	}

	public function api_request( $endpoint, $method = 'GET', $body = null, $timeout = 4 ) {
		$settings = $this->get_settings();
		if ( empty( $settings['base_url'] ) || empty( $settings['api_key'] ) ) {
			return new WP_Error( 'missing_config', 'Dolibarr Base URL or API key is not configured.' );
		}

		$url  = trailingslashit( $settings['base_url'] ) . 'api/index.php/' . ltrim( $endpoint, '/' );
		$args = array(
			'method'  => $method,
			'timeout' => $timeout,
			'headers' => array(
				'DOLAPIKEY'    => $settings['api_key'],
				'Accept'       => 'application/json',
				'Content-Type' => 'application/json',
			),
		);

		if ( null !== $body ) {
			$args['body'] = wp_json_encode( $body );
		}

		$response = wp_remote_request( $url, $args );
		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$code = wp_remote_retrieve_response_code( $response );
		$raw  = wp_remote_retrieve_body( $response );
		$data = json_decode( $raw, true );

		if ( $code < 200 || $code >= 300 ) {
			$msg = is_array( $data ) && isset( $data['error']['message'] ) ? $data['error']['message'] : 'HTTP ' . $code;
			return new WP_Error( 'dolibarr_http_error', $msg );
		}

		if ( null === $data && '' !== trim( $raw ) ) {
			return new WP_Error( 'invalid_json', 'Dolibarr returned a non-JSON response.' );
		}

		return $data;
	}

	public function get_catalog() {
		if ( null !== $this->catalog_cache ) {
			return $this->catalog_cache;
		}

		$settings = $this->get_settings();
		$ttl      = (int) $settings['cache_ttl'];

		$cached_prods = $ttl > 0 ? get_transient( self::TRANSIENT_PRODS ) : false;
		$cached_cats  = $ttl > 0 ? get_transient( self::TRANSIENT_CATS ) : false;

		if ( is_array( $cached_prods ) && is_array( $cached_cats ) ) {
			$this->catalog_cache = array(
				'source'     => 'dolibarr',
				'currency'   => $settings['currency'],
				'categories' => $cached_cats,
				'products'   => $cached_prods,
			);
			return $this->catalog_cache;
		}

		$offline_err = get_transient( self::TRANSIENT_OFFLINE );
		if ( false !== $offline_err ) {
			$this->catalog_cache = array(
				'source'     => 'offline',
				'error'      => $offline_err,
				'currency'   => $settings['currency'],
				'categories' => array(),
				'products'   => array(),
			);
			return $this->catalog_cache;
		}

		$cats_raw  = $this->api_request( 'categories?type=product&limit=50', 'GET', null, 2 );
		$prods_raw = is_wp_error( $cats_raw ) ? $cats_raw : $this->api_request( 'products?limit=100&sortfield=t.ref&sortorder=ASC', 'GET', null, 3 );

		if ( is_wp_error( $prods_raw ) || ! is_array( $prods_raw ) ) {
			$err_msg = is_wp_error( $prods_raw ) ? $prods_raw->get_error_message() : 'Unable to load products.';
			set_transient( self::TRANSIENT_OFFLINE, $err_msg, 60 );
			$this->catalog_cache = array(
				'source'     => 'offline',
				'error'      => $err_msg,
				'currency'   => $settings['currency'],
				'categories' => array(),
				'products'   => array(),
			);
			return $this->catalog_cache;
		}

		$categories = array();
		if ( ! is_wp_error( $cats_raw ) && is_array( $cats_raw ) ) {
			foreach ( $cats_raw as $cat ) {
				if ( empty( $cat['id'] ) || empty( $cat['label'] ) ) {
					continue;
				}
				$categories[] = array(
					'id'    => (string) $cat['id'],
					'label' => sanitize_text_field( $cat['label'] ),
				);
			}
		}

		$products = array();
		foreach ( $prods_raw as $item ) {
			if ( isset( $item['status'] ) && '0' === (string) $item['status'] ) {
				continue;
			}
			$price = isset( $item['price_ttc'] ) && (float) $item['price_ttc'] > 0
				? (float) $item['price_ttc']
				: (float) ( $item['price'] ?? 0 );

			$cat_label = 'Collection';
			if ( ! empty( $item['array_options']['options_category'] ) ) {
				$cat_label = sanitize_text_field( $item['array_options']['options_category'] );
			}

			$prod_id      = (int) ( $item['id'] ?? 0 );
			$products[]   = array(
				'id'          => $prod_id,
				'ref'         => sanitize_text_field( $item['ref'] ?? '' ),
				'label'       => sanitize_text_field( $item['label'] ?? 'Unnamed Item' ),
				'description' => wp_strip_all_tags( $item['description'] ?? '' ),
				'price'       => round( $price, 2 ),
				'stock'       => isset( $item['stock_reel'] ) ? (float) $item['stock_reel'] : 0,
				'category'    => $cat_label,
				'image'       => $this->get_product_image_url( $prod_id ),
			);
		}

		if ( $ttl > 0 ) {
			set_transient( self::TRANSIENT_PRODS, $products, $ttl );
			set_transient( self::TRANSIENT_CATS, $categories, $ttl );
		}

		$this->catalog_cache = array(
			'source'     => 'dolibarr',
			'currency'   => $settings['currency'],
			'categories' => $categories,
			'products'   => $products,
		);
		return $this->catalog_cache;
	}

	/**
	 * Fetch active Dolibarr users for the storefront contact section.
	 */
	public function get_users() {
		if ( null !== $this->users_cache ) {
			return $this->users_cache;
		}

		$settings = $this->get_settings();
		$ttl      = (int) $settings['cache_ttl'];

		$cached_users = $ttl > 0 ? get_transient( self::TRANSIENT_USERS ) : false;
		if ( is_array( $cached_users ) ) {
			$this->users_cache = $cached_users;
			return $this->users_cache;
		}

		$raw = $this->api_request( 'users?limit=50', 'GET', null, 4 );
		if ( is_wp_error( $raw ) || ! is_array( $raw ) ) {
			$this->users_cache = array();
			return $this->users_cache;
		}

		$users = array();
		foreach ( $raw as $u ) {
			$status = (string) ( $u['status'] ?? $u['statut'] ?? '1' );
			if ( '1' !== $status ) {
				continue;
			}
			$full_name = trim( ( $u['firstname'] ?? '' ) . ' ' . ( $u['lastname'] ?? '' ) );
			$login     = sanitize_text_field( $u['login'] ?? '' );
			$phone     = sanitize_text_field( ! empty( $u['office_phone'] ) ? $u['office_phone'] : ( $u['user_mobile'] ?? '' ) );

			$users[] = array(
				'id'    => (int) ( $u['id'] ?? 0 ),
				'login' => $login,
				'name'  => sanitize_text_field( '' !== $full_name ? $full_name : $login ),
				'job'   => sanitize_text_field( $u['job'] ?? '' ),
				'email' => sanitize_email( $u['email'] ?? '' ),
				'phone' => $phone,
			);
		}

		if ( $ttl > 0 ) {
			set_transient( self::TRANSIENT_USERS, $users, $ttl );
		}

		$this->users_cache = $users;
		return $this->users_cache;
	}

	public function register_rest_routes() {
		register_rest_route(
			'pix0ra/v1',
			'/catalog',
			array(
				'methods'             => 'GET',
				'callback'            => function ( WP_REST_Request $request ) {
					if ( $request->get_param( 'refresh' ) ) {
						delete_transient( self::TRANSIENT_PRODS );
						delete_transient( self::TRANSIENT_CATS );
						delete_transient( self::TRANSIENT_USERS );
						delete_transient( self::TRANSIENT_OFFLINE );
					}
					return rest_ensure_response( $this->get_catalog() );
				},
				'permission_callback' => '__return_true',
			)
		);

		register_rest_route(
			'pix0ra/v1',
			'/order',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'handle_order_submission' ),
				'permission_callback' => '__return_true',
			)
		);

		register_rest_route(
			'pix0ra/v1',
			'/product-image',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'serve_product_image' ),
				'permission_callback' => '__return_true',
			)
		);

		register_rest_route(
			'pix0ra/v1',
			'/sync',
			array(
				'methods'             => 'POST',
				'callback'            => function () {
					return rest_ensure_response( $this->sync_products_to_woocommerce() );
				},
				'permission_callback' => function () {
					return current_user_can( 'manage_options' );
				},
			)
		);
	}

	/**
	 * Find the first image attachment relative path for a Dolibarr product.
	 */
	private function get_product_first_image_file( $prod_id ) {
		if ( $prod_id <= 0 ) {
			return '';
		}
		$docs = $this->api_request( 'documents?modulepart=product&id=' . $prod_id, 'GET', null, 3 );
		if ( is_wp_error( $docs ) || ! is_array( $docs ) ) {
			return '';
		}
		if ( isset( $docs['relativename'] ) || isset( $docs['name'] ) ) {
			$docs = array( $docs );
		}
		foreach ( $docs as $doc ) {
			if ( ! is_array( $doc ) ) {
				continue;
			}
			$ctype  = (string) ( $doc['content-type'] ?? '' );
			$fname  = (string) ( $doc['relativename'] ?? $doc['name'] ?? '' );
			$is_img = ( 0 === strpos( $ctype, 'image/' ) ) || preg_match( '/\.(png|jpe?g|webp|gif)$/i', $fname );
			if ( $is_img && '' !== $fname ) {
				$subdir = trim( (string) ( $doc['level1name'] ?? '' ), '/' );
				return '' !== $subdir ? $subdir . '/' . $fname : $fname;
			}
		}
		return '';
	}

	/**
	 * Resolve the first image attachment URL for a Dolibarr product.
	 */
	private function get_product_image_url( $prod_id ) {
		$orig = $this->get_product_first_image_file( $prod_id );
		if ( '' === $orig ) {
			return '';
		}
		return rest_url( 'pix0ra/v1/product-image' ) . '?file=' . rawurlencode( $orig );
	}

	/**
	 * Proxy a Dolibarr product image without exposing the API key.
	 */
	public function serve_product_image( WP_REST_Request $request ) {
		$file = (string) $request->get_param( 'file' );
		if ( '' === $file || false !== strpos( $file, '..' ) ) {
			return new WP_Error( 'invalid_file', 'Invalid file parameter.', array( 'status' => 400 ) );
		}
		$dl = $this->api_request( 'documents/download?modulepart=product&original_file=' . rawurlencode( $file ), 'GET', null, 5 );
		if ( is_wp_error( $dl ) || empty( $dl['content'] ) ) {
			return new WP_Error( 'not_found', 'Image not found in Dolibarr.', array( 'status' => 404 ) );
		}
		$bytes = base64_decode( $dl['content'] );
		if ( false === $bytes ) {
			return new WP_Error( 'decode_error', 'Unable to decode image.', array( 'status' => 500 ) );
		}
		$mime = ! empty( $dl['content-type'] ) ? $dl['content-type'] : 'image/png';
		header( 'Content-Type: ' . $mime );
		header( 'Cache-Control: public, max-age=3600' );
		header( 'Content-Length: ' . strlen( $bytes ) );
		echo $bytes;
		exit;
	}

	/**
	 * Synchronize active Dolibarr products, categories, stock, and images into WooCommerce.
	 */
	public function sync_products_to_woocommerce() {
		if ( ! class_exists( 'WooCommerce' ) || ! class_exists( 'WC_Product_Simple' ) ) {
			return array(
				'ok'      => false,
				'message' => 'WooCommerce is not active.',
			);
		}

		$prods_raw = $this->api_request( 'products?limit=100&sortfield=t.ref&sortorder=ASC', 'GET', null, 8 );
		if ( is_wp_error( $prods_raw ) || ! is_array( $prods_raw ) ) {
			return array(
				'ok'      => false,
				'message' => is_wp_error( $prods_raw ) ? $prods_raw->get_error_message() : 'Unable to fetch Dolibarr products.',
			);
		}

		$created = 0;
		$updated = 0;
		$errors  = 0;

		foreach ( $prods_raw as $item ) {
			if ( isset( $item['status'] ) && '0' === (string) $item['status'] ) {
				continue;
			}
			$doli_id = (int) ( $item['id'] ?? 0 );
			if ( $doli_id <= 0 ) {
				continue;
			}

			$ref         = sanitize_text_field( $item['ref'] ?? '' );
			$label       = sanitize_text_field( $item['label'] ?? 'Unnamed Item' );
			$description = wp_kses_post( $item['description'] ?? '' );
			$price       = isset( $item['price_ttc'] ) && (float) $item['price_ttc'] > 0
				? (float) $item['price_ttc']
				: (float) ( $item['price'] ?? 0 );
			$stock       = isset( $item['stock_reel'] ) ? (int) round( (float) $item['stock_reel'] ) : 0;

			$existing_id = $this->find_wc_product_id( $doli_id, $ref );
			if ( $existing_id > 0 ) {
				$wc_product = wc_get_product( $existing_id );
				if ( ! $wc_product ) {
					$wc_product = new WC_Product_Simple();
					$created++;
				} else {
					$updated++;
				}
			} else {
				$wc_product = new WC_Product_Simple();
				$created++;
			}

			$wc_product->set_name( $label );
			$wc_product->set_status( 'publish' );
			$wc_product->set_description( $description );
			$wc_product->set_regular_price( (string) round( $price, 2 ) );
			if ( '' !== $ref ) {
				$wc_product->set_sku( $ref );
			}
			$wc_product->set_manage_stock( true );
			$wc_product->set_stock_quantity( $stock );
			$wc_product->set_stock_status( $stock > 0 ? 'instock' : 'outofstock' );
			$wc_product->update_meta_data( '_dolibarr_product_id', $doli_id );

			// Sync Dolibarr product categories into WooCommerce product_cat.
			$doli_cats = $this->api_request( 'products/' . $doli_id . '/categories', 'GET', null, 4 );
			if ( ! is_wp_error( $doli_cats ) && is_array( $doli_cats ) && ! empty( $doli_cats ) ) {
				$term_ids = array();
				foreach ( $doli_cats as $dcat ) {
					$cat_name = sanitize_text_field( $dcat['label'] ?? '' );
					if ( '' === $cat_name ) {
						continue;
					}
					$term = term_exists( $cat_name, 'product_cat' );
					if ( ! $term ) {
						$term = wp_insert_term( $cat_name, 'product_cat' );
					}
					if ( ! is_wp_error( $term ) && isset( $term['term_id'] ) ) {
						$term_ids[] = (int) $term['term_id'];
					}
				}
				if ( ! empty( $term_ids ) ) {
					$wc_product->set_category_ids( $term_ids );
				}
			}

			$wc_id = $wc_product->save();
			if ( ! $wc_id ) {
				$errors++;
				continue;
			}

			// Sync first Dolibarr image into WordPress Media Library & WooCommerce product thumbnail.
			$img_file = $this->get_product_first_image_file( $doli_id );
			if ( '' !== $img_file ) {
				$this->attach_dolibarr_image_to_wc_product( $wc_id, $img_file );
			}
		}

		delete_transient( self::TRANSIENT_PRODS );
		delete_transient( self::TRANSIENT_CATS );
		update_option(
			self::LAST_SYNC_OPTION,
			array(
				'time'    => current_time( 'mysql' ),
				'created' => $created,
				'updated' => $updated,
				'errors'  => $errors,
			)
		);

		return array(
			'ok'      => true,
			'created' => $created,
			'updated' => $updated,
			'errors'  => $errors,
			'message' => sprintf( 'Synced %d created, %d updated (%d errors).', $created, $updated, $errors ),
		);
	}

	/**
	 * Locate an existing WooCommerce product by Dolibarr ID or SKU.
	 */
	private function find_wc_product_id( $doli_id, $sku = '' ) {
		$found = get_posts(
			array(
				'post_type'      => 'product',
				'post_status'    => array( 'publish', 'draft', 'pending', 'private' ),
				'meta_key'       => '_dolibarr_product_id',
				'meta_value'     => (string) $doli_id,
				'fields'         => 'ids',
				'posts_per_page' => 1,
			)
		);
		if ( ! empty( $found ) ) {
			return (int) $found[0];
		}
		if ( '' !== $sku && function_exists( 'wc_get_product_id_by_sku' ) ) {
			return (int) wc_get_product_id_by_sku( $sku );
		}
		return 0;
	}

	/**
	 * Download a Dolibarr product image into the WP Media Library and set it as the WC product thumbnail.
	 */
	private function attach_dolibarr_image_to_wc_product( $wc_id, $img_file ) {
		$prev_file = get_post_meta( $wc_id, '_dolibarr_image_file', true );
		$thumb_id  = (int) get_post_thumbnail_id( $wc_id );
		if ( $prev_file === $img_file && $thumb_id > 0 ) {
			return $thumb_id;
		}

		$dl = $this->api_request( 'documents/download?modulepart=product&original_file=' . rawurlencode( $img_file ), 'GET', null, 8 );
		if ( is_wp_error( $dl ) || empty( $dl['content'] ) ) {
			return 0;
		}
		$bytes = base64_decode( $dl['content'] );
		if ( false === $bytes ) {
			return 0;
		}

		$filename = basename( $img_file );
		$upload   = wp_upload_bits( $filename, null, $bytes );
		if ( ! empty( $upload['error'] ) ) {
			return 0;
		}

		$wp_filetype = wp_check_filetype( $upload['file'], null );
		$attachment  = array(
			'post_mime_type' => $wp_filetype['type'] ?: 'image/png',
			'post_title'     => sanitize_file_name( pathinfo( $filename, PATHINFO_FILENAME ) ),
			'post_content'   => '',
			'post_status'    => 'inherit',
		);
		$attach_id = wp_insert_attachment( $attachment, $upload['file'], $wc_id );
		if ( is_wp_error( $attach_id ) || ! $attach_id ) {
			return 0;
		}

		require_once ABSPATH . 'wp-admin/includes/image.php';
		$attach_data = wp_generate_attachment_metadata( $attach_id, $upload['file'] );
		wp_update_attachment_metadata( $attach_id, $attach_data );
		set_post_thumbnail( $wc_id, $attach_id );
		update_post_meta( $wc_id, '_dolibarr_image_file', $img_file );
		return (int) $attach_id;
	}

	/**
	 * Find an existing Dolibarr client (thirdparty) by email or phone, or create a new one.
	 */
	public function find_or_create_dolibarr_client( $data ) {
		$name    = sanitize_text_field( $data['name'] ?? '' );
		$email   = sanitize_email( $data['email'] ?? '' );
		$phone   = sanitize_text_field( $data['phone'] ?? '' );
		$address = sanitize_text_field( $data['address'] ?? '' );
		$city    = sanitize_text_field( $data['city'] ?? '' );
		$zip     = sanitize_text_field( $data['postcode'] ?? '' );

		if ( '' === $name ) {
			$name = '' !== $email ? $email : $phone;
		}
		if ( '' === $name ) {
			return new WP_Error( 'missing_client', 'Client name is required.' );
		}

		$norm_phone = preg_replace( '/\D+/', '', $phone );
		$existing   = $this->api_request( 'thirdparties?limit=100&mode=1', 'GET', null, 5 );
		if ( ! is_wp_error( $existing ) && is_array( $existing ) ) {
			foreach ( $existing as $tp ) {
				$tp_email = strtolower( trim( (string) ( $tp['email'] ?? '' ) ) );
				$tp_phone = preg_replace( '/\D+/', '', (string) ( $tp['phone'] ?? '' ) );
				$tp_name  = strtolower( trim( (string) ( $tp['name'] ?? '' ) ) );

				if ( '' !== $email && strtolower( $email ) === $tp_email ) {
					return (int) $tp['id'];
				}
				if ( '' !== $norm_phone && strlen( $norm_phone ) >= 6 && $norm_phone === $tp_phone ) {
					return (int) $tp['id'];
				}
				if ( strtolower( $name ) === $tp_name && '' === $email && '' === $norm_phone ) {
					return (int) $tp['id'];
				}
			}
		}

		$payload = array(
			'name'         => $name,
			'client'       => 1,
			'email'        => $email,
			'phone'        => $phone,
			'address'      => $address,
			'town'         => $city,
			'zip'          => $zip,
			'country_code' => sanitize_text_field( $data['country'] ?? 'TN' ),
			'note_private' => 'Synced from Pix0ra / WooCommerce',
		);

		$socid = $this->api_request( 'thirdparties', 'POST', $payload, 5 );
		if ( is_wp_error( $socid ) || ! is_numeric( $socid ) ) {
			return is_wp_error( $socid ) ? $socid : new WP_Error( 'dolibarr_client_error', 'Unable to create Dolibarr client.' );
		}
		return (int) $socid;
	}

	/**
	 * Sync a WordPress / WooCommerce customer profile to Dolibarr.
	 */
	public function sync_wp_customer_to_dolibarr( $user_id ) {
		$user = get_userdata( $user_id );
		if ( ! $user ) {
			return 0;
		}
		$first = get_user_meta( $user_id, 'billing_first_name', true ) ?: $user->first_name;
		$last  = get_user_meta( $user_id, 'billing_last_name', true ) ?: $user->last_name;
		$name  = trim( $first . ' ' . $last ) ?: $user->display_name;

		$socid = $this->find_or_create_dolibarr_client(
			array(
				'name'     => $name,
				'email'    => get_user_meta( $user_id, 'billing_email', true ) ?: $user->user_email,
				'phone'    => get_user_meta( $user_id, 'billing_phone', true ),
				'address'  => get_user_meta( $user_id, 'billing_address_1', true ),
				'city'     => get_user_meta( $user_id, 'billing_city', true ),
				'postcode' => get_user_meta( $user_id, 'billing_postcode', true ),
				'country'  => get_user_meta( $user_id, 'billing_country', true ) ?: 'TN',
			)
		);

		if ( ! is_wp_error( $socid ) && $socid > 0 ) {
			update_user_meta( $user_id, '_dolibarr_socid', (int) $socid );
			return (int) $socid;
		}
		return 0;
	}

	/**
	 * Sync a WooCommerce order (and its client) to Dolibarr, avoiding duplicates.
	 */
	public function sync_wc_order_to_dolibarr( $order_id ) {
		if ( ! function_exists( 'wc_get_order' ) ) {
			return new WP_Error( 'no_wc', 'WooCommerce is not active.' );
		}

		$order = wc_get_order( $order_id );
		if ( ! $order ) {
			return new WP_Error( 'invalid_order', 'WooCommerce order not found.' );
		}

		$existing_doli_id = (int) $order->get_meta( '_dolibarr_order_id' );
		if ( $existing_doli_id > 0 ) {
			return $existing_doli_id;
		}

		$billing_name = trim( $order->get_billing_first_name() . ' ' . $order->get_billing_last_name() );
		$socid        = $this->find_or_create_dolibarr_client(
			array(
				'name'     => $billing_name ?: $order->get_billing_email(),
				'email'    => $order->get_billing_email(),
				'phone'    => $order->get_billing_phone(),
				'address'  => $order->get_billing_address_1(),
				'city'     => $order->get_billing_city(),
				'postcode' => $order->get_billing_postcode(),
				'country'  => $order->get_billing_country() ?: 'TN',
			)
		);

		if ( is_wp_error( $socid ) ) {
			return $socid;
		}

		$lines = array();
		foreach ( $order->get_items() as $item ) {
			$wc_prod    = $item->get_product();
			$doli_pid   = $wc_prod ? (int) $wc_prod->get_meta( '_dolibarr_product_id' ) : 0;
			$qty        = max( 1, (int) $item->get_quantity() );
			$unit_price = $qty > 0 ? ( (float) $item->get_total() / $qty ) : 0;
			$size       = $item->get_meta( 'Size' );

			$line = array(
				'qty'      => $qty,
				'subprice' => round( $unit_price, 2 ),
				'desc'     => $item->get_name() . ( $size ? ' — Size: ' . $size : '' ),
			);
			if ( $doli_pid > 0 ) {
				$line['fk_product'] = $doli_pid;
			}
			$lines[] = $line;
		}

		if ( empty( $lines ) ) {
			return new WP_Error( 'empty_order', 'WooCommerce order has no items.' );
		}

		$doli_order_id = $this->api_request(
			'orders',
			'POST',
			array(
				'socid'       => (int) $socid,
				'ref_ext'     => 'WC-' . $order->get_id(),
				'date'        => time(),
				'note_public' => sprintf(
					"WooCommerce Order #%d\nCustomer: %s\nPhone: %s\nEmail: %s\nNotes: %s",
					$order->get_id(),
					$billing_name,
					$order->get_billing_phone(),
					$order->get_billing_email(),
					$order->get_customer_note()
				),
				'lines'       => $lines,
			),
			6
		);

		if ( is_wp_error( $doli_order_id ) || ! is_numeric( $doli_order_id ) ) {
			return is_wp_error( $doli_order_id ) ? $doli_order_id : new WP_Error( 'dolibarr_order_err', 'Failed to create Dolibarr order.' );
		}

		$order->update_meta_data( '_dolibarr_socid', (int) $socid );
		$order->update_meta_data( '_dolibarr_order_id', (int) $doli_order_id );
		$order->add_order_note( sprintf( 'Synced to Dolibarr: Client #%d, Order #%d.', (int) $socid, (int) $doli_order_id ) );
		$order->save();

		if ( $order->get_customer_id() > 0 ) {
			update_user_meta( $order->get_customer_id(), '_dolibarr_socid', (int) $socid );
		}

		return (int) $doli_order_id;
	}

	public function handle_order_submission( WP_REST_Request $request ) {
		$params = $request->get_json_params();
		if ( ! is_array( $params ) ) {
			$params = $request->get_body_params();
		}

		$name    = sanitize_text_field( $params['name'] ?? '' );
		$contact = sanitize_text_field( $params['contact'] ?? '' );
		$ref     = sanitize_text_field( $params['product_ref'] ?? '' );
		$label   = sanitize_text_field( $params['product_label'] ?? '' );
		$prod_id = absint( $params['product_id'] ?? 0 );
		$qty     = max( 1, absint( $params['qty'] ?? 1 ) );
		$size    = sanitize_text_field( $params['size'] ?? 'L' );
		$notes   = sanitize_textarea_field( $params['notes'] ?? '' );

		if ( empty( $name ) || empty( $contact ) ) {
			return new WP_REST_Response( array( 'ok' => false, 'message' => 'Please enter your name and phone/email.' ), 400 );
		}

		$is_email = is_email( $contact );
		$email    = $is_email ? sanitize_email( $contact ) : '';
		$phone    = $is_email ? '' : $contact;

		// 1. If WooCommerce is active, create a real WooCommerce Order and sync Client + Order to Dolibarr.
		if ( function_exists( 'wc_create_order' ) ) {
			$wc_prod_id = $this->find_wc_product_id( $prod_id, $ref );
			if ( $wc_prod_id <= 0 && $prod_id > 0 ) {
				$this->sync_products_to_woocommerce();
				$wc_prod_id = $this->find_wc_product_id( $prod_id, $ref );
			}

			$wc_order = wc_create_order();
			if ( ! is_wp_error( $wc_order ) ) {
				if ( $wc_prod_id > 0 && ( $wc_prod = wc_get_product( $wc_prod_id ) ) ) {
					$item_id = $wc_order->add_product( $wc_prod, $qty );
					if ( $item_id ) {
						wc_add_order_item_meta( $item_id, 'Size', $size );
					}
				} else {
					$item = new WC_Order_Item_Product();
					$item->set_name( $label ?: 'Pix0ra Item' );
					$item->set_quantity( $qty );
					$item->add_meta_data( 'Size', $size );
					$wc_order->add_item( $item );
				}

				$wc_order->set_billing_first_name( $name );
				if ( '' !== $email ) {
					$wc_order->set_billing_email( $email );
				}
				if ( '' !== $phone ) {
					$wc_order->set_billing_phone( $phone );
				}
				$wc_order->set_billing_country( 'TN' );
				if ( '' !== $notes ) {
					$wc_order->set_customer_note( $notes );
				}
				$wc_order->calculate_totals();
				$wc_order->set_status( 'processing', 'Created from Pix0ra storefront.' );
				$wc_order->save();

				$doli_res = $this->sync_wc_order_to_dolibarr( $wc_order->get_id() );
				if ( ! is_wp_error( $doli_res ) ) {
					return rest_ensure_response(
						array(
							'ok'                => true,
							'mode'              => 'woocommerce_dolibarr',
							'wc_order_id'       => $wc_order->get_id(),
							'dolibarr_order_id' => (int) $doli_res,
							'message'           => sprintf(
								'Commande WooCommerce #%d enregistrée et synchronisée avec Dolibarr (#%d) !',
								$wc_order->get_id(),
								(int) $doli_res
							),
						)
					);
				}

				return rest_ensure_response(
					array(
						'ok'          => true,
						'mode'        => 'woocommerce_only',
						'wc_order_id' => $wc_order->get_id(),
						'message'     => sprintf( 'Commande WooCommerce #%d enregistrée (en attente de synchro Dolibarr).', $wc_order->get_id() ),
					)
				);
			}
		}

		// 2. Fallback if WooCommerce is inactive: sync client + order directly to Dolibarr.
		$note_text = sprintf(
			"Pix0ra Storefront Inquiry\nCustomer: %s\nContact: %s\nItem: %s (%s)\nSize: %s | Qty: %d\nNotes: %s",
			$name,
			$contact,
			$label,
			$ref,
			$size,
			$qty,
			$notes
		);

		$socid = $this->find_or_create_dolibarr_client(
			array(
				'name'  => $name,
				'email' => $email,
				'phone' => $phone,
			)
		);

		if ( ! is_wp_error( $socid ) && is_numeric( $socid ) && $prod_id > 0 ) {
			$order_id = $this->api_request(
				'orders',
				'POST',
				array(
					'socid'       => (int) $socid,
					'date'        => time(),
					'note_public' => $note_text,
					'lines'       => array(
						array(
							'fk_product' => $prod_id,
							'qty'        => $qty,
							'desc'       => 'Size: ' . $size . ( $notes ? ' — ' . $notes : '' ),
						),
					),
				),
				5
			);

			if ( ! is_wp_error( $order_id ) ) {
				return rest_ensure_response(
					array(
						'ok'      => true,
						'mode'    => 'dolibarr',
						'message' => 'Order #' . intval( $order_id ) . ' sent to Dolibarr! We will confirm with you shortly.',
					)
				);
			}
		}

		// Save locally if Dolibarr is unreachable so no customer inquiry is lost.
		$inquiries   = get_option( self::INQUIRIES_OPTION, array() );
		$inquiries[] = array(
			'time'    => current_time( 'mysql' ),
			'name'    => $name,
			'contact' => $contact,
			'item'    => $label . ' (' . $ref . ')',
			'size'    => $size,
			'qty'     => $qty,
			'notes'   => $notes,
		);
		update_option( self::INQUIRIES_OPTION, array_slice( $inquiries, -50 ) );

		return rest_ensure_response(
			array(
				'ok'      => true,
				'mode'    => 'queued',
				'message' => 'Thank you, ' . $name . '! Your Pix0ra order request has been saved and our team will reach out shortly.',
			)
		);
	}

	public function render_catalog_shortcode() {
		ob_start();
		$catalog = $this->get_catalog();
		?>
		<div class="px-catalog-embed" data-source="<?php echo esc_attr( $catalog['source'] ); ?>">
			<p>Loaded <?php echo count( $catalog['products'] ); ?> items from <?php echo esc_html( $catalog['source'] ); ?>.</p>
		</div>
		<?php
		return ob_get_clean();
	}

	public function render_settings_page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$test_result = '';
		if ( isset( $_POST['pix0ra_clear_cache'] ) && check_admin_referer( 'pix0ra_doli_actions' ) ) {
			delete_transient( self::TRANSIENT_PRODS );
			delete_transient( self::TRANSIENT_CATS );
			delete_transient( self::TRANSIENT_USERS );
			delete_transient( self::TRANSIENT_OFFLINE );
			$test_result = '<div class="notice notice-success"><p>Product cache cleared.</p></div>';
		}

		if ( isset( $_POST['pix0ra_test_conn'] ) && check_admin_referer( 'pix0ra_doli_actions' ) ) {
			delete_transient( self::TRANSIENT_OFFLINE );
			$res = $this->api_request( 'status', 'GET', null, 5 );
			if ( is_wp_error( $res ) ) {
				$test_result = '<div class="notice notice-error"><p>Connection failed: ' . esc_html( $res->get_error_message() ) . '</p></div>';
			} else {
				$test_result = '<div class="notice notice-success"><p>Connected to Dolibarr API successfully!</p></div>';
			}
		}

		if ( isset( $_POST['pix0ra_sync_wc_products'] ) && check_admin_referer( 'pix0ra_doli_actions' ) ) {
			$sync_res = $this->sync_products_to_woocommerce();
			$cls      = ! empty( $sync_res['ok'] ) ? 'notice-success' : 'notice-error';
			$test_result = '<div class="notice ' . $cls . '"><p>' . esc_html( $sync_res['message'] ) . '</p></div>';
		}

		if ( isset( $_POST['pix0ra_sync_wc_orders'] ) && check_admin_referer( 'pix0ra_doli_actions' ) ) {
			if ( ! function_exists( 'wc_get_orders' ) ) {
				$test_result = '<div class="notice notice-error"><p>WooCommerce is not active.</p></div>';
			} else {
				$wc_orders = wc_get_orders( array( 'limit' => 25, 'orderby' => 'date', 'order' => 'DESC' ) );
				$synced    = 0;
				$failed    = 0;
				foreach ( $wc_orders as $wc_order ) {
					if ( (int) $wc_order->get_meta( '_dolibarr_order_id' ) > 0 ) {
						continue;
					}
					$res = $this->sync_wc_order_to_dolibarr( $wc_order->get_id() );
					if ( is_wp_error( $res ) ) {
						$failed++;
					} else {
						$synced++;
					}
				}
				$test_result = sprintf(
					'<div class="notice notice-success"><p>Orders sync: %d synced to Dolibarr, %d failed.</p></div>',
					$synced,
					$failed
				);
			}
		}

		$settings  = $this->get_settings();
		$inquiries = get_option( self::INQUIRIES_OPTION, array() );
		$last_sync = get_option( self::LAST_SYNC_OPTION, array() );
		$wc_active = class_exists( 'WooCommerce' );
		?>
		<div class="wrap">
			<h1>Pix0ra — Dolibarr &amp; WooCommerce Sync</h1>
			<?php echo $test_result; ?>
			<p>
				<strong>WooCommerce :</strong> <?php echo $wc_active ? '<span style="color:#008a20;">Actif</span>' : '<span style="color:#d63638;">Inactif (activez WooCommerce dans Extensions)</span>'; ?>
				<?php if ( ! empty( $last_sync['time'] ) ) : ?>
					&nbsp;|&nbsp; <strong>Dernière synchro produits :</strong> <?php echo esc_html( $last_sync['time'] ); ?>
					(<?php echo (int) ( $last_sync['created'] ?? 0 ); ?> créés, <?php echo (int) ( $last_sync['updated'] ?? 0 ); ?> mis à jour)
				<?php endif; ?>
			</p>
			<form method="post" action="options.php">
				<?php settings_fields( 'pix0ra_dolibarr_group' ); ?>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><label for="px_base_url">Dolibarr Base URL</label></th>
						<td><input name="<?php echo esc_attr( self::OPTION_KEY ); ?>[base_url]" id="px_base_url" type="url" class="regular-text" value="<?php echo esc_attr( $settings['base_url'] ); ?>" placeholder="http://localhost:8080/dolibarr" /></td>
					</tr>
					<tr>
						<th scope="row"><label for="px_api_key">Dolibarr API Key (DOLAPIKEY)</label></th>
						<td><input name="<?php echo esc_attr( self::OPTION_KEY ); ?>[api_key]" id="px_api_key" type="text" class="regular-text" value="<?php echo esc_attr( $settings['api_key'] ); ?>" /></td>
					</tr>
					<tr>
						<th scope="row"><label for="px_currency">Currency Label</label></th>
						<td><input name="<?php echo esc_attr( self::OPTION_KEY ); ?>[currency]" id="px_currency" type="text" class="small-text" value="<?php echo esc_attr( $settings['currency'] ); ?>" /></td>
					</tr>
					<tr>
						<th scope="row"><label for="px_cache_ttl">Cache Duration (seconds)</label></th>
						<td><input name="<?php echo esc_attr( self::OPTION_KEY ); ?>[cache_ttl]" id="px_cache_ttl" type="number" class="small-text" value="<?php echo esc_attr( $settings['cache_ttl'] ); ?>" /></td>
					</tr>
				</table>
				<?php submit_button( 'Save Settings' ); ?>
			</form>

			<form method="post" style="display:flex;flex-wrap:wrap;gap:10px;margin-top:12px;">
				<?php wp_nonce_field( 'pix0ra_doli_actions' ); ?>
				<button type="submit" name="pix0ra_test_conn" class="button button-secondary">Test Dolibarr Connection</button>
				<button type="submit" name="pix0ra_clear_cache" class="button button-secondary">Clear Product Cache</button>
				<button type="submit" name="pix0ra_sync_wc_products" class="button button-primary">Sync Produits (Dolibarr → WooCommerce)</button>
				<button type="submit" name="pix0ra_sync_wc_orders" class="button button-secondary">Sync Commandes en attente (WooCommerce → Dolibarr)</button>
			</form>

			<?php if ( $wc_active && function_exists( 'wc_get_orders' ) ) :
				$recent_orders = wc_get_orders( array( 'limit' => 15, 'orderby' => 'date', 'order' => 'DESC' ) );
			?>
				<h2 style="margin-top:28px;">Commandes WooCommerce ↔ Dolibarr (<?php echo count( $recent_orders ); ?>)</h2>
				<?php if ( empty( $recent_orders ) ) : ?>
					<p>Aucune commande WooCommerce pour le moment.</p>
				<?php else : ?>
					<table class="widefat striped">
						<thead><tr><th>Commande WC</th><th>Client</th><th>Contact</th><th>Total</th><th>Statut WC</th><th>Client Dolibarr</th><th>Commande Dolibarr</th></tr></thead>
						<tbody>
							<?php foreach ( $recent_orders as $wc_o ) :
								$d_oid = (int) $wc_o->get_meta( '_dolibarr_order_id' );
								$d_cid = (int) $wc_o->get_meta( '_dolibarr_socid' );
							?>
								<tr>
									<td><a href="<?php echo esc_url( $wc_o->get_edit_order_url() ); ?>">#<?php echo (int) $wc_o->get_id(); ?></a></td>
									<td><?php echo esc_html( trim( $wc_o->get_billing_first_name() . ' ' . $wc_o->get_billing_last_name() ) ); ?></td>
									<td><?php echo esc_html( $wc_o->get_billing_phone() ?: $wc_o->get_billing_email() ); ?></td>
									<td><?php echo wp_kses_post( $wc_o->get_formatted_order_total() ); ?></td>
									<td><?php echo esc_html( wc_get_order_status_name( $wc_o->get_status() ) ); ?></td>
									<td><?php echo $d_cid > 0 ? '#' . $d_cid : '—'; ?></td>
									<td><?php echo $d_oid > 0 ? '<strong style="color:#008a20;">#' . $d_oid . ' (Sync)</strong>' : '<span style="color:#d63638;">Non sync</span>'; ?></td>
								</tr>
							<?php endforeach; ?>
						</tbody>
					</table>
				<?php endif; ?>
			<?php endif; ?>

			<h2 style="margin-top:28px;">Recent Queued Inquiries (<?php echo count( $inquiries ); ?>)</h2>
			<?php if ( empty( $inquiries ) ) : ?>
				<p>No queued inquiries.</p>
			<?php else : ?>
				<table class="widefat striped">
					<thead><tr><th>Time</th><th>Customer</th><th>Contact</th><th>Item</th><th>Size / Qty</th><th>Notes</th></tr></thead>
					<tbody>
						<?php foreach ( array_reverse( $inquiries ) as $inq ) : ?>
							<tr>
								<td><?php echo esc_html( $inq['time'] ); ?></td>
								<td><?php echo esc_html( $inq['name'] ); ?></td>
								<td><?php echo esc_html( $inq['contact'] ); ?></td>
								<td><?php echo esc_html( $inq['item'] ); ?></td>
								<td><?php echo esc_html( $inq['size'] . ' × ' . $inq['qty'] ); ?></td>
								<td><?php echo esc_html( $inq['notes'] ); ?></td>
							</tr>
						<?php endforeach; ?>
					</tbody>
				</table>
			<?php endif; ?>
		</div>
		<?php
	}
}

Pix0ra_Dolibarr::instance();
