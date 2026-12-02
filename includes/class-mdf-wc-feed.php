<?php
/**
 * Product Feed
 *
 * Exposes a Google Merchant-compatible RSS 2.0 product feed via a WP REST endpoint.
 *
 * Endpoint: GET /wp-json/mdfcforwc/v1/feed?token=<secureToken>
 *
 * Feed format:
 *   RSS 2.0 with Google Merchant Center (g:) namespace extensions.
 *   One <item> per WC product or variation with availability, price, image, etc.
 *   Paginated: ?per_page=200&page=1 (default: 200 items per page).
 *
 * Authentication:
 *   ?token=<secureToken>  — always required.
 *   Requests without a matching token get a 403, and a store with no configured
 *   token serves no feed at all (fail closed).
 *   No user auth required.
 *
 * @package MDFCFORWC_Connector
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class MDFCFORWC_Feed {

	private static ?self $instance = null;

	public static function get_instance(): self {
		if ( null === self::$instance ) {
			self::$instance = new self();
			self::$instance->init();
		}
		return self::$instance;
	}

	private function __construct() {}

	private function init() {
		add_action( 'rest_api_init', [ $this, 'register_routes' ] );
	}

	// ---------------------------------------------------------------------------
	// REST route registration
	// ---------------------------------------------------------------------------

	public function register_routes() {
		register_rest_route(
			'mdfcforwc/v1',
			'/feed',
			[
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => [ $this, 'serve_feed' ],
				'permission_callback' => '__return_true', // token-gated inside callback
				'args'                => [
					'token'    => [
						'required'          => false,
						'type'              => 'string',
						'sanitize_callback' => 'sanitize_text_field',
					],
					'per_page' => [
						'default'           => 200,
						'type'              => 'integer',
						'sanitize_callback' => 'absint',
					],
					'page'     => [
						'default'           => 1,
						'type'              => 'integer',
						'sanitize_callback' => 'absint',
					],
				],
			]
		);
	}

	// ---------------------------------------------------------------------------
	// Feed callback
	// ---------------------------------------------------------------------------

	public function serve_feed( WP_REST_Request $request ) {
		$token    = $request->get_param( 'token' );
		$per_page = min( 500, max( 1, $request->get_param( 'per_page' ) ) );
		$page     = max( 1, $request->get_param( 'page' ) );

		$stored_token = MDFCFORWC_Settings::get_secure_token();

		// Fail closed. Previously an empty stored token skipped the check entirely,
		// so a store with no token (or one accidentally cleared) served its whole
		// catalogue to anyone. An unconfigured store has nothing legitimate to serve
		// here anyway: the Hub only ever fetches this feed with a token.
		if ( '' === $stored_token ) {
			return new WP_Error( 'forbidden', 'Feed is not configured.', [ 'status' => 403 ] );
		}

		$provided_token = (string) $token;
		if ( '' === $provided_token ) {
			return new WP_Error( 'forbidden', 'Invalid token.', [ 'status' => 403 ] );
		}

		$token_a = hash( 'sha256', $provided_token );
		$token_b = hash( 'sha256', $stored_token );
		if ( ! hash_equals( $token_b, $token_a ) ) {
			return new WP_Error( 'forbidden', 'Invalid token.', [ 'status' => 403 ] );
		}

		// Query products
		$products = $this->get_feed_products( $per_page, $page );

		// Generate RSS XML
		$xml = $this->build_rss( $products );

		// Clear any output WordPress has buffered, then serve raw XML.
		// This is required because WP REST API sets Content-Type: application/json
		// before our callback runs; flushing all ob levels lets us override it.
		while ( ob_get_level() > 0 ) {
			ob_end_clean();
		}

		header( 'Content-Type: text/xml; charset=UTF-8' );
		header( 'Cache-Control: no-store' );
		echo $xml; // phpcs:ignore WordPress.Security.EscapeOutput
		exit;
	}

	// ---------------------------------------------------------------------------
	// Product query
	// ---------------------------------------------------------------------------

	private function get_feed_products( int $per_page, int $page ): array {
		$mode = MDFCFORWC_Settings::get_feed_filter_mode();

		if ( 'SERVERLIST' === $mode ) {
			$feed_ids = MDFCFORWC_Feed_Products::get_selected_product_ids();
			if ( empty( $feed_ids ) ) {
				return [];
			}
			$query_args = [
				'post_type'      => 'product',
				'post_status'    => 'publish',
				'posts_per_page' => -1,
				'post__in'       => $feed_ids,
				'no_found_rows'  => true,
				'fields'         => 'ids',
			];
		} else {
			// TAG mode: products with the 'marques-de-france' tag.
			// WC 10.7+ auto-injects a product_type tax_query via wc_get_products(), which
			// excludes any type not registered in wc_get_product_types() (e.g. composite
			// from WooCommerce Composite Products by SomewhereWarm). Using WP_Query
			// directly on post_type=product bypasses that restriction entirely.
			$query_args = [
				'post_type'      => 'product',
				'post_status'    => 'publish',
				'posts_per_page' => -1,
				'no_found_rows'  => true,
				'fields'         => 'ids',
				'tax_query'      => [
					[
						'taxonomy' => 'product_tag',
						'field'    => 'slug',
						'terms'    => 'marques-de-france',
					],
				],
			];
		}

		// Pages are cut from the whole ID list here rather than with SQL LIMIT/OFFSET.
		// Rows tied on the sort column (products bulk-imported in the same second, or
		// a sorting plugin rewriting ORDER BY) can come back in a different order at
		// each offset, so a product could land on two pages or on none. The list keeps
		// the selection order in SERVERLIST mode, newest product first otherwise.
		$product_ids = ( new WP_Query( $query_args ) )->posts;
		if ( 'SERVERLIST' === $mode ) {
			$product_ids = array_values( array_intersect( $feed_ids, $product_ids ) );
		} else {
			rsort( $product_ids, SORT_NUMERIC );
		}

		$items = [];

		foreach ( array_slice( $product_ids, ( $page - 1 ) * $per_page, $per_page ) as $post_id ) {
			$product = wc_get_product( $post_id );

			if ( ! $product ) {
				continue;
			}

			// Skip virtual products (checked via WC method, not meta query).
			if ( $product->is_virtual() ) {
				continue;
			}

			// Skip out-of-stock products (checked via WC method, not meta query).
			if ( ! $product->is_in_stock() ) {
				continue;
			}

			if ( $product->is_type( 'variable' ) ) {
				// Collect all in-stock purchasable variations first
				$valid_variations = self::available_variations( $product );

				// Determine cheapest variant price across the group
				$prices    = array_filter( array_map( fn( $v ) => (float) $v->get_price(), $valid_variations ) );
				$min_price = $prices ? min( $prices ) : null;

				foreach ( $valid_variations as $variation ) {
					$is_cheapest = $min_price !== null && (float) $variation->get_price() === $min_price;
					$items[]     = $this->normalise_variation( $variation, $product, $is_cheapest );
				}
			} else {
				$items[] = $this->normalise_product( $product );
			}
		}

		return $items;
	}

	// ---------------------------------------------------------------------------
	// What the feed sends
	// ---------------------------------------------------------------------------

	/**
	 * Why the feed leaves a product out, or '' when it sends it.
	 *
	 * Built from the very checks the feed runs: the published products of the query,
	 * then get_feed_products() (virtual, stock, variations in stock and purchasable),
	 * then build_rss() (price above 0). The plugin's feed screen shows « Not sent » with
	 * this reason, so any change to those checks must go through the helpers below.
	 *
	 * @param WC_Product $product    A product (not a variation).
	 * @param array|null $variations Out: for a variable product, the variations the feed sends.
	 * @return string '' (sent), 'not_published', 'virtual', 'out_of_stock', 'no_price' or 'no_variation'.
	 */
	public static function exclusion_reason( WC_Product $product, ?array &$variations = null ): string {
		$variations = [];

		if ( 'publish' !== $product->get_status() ) {
			return 'not_published';
		}

		if ( $product->is_virtual() ) {
			return 'virtual';
		}

		if ( ! $product->is_in_stock() ) {
			return 'out_of_stock';
		}

		if ( $product->is_type( 'variable' ) ) {
			$variations = array_values( array_filter(
				self::available_variations( $product ),
				function ( WC_Product $variation ) {
					return self::is_feed_price( (string) $variation->get_regular_price(), (string) $variation->get_price() );
				}
			) );

			return $variations ? '' : 'no_variation';
		}

		return self::is_feed_price( (string) $product->get_regular_price(), (string) $product->get_price() ) ? '' : 'no_price';
	}

	/**
	 * The variations get_feed_products() turns into feed items: in stock and purchasable.
	 *
	 * @param WC_Product $product A variable product.
	 * @return WC_Product_Variation[]
	 */
	private static function available_variations( WC_Product $product ): array {
		$variations = [];
		foreach ( $product->get_children() as $vid ) {
			$variation = wc_get_product( $vid );
			if ( $variation && $variation->is_in_stock() && $variation->is_purchasable() ) {
				$variations[] = $variation;
			}
		}

		return $variations;
	}

	/**
	 * build_rss() keeps an item only when this price is above 0: the regular price, else
	 * the current one.
	 *
	 * @param string $regular_price The item's regular price ('' when none).
	 * @param string $price         The item's current price.
	 * @return bool
	 */
	private static function is_feed_price( string $regular_price, string $price ): bool {
		$effective_price = '' !== $regular_price ? (float) $regular_price : (float) $price;

		return $effective_price > 0;
	}

	// ---------------------------------------------------------------------------
	// Normalisation helpers
	// ---------------------------------------------------------------------------

	private function normalise_product( WC_Product $product ): array {
		$image_id  = $product->get_image_id();
		$image_src = $image_id ? wp_get_attachment_image_src( $image_id, 'large' ) : false;
		$image_url = $image_src ? $image_src[0] : wc_placeholder_img_src();

		$category = '';
		$terms    = get_the_terms( $product->get_id(), 'product_cat' );
		if ( $terms && ! is_wp_error( $terms ) ) {
			$category = implode( ' > ', array_map( fn( $t ) => $t->name, $terms ) );
		}

		$gallery_ids       = $product->get_gallery_image_ids();
		$additional_images = array_values( array_filter( array_map( function( $id ) {
			$src = wp_get_attachment_image_src( $id, 'large' );
			return $src ? $src[0] : '';
		}, $gallery_ids ) ) );

		$tag_terms = get_the_terms( $product->get_id(), 'product_tag' );
		$tags      = ( $tag_terms && ! is_wp_error( $tag_terms ) ) ? array_map( fn( $t ) => $t->name, $tag_terms ) : [];

		$link  = get_permalink( $product->get_id() );
		$title = wp_strip_all_tags( $product->get_name() );
		$gtin  = (string) $product->get_meta( '_wc_gtin' );
		$mpn   = $product->get_sku();

		return [
			'id'                  => (string) $product->get_id(),
			'title'               => $title,
			'parent_title'        => $title,
			'parent_link'         => $link,
			'description'         => $this->sanitize_rich_html( $product->get_description() ?: $product->get_short_description() ),
			'short_description'   => $this->sanitize_rich_html( $product->get_short_description() ),
			'link'                => $link,
			'image'               => $image_url,
			'parent_image'        => $image_url,
			'variant_image'       => '',
			'additional_images'   => $additional_images,
			'price'               => $product->get_price(),
			'regular_price'       => $product->get_regular_price(),
			// is_on_sale() honours the scheduled sale dates. get_sale_price() alone returns
			// the stored value even when the sale has expired or has not started yet
			// (WC >= 10.5 keeps _sale_price and the dates after a sale ends).
			'sale_price'          => $product->is_on_sale() ? $product->get_sale_price() : '',
			'currency'            => get_woocommerce_currency(),
			'sku'                 => $product->get_sku(),
			'availability'            => 'onbackorder' === $product->get_stock_status() ? 'preorder' : ( $product->is_in_stock() ? 'in stock' : 'out of stock' ),
			'availability_date'       => 'onbackorder' === $product->get_stock_status() && $product->get_date_created() ? $product->get_date_created()->date( DateTime::ATOM ) : '',
			'condition'               => 'new',
			'category'                => $category,
			'brand'                   => $this->get_product_brand( $product->get_id() ),
			'gtin'                    => $gtin,
			'mpn'                     => $mpn,
			'tags'                    => $tags,
			'color'                   => '',
			'size'                    => '',
			'gender'                  => $this->infer_gender_from_product( $product->get_id() ),
			'age_group'               => $this->infer_age_group_from_product( $product->get_id() ),
			'google_product_category' => $this->get_google_product_category( $category ),
			'shipping'                => $this->get_shipping_block(),
			'identifier_exists'       => ! empty( $gtin ) || ! empty( $mpn ),
			'has_variants'        => false,
			'is_cheapest_variant' => true,
			'woo_product_type'    => $product->get_type(),
			'mdf_product_type'    => in_array( $product->get_type(), [ 'variable', 'external' ], true ) ? $product->get_type() : 'external',
			'attributes'          => $this->get_product_attributes( $product ),
			'item_group_id'       => (string) $product->get_id(),
			'shipping_weight'     => $product->get_weight() ? ( $product->get_weight() . ' ' . get_option( 'woocommerce_weight_unit' ) ) : '',
			'shipping_length'     => $product->get_length() ? ( $product->get_length() . ' ' . get_option( 'woocommerce_dimension_unit' ) ) : '',
			'shipping_width'      => $product->get_width()  ? ( $product->get_width()  . ' ' . get_option( 'woocommerce_dimension_unit' ) ) : '',
			'shipping_height'     => $product->get_height() ? ( $product->get_height() . ' ' . get_option( 'woocommerce_dimension_unit' ) ) : '',
			'shipping_label'      => $product->get_shipping_class(),
			'add_to_cart_url'     => add_query_arg( 'add-to-cart', $product->get_id(), wc_get_cart_url() ),
		];
	}

	private function normalise_variation( WC_Product_Variation $variation, WC_Product $parent, bool $is_cheapest = false ): array {
		$parent_image_id  = $parent->get_image_id();
		$parent_image_src = $parent_image_id ? wp_get_attachment_image_src( $parent_image_id, 'large' ) : false;
		$parent_image_url = $parent_image_src ? $parent_image_src[0] : wc_placeholder_img_src();

		$variant_image_id  = $variation->get_image_id();
		$variant_image_src = $variant_image_id ? wp_get_attachment_image_src( $variant_image_id, 'large' ) : false;
		$variant_image_url = $variant_image_src ? $variant_image_src[0] : '';

		$image_url = $variant_image_url ?: $parent_image_url;

		// Additional images from parent gallery (variation image is already the main image)
		$parent_gallery_ids = $parent->get_gallery_image_ids();
		$additional_images  = array_values( array_filter( array_map( function( $id ) {
			$src = wp_get_attachment_image_src( $id, 'large' );
			return $src ? $src[0] : '';
		}, $parent_gallery_ids ) ) );

		// Build human-readable title from parent title + variation attributes
		$attr_values = array_filter( array_values( $variation->get_variation_attributes() ) );
		$title       = wp_strip_all_tags( $parent->get_name() );
		if ( $attr_values ) {
			$title .= ' – ' . implode( ', ', $attr_values );
		}

		$category = '';
		$terms    = get_the_terms( $parent->get_id(), 'product_cat' );
		if ( $terms && ! is_wp_error( $terms ) ) {
			$category = implode( ' > ', array_map( fn( $t ) => $t->name, $terms ) );
		}

		$tag_terms = get_the_terms( $parent->get_id(), 'product_tag' );
		$tags      = ( $tag_terms && ! is_wp_error( $tag_terms ) ) ? array_map( fn( $t ) => $t->name, $tag_terms ) : [];

		// The variation's own page: WooCommerce adds its attributes to the parent URL
		// (?attribute_pa_size=m), which the product page reads to preselect the variation.
		// Google expects this for a variant's <g:link>; <parent_link> stays the product page.
		$parent_link = get_permalink( $parent->get_id() );
		$link        = $variation->get_permalink();
		$gtin        = (string) $variation->get_meta( '_wc_gtin' );
		$mpn         = $variation->get_sku() ?: $parent->get_sku();

		return [
			'id'                  => $parent->get_id() . '_' . $variation->get_id(),
			'title'               => $title,
			'parent_title'        => wp_strip_all_tags( $parent->get_name() ),
			'parent_link'         => $parent_link,
			'description'         => $this->sanitize_rich_html( $parent->get_description() ?: $parent->get_short_description() ),
			'short_description'   => $this->sanitize_rich_html( $parent->get_short_description() ),
			'link'                => $link,
			'image'               => $image_url,
			'parent_image'        => $parent_image_url,
			'variant_image'       => $variant_image_url,
			'additional_images'   => $additional_images,
			'price'               => $variation->get_price(),
			'regular_price'       => $variation->get_regular_price(),
			// See normalise_product(): only export the sale price while the sale is active.
			'sale_price'          => $variation->is_on_sale() ? $variation->get_sale_price() : '',
			'currency'            => get_woocommerce_currency(),
			'sku'                 => $variation->get_sku() ?: ( $parent->get_sku() . '-' . $variation->get_id() ),
			'availability'            => 'onbackorder' === $variation->get_stock_status() ? 'preorder' : ( $variation->is_in_stock() ? 'in stock' : 'out of stock' ),
			'availability_date'       => 'onbackorder' === $variation->get_stock_status() && $parent->get_date_created() ? $parent->get_date_created()->date( DateTime::ATOM ) : '',
			'condition'               => 'new',
			'category'                => $category,
			'brand'                   => $this->get_product_brand( $parent->get_id() ),
			'gtin'                    => $gtin,
			'mpn'                     => $mpn,
			'tags'                    => $tags,
			'color'                   => $this->get_variation_color( $variation ),
			'size'                    => $this->get_variation_size( $variation ),
			'gender'                  => $this->infer_gender_from_product( $parent->get_id() ),
			'age_group'               => $this->infer_age_group_from_product( $parent->get_id() ),
			'google_product_category' => $this->get_google_product_category( $category ),
			'shipping'                => $this->get_shipping_block(),
			'identifier_exists'       => ! empty( $gtin ) || ! empty( $mpn ),
			'has_variants'        => true,
			'is_cheapest_variant' => $is_cheapest,
			'woo_product_type'    => 'variable',
			'mdf_product_type'    => 'variable',
			'attributes'          => $this->get_variation_attributes_list( $variation ),
			'item_group_id'       => (string) $parent->get_id(),
			'shipping_weight'     => ( $variation->get_weight() ?: $parent->get_weight() ) ? ( ( $variation->get_weight() ?: $parent->get_weight() ) . ' ' . get_option( 'woocommerce_weight_unit' ) ) : '',
			'shipping_length'     => ( $variation->get_length() ?: $parent->get_length() ) ? ( ( $variation->get_length() ?: $parent->get_length() ) . ' ' . get_option( 'woocommerce_dimension_unit' ) ) : '',
			'shipping_width'      => ( $variation->get_width()  ?: $parent->get_width()  ) ? ( ( $variation->get_width()  ?: $parent->get_width()  ) . ' ' . get_option( 'woocommerce_dimension_unit' ) ) : '',
			'shipping_height'     => ( $variation->get_height() ?: $parent->get_height() ) ? ( ( $variation->get_height() ?: $parent->get_height() ) . ' ' . get_option( 'woocommerce_dimension_unit' ) ) : '',
			'shipping_label'      => $variation->get_shipping_class() ?: $parent->get_shipping_class(),
			'add_to_cart_url'     => add_query_arg( 'add-to-cart', $variation->get_id(), wc_get_cart_url() ),
		];
	}

	// ---------------------------------------------------------------------------
	// RSS 2.0 builder
	// ---------------------------------------------------------------------------

	private function build_rss( array $products ): string {
		$shop_name = get_bloginfo( 'name' );
		$shop_url  = esc_url( home_url() );

		// Filter out zero-price items before counting — Google rejects them
		$valid_products = array_values( array_filter( $products, function( $p ) {
			return self::is_feed_price( (string) $p['regular_price'], (string) $p['price'] );
		} ) );

		$total_variants = count( $valid_products );
		$total_products = count( array_unique( array_column( $valid_products, 'item_group_id' ) ) );

		$xml  = '<?xml version="1.0" encoding="UTF-8"?>' . "\n";
		$xml .= '<rss version="2.0" xmlns:g="http://base.google.com/ns/1.0">' . "\n";
		$xml .= '  <channel>' . "\n";
		$xml .= '    <title><![CDATA[Marques de France Product Feed – ' . $shop_name . ']]></title>' . "\n";
		$xml .= '    <link>' . $shop_url . '</link>' . "\n";
		$xml .= '    <description><![CDATA[Product feed for Marques de France guide]]></description>' . "\n";
		$xml .= '    <total_products>' . $total_products . '</total_products>' . "\n";
		$xml .= '    <total_variants>' . $total_variants . '</total_variants>' . "\n\n";

		foreach ( $valid_products as $p ) {
			$price         = $p['price'] !== '' ? wc_format_decimal( $p['price'], 2 ) . ' ' . $p['currency'] : '';
			$regular_price = $p['regular_price'] !== '' ? wc_format_decimal( $p['regular_price'], 2 ) . ' ' . $p['currency'] : $price;
			$sale_price    = $p['sale_price'] !== '' ? wc_format_decimal( $p['sale_price'], 2 ) . ' ' . $p['currency'] : '';

			$xml .= '    <item>' . "\n";
			$xml .= '      <g:id>'                  . esc_xml( $p['id'] )                                          . '</g:id>' . "\n";
			$xml .= '      <g:item_group_id>'       . esc_xml( $p['item_group_id'] )                              . '</g:item_group_id>' . "\n";
			$xml .= '      <g:title><![CDATA['            . $p['title']                                           . ']]></g:title>' . "\n";
			$xml .= '      <parent_title><![CDATA['       . ( $p['parent_title'] ?? $p['title'] )                 . ']]></parent_title>' . "\n";
			$xml .= '      <parent_link>'                 . esc_url( $p['parent_link'] ?? $p['link'] )            . '</parent_link>' . "\n";
			$xml .= '      <g:description><![CDATA['      . $p['description']                                     . ']]></g:description>' . "\n";
			if ( $p['short_description'] ?? '' ) {
				$xml .= '      <short_description><![CDATA[' . $p['short_description']                               . ']]></short_description>' . "\n";
			}
			if ( $p['gtin'] ?? '' ) {
				$xml .= '      <g:gtin>'                  . esc_xml( $p['gtin'] )                                 . '</g:gtin>' . "\n";
			}
			if ( $p['mpn'] ?? '' ) {
				$xml .= '      <g:mpn>'                   . esc_xml( $p['mpn'] )                                  . '</g:mpn>' . "\n";
			}
			$xml .= '      <g:price>'                     . esc_xml( $regular_price )                             . '</g:price>' . "\n";
			if ( $sale_price ) {
				$xml .= '      <g:sale_price>'            . esc_xml( $sale_price )                                . '</g:sale_price>' . "\n";
			}
			$xml .= '      <g:link>'                      . esc_url( $p['link'] )                                 . '</g:link>' . "\n";
			$xml .= '      <g:image_link>'                . esc_url( $p['image'] )                                . '</g:image_link>' . "\n";
			foreach ( array_slice( $p['additional_images'] ?? [], 0, 10 ) as $extra_img ) {
				$xml .= '      <g:additional_image_link>' . esc_url( $extra_img )                                 . '</g:additional_image_link>' . "\n";
			}
			$xml .= '      <parent_image>'                . esc_url( $p['parent_image'] ?? '' )                  . '</parent_image>' . "\n";
			$xml .= '      <variant_image>'               . esc_url( $p['variant_image'] ?? '' )                 . '</variant_image>' . "\n";
			if ( $p['brand'] ?? '' ) {
				$xml .= '      <g:brand><![CDATA['        . $p['brand']                                           . ']]></g:brand>' . "\n";
			}
			if ( $p['category'] ?? '' ) {
				$xml .= '      <g:product_type><![CDATA[' . $p['category']                                        . ']]></g:product_type>' . "\n";
			}
			$xml .= '      <g:availability>'              . esc_xml( $p['availability'] )                         . '</g:availability>' . "\n";
			if ( $p['availability_date'] ?? '' ) {
				$xml .= '      <g:availability_date>'     . esc_xml( $p['availability_date'] )                    . '</g:availability_date>' . "\n";
			}
			if ( $p['color'] ?? '' ) {
				$xml .= '      <g:color>'                 . esc_xml( $p['color'] )                                . '</g:color>' . "\n";
			}
			if ( $p['size'] ?? '' ) {
				$xml .= '      <g:size>'                  . esc_xml( $p['size'] )                                 . '</g:size>' . "\n";
			}
			if ( ! empty( $p['tags'] ) ) {
				$xml .= '      <tags>'                    . esc_xml( implode( ', ', $p['tags'] ) )                . '</tags>' . "\n";
			}
			if ( ! empty( $p['shipping'] ) ) {
				$xml .= '      <g:shipping>' . "\n";
				$xml .= '        <g:country>' . esc_xml( $p['shipping']['country'] ) . '</g:country>' . "\n";
				if ( $p['shipping']['service'] ?? '' ) {
					$xml .= '        <g:service>' . esc_xml( $p['shipping']['service'] ) . '</g:service>' . "\n";
				}
				$xml .= '        <g:price>' . esc_xml( number_format( (float) $p['shipping']['price'], 2, '.', '' ) . ' ' . $p['shipping']['currency'] ) . '</g:price>' . "\n";
				$xml .= '      </g:shipping>' . "\n";
			}
			$xml .= '      <g:identifier_exists>'         . ( ( $p['identifier_exists'] ?? false ) ? 'yes' : 'no' ) . '</g:identifier_exists>' . "\n";
			$xml .= '      <is_cheapest_variant>'         . ( ( $p['is_cheapest_variant'] ?? false ) ? '1' : '0' ) . '</is_cheapest_variant>' . "\n";
			$xml .= '      <has_variants>'                . ( ( $p['has_variants'] ?? false ) ? '1' : '0' )       . '</has_variants>' . "\n";
			$xml .= '      <woo_product_type>'            . esc_xml( $p['woo_product_type'] ?? '' )               . '</woo_product_type>' . "\n";
			$xml .= '      <mdf_product_type>'            . esc_xml( $p['mdf_product_type'] ?? '' )               . '</mdf_product_type>' . "\n";
			$xml .= '      <g:condition>'                 . esc_xml( $p['condition'] )                            . '</g:condition>' . "\n";
			if ( $p['google_product_category'] ?? '' ) {
				$xml .= '      <g:google_product_category>' . esc_xml( $p['google_product_category'] )            . '</g:google_product_category>' . "\n";
			}
			if ( $p['gender'] ?? '' ) {
				$xml .= '      <g:gender>'                  . esc_xml( $p['gender'] )                             . '</g:gender>' . "\n";
			}
			if ( $p['age_group'] ?? '' ) {
				$xml .= '      <g:age_group>'               . esc_xml( $p['age_group'] )                          . '</g:age_group>' . "\n";
			}
			if ( $p['shipping_weight'] ?? '' ) {
				$xml .= '      <g:shipping_weight>'           . esc_xml( $p['shipping_weight'] )                    . '</g:shipping_weight>' . "\n";
			}
			if ( $p['shipping_length'] ?? '' ) {
				$xml .= '      <g:shipping_length>'           . esc_xml( $p['shipping_length'] )                    . '</g:shipping_length>' . "\n";
			}
			if ( $p['shipping_width'] ?? '' ) {
				$xml .= '      <g:shipping_width>'            . esc_xml( $p['shipping_width'] )                     . '</g:shipping_width>' . "\n";
			}
			if ( $p['shipping_height'] ?? '' ) {
				$xml .= '      <g:shipping_height>'           . esc_xml( $p['shipping_height'] )                    . '</g:shipping_height>' . "\n";
			}
			if ( $p['shipping_label'] ?? '' ) {
				$xml .= '      <g:shipping_label>'            . esc_xml( $p['shipping_label'] )                     . '</g:shipping_label>' . "\n";
			}
			if ( $p['add_to_cart_url'] ?? '' ) {
				$xml .= '      <add_to_cart_url>'             . esc_url( $p['add_to_cart_url'] )                    . '</add_to_cart_url>' . "\n";
			}
			foreach ( array_slice( $p['attributes'] ?? [], 0, 3 ) as $i => $attr ) {
				$n    = $i + 1;
				$xml .= '      <custom_attribute_' . $n . '_name>'  . esc_xml( $attr['name'] )  . '</custom_attribute_' . $n . '_name>' . "\n";
				$xml .= '      <custom_attribute_' . $n . '_value>' . esc_xml( $attr['value'] ) . '</custom_attribute_' . $n . '_value>' . "\n";
			}
			$xml .= '    </item>' . "\n\n";
		}

		$xml .= '  </channel>' . "\n";
		$xml .= '</rss>' . "\n";

		return $xml;
	}

	// ---------------------------------------------------------------------------
	// Private helpers
	// ---------------------------------------------------------------------------

	/**
	 * Returns the brand name from the product_brand taxonomy (first term),
	 * falling back to the site name when the taxonomy is absent or empty.
	 */
	private function get_product_brand( int $product_id ): string {
		$terms = get_the_terms( $product_id, 'product_brand' );
		if ( $terms && ! is_wp_error( $terms ) ) {
			return html_entity_decode( (string) $terms[0]->name, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		}
		return get_bloginfo( 'name' );
	}

	/**
	 * Extracts the color value for a variation by inspecting its attributes
	 * for any key containing "color", "colour", or "couleur".
	 * Resolves taxonomy slugs to human-readable term names.
	 */
	private function get_variation_color( WC_Product_Variation $variation ): string {
		foreach ( $variation->get_variation_attributes() as $raw_key => $value ) {
			if ( ! $value ) {
				continue;
			}
			$key = strtolower( str_replace( 'attribute_', '', $raw_key ) );
			if ( strpos( $key, 'color' ) !== false || strpos( $key, 'colour' ) !== false || strpos( $key, 'couleur' ) !== false ) {
				$taxonomy = str_replace( 'attribute_', '', $raw_key );
				if ( taxonomy_exists( $taxonomy ) ) {
					$term = get_term_by( 'slug', $value, $taxonomy );
					return $term ? $term->name : $value;
				}
				return $value;
			}
		}
		return '';
	}

	/**
	 * Returns up to 3 attributes for a simple product as
	 * [['name' => '...', 'value' => '...'], ...].
	 */
	private function get_product_attributes( WC_Product $product ): array {
		$attrs = [];
		foreach ( $product->get_attributes() as $attribute ) {
			if ( count( $attrs ) >= 3 ) {
				break;
			}
			$name = wc_attribute_label( $attribute->get_name() );
			if ( $attribute->is_taxonomy() ) {
				$terms = wc_get_product_terms( $product->get_id(), $attribute->get_name(), [ 'fields' => 'names' ] );
				$value = implode( ', ', $terms );
			} else {
				$value = implode( ', ', $attribute->get_options() );
			}
			if ( $name && $value ) {
				$attrs[] = [ 'name' => $name, 'value' => $value ];
			}
		}
		return $attrs;
	}

	/**
	 * Returns up to 3 variation attributes as [['name' => '...', 'value' => '...'], ...],
	 * resolving taxonomy slugs to human-readable term names.
	 */
	private function get_variation_attributes_list( WC_Product_Variation $variation ): array {
		$attrs = [];
		foreach ( $variation->get_variation_attributes() as $raw_key => $value ) {
			if ( ! $value || count( $attrs ) >= 3 ) {
				continue;
			}
			$taxonomy = str_replace( 'attribute_', '', $raw_key );
			$label    = wc_attribute_label( $taxonomy );
			$disp_val = $value;
			if ( taxonomy_exists( $taxonomy ) ) {
				$term     = get_term_by( 'slug', $value, $taxonomy );
				$disp_val = $term ? $term->name : $value;
			}
			$attrs[] = [ 'name' => $label ?: $taxonomy, 'value' => $disp_val ];
		}
		return $attrs;
	}

	/**
	 * Extracts the size value for a variation by inspecting its attributes
	 * for any key containing "size", "taille", or "talla".
	 * Resolves taxonomy slugs to human-readable term names.
	 */
	private function get_variation_size( WC_Product_Variation $variation ): string {
		$size_keys = [ 'size', 'taille', 'talla' ];
		foreach ( $variation->get_variation_attributes() as $raw_key => $value ) {
			if ( empty( $value ) ) {
				continue;
			}
			$key = strtolower( str_replace( [ 'attribute_pa_', 'attribute_' ], '', $raw_key ) );
			if ( ! in_array( $key, $size_keys, true ) ) {
				continue;
			}
			$taxonomy = str_replace( 'attribute_', '', $raw_key );
			if ( taxonomy_exists( $taxonomy ) ) {
				$term = get_term_by( 'slug', $value, $taxonomy );
				return $term ? $term->name : $value;
			}
			return $value;
		}
		return '';
	}

	/**
	 * Infers gender from product attributes (Genre/Gender/Sexe) then from tags.
	 * Returns "male", "female", "unisex", or "" when unknown.
	 */
	private function infer_gender_from_product( int $product_id ): string {
		$gender_map = [
			'homme'   => 'male',   'men'    => 'male',   'man'     => 'male',   'masculin' => 'male',   'male'   => 'male',
			'femme'   => 'female', 'women'  => 'female', 'woman'   => 'female', 'feminin'  => 'female', 'female' => 'female',
			'unisex'  => 'unisex', 'mixte'  => 'unisex',
		];
		$gender_option_keys = [ 'genre', 'gender', 'sexe' ];

		// Check product attributes for a dedicated gender option first.
		$product = wc_get_product( $product_id );
		if ( $product ) {
			foreach ( $product->get_attributes() as $key => $attr ) {
				$label = strtolower( wc_attribute_label( $key, $product ) );
				if ( ! in_array( $label, $gender_option_keys, true ) ) {
					continue;
				}
				$values = $attr->is_taxonomy()
					? wp_get_post_terms( $product_id, $key, [ 'fields' => 'names' ] )
					: array_map( 'trim', explode( '|', $attr->get_options()[0] ?? '' ) );
				$raw = strtolower( is_array( $values ) ? ( $values[0] ?? '' ) : '' );
				if ( isset( $gender_map[ $raw ] ) ) {
					return $gender_map[ $raw ];
				}
			}
		}

		// Fall back to tag-based inference.
		$tag_terms = get_the_terms( $product_id, 'product_tag' );
		if ( $tag_terms && ! is_wp_error( $tag_terms ) ) {
			foreach ( $tag_terms as $term ) {
				$key = strtolower( $term->slug );
				if ( isset( $gender_map[ $key ] ) ) return $gender_map[ $key ];
				$key = strtolower( $term->name );
				if ( isset( $gender_map[ $key ] ) ) return $gender_map[ $key ];
			}
		}

		return '';
	}

	/**
	 * Infers age group from product tags.
	 * Returns "newborn", "infant", "toddler", "kids", "adult", or "" when unknown.
	 */
	private function infer_age_group_from_product( int $product_id ): string {
		$age_map = [
			'newborn'  => 'newborn', 'nouveau-ne'  => 'newborn',
			'infant'   => 'infant',  'bebe'        => 'infant',  'nourrisson' => 'infant',
			'toddler'  => 'toddler', 'bambin'      => 'toddler',
			'kids'     => 'kids',    'enfant'      => 'kids',    'child'      => 'kids',
			'adult'    => 'adult',   'adulte'      => 'adult',
		];
		$tag_terms = get_the_terms( $product_id, 'product_tag' );
		if ( $tag_terms && ! is_wp_error( $tag_terms ) ) {
			foreach ( $tag_terms as $term ) {
				$key = strtolower( $term->slug );
				if ( isset( $age_map[ $key ] ) ) return $age_map[ $key ];
				$key = strtolower( $term->name );
				if ( isset( $age_map[ $key ] ) ) return $age_map[ $key ];
			}
		}
		return '';
	}

	/**
	 * Maps a WooCommerce product category path to a Google Merchant Center
	 * apparel category string, mirroring the apparelCategoryMap in shopify.js.
	 * Returns "" when no known apparel mapping is found.
	 */
	private function get_google_product_category( string $category ): string {
		$apparel_map = [
			't-shirt'    => 'Vêtements', 'tshirt'    => 'Vêtements', 'chemise'  => 'Vêtements',
			'robe'       => 'Vêtements', 'pantalon'  => 'Vêtements', 'veste'    => 'Vêtements',
			'manteau'    => 'Vêtements', 'pull'      => 'Vêtements', 'sweat'    => 'Vêtements',
			'chaussures' => 'Chaussures', 'sneakers' => 'Chaussures', 'bottes'  => 'Chaussures',
			'casquette'  => 'Accessoires vestimentaires', 'chapeau'  => 'Accessoires vestimentaires',
			'sac'        => 'Bagages et sacs',            'ceinture' => 'Accessoires vestimentaires',
		];
		$lower = strtolower( $category );
		foreach ( $apparel_map as $keyword => $gmc_category ) {
			if ( str_contains( $lower, $keyword ) ) {
				return $gmc_category;
			}
		}
		return '';
	}

	/**
	 * Returns a structured shipping block for the <g:shipping> feed element.
	 * Uses MDFCFORWC_FEED_SHIPPING_* constants when defined (e.g. in wp-config.php),
	 * falling back to sensible defaults (FR / Standard / 0.00 EUR).
	 *
	 * Example (wp-config.php):
	 *   define( 'MDFCFORWC_FEED_SHIPPING_COUNTRY',  'FR' );
	 *   define( 'MDFCFORWC_FEED_SHIPPING_SERVICE',  'Standard' );
	 *   define( 'MDFCFORWC_FEED_SHIPPING_PRICE',    0.0 );
	 *   define( 'MDFCFORWC_FEED_SHIPPING_CURRENCY', 'EUR' );
	 */
	private function get_shipping_block(): array {
		return [
			'country'  => defined( 'MDFCFORWC_FEED_SHIPPING_COUNTRY' )  ? MDFCFORWC_FEED_SHIPPING_COUNTRY  : 'FR',
			'service'  => defined( 'MDFCFORWC_FEED_SHIPPING_SERVICE' )  ? MDFCFORWC_FEED_SHIPPING_SERVICE  : 'Standard',
			'price'    => defined( 'MDFCFORWC_FEED_SHIPPING_PRICE' )    ? (float) MDFCFORWC_FEED_SHIPPING_PRICE    : 0.0,
			'currency' => defined( 'MDFCFORWC_FEED_SHIPPING_CURRENCY' ) ? MDFCFORWC_FEED_SHIPPING_CURRENCY : get_woocommerce_currency(),
		];
	}

	/**
	 * Convert rich HTML to a clean, feed-safe HTML snippet.
	 *
	 * Mirrors the sanitizeRichHtml() function in the Hub's shopify.js connector, with one
	 * WordPress-only addition up front: shortcodes ([vc_row], [et_pb_section], custom ones…)
	 * are removed before any HTML rule runs, see strip_shortcodes_keep_content().
	 * Preserves structure (p, ul, ol, li) and inline formatting (strong, b, u, em, i, br)
	 * while stripping everything unsuitable for a product feed: links, emojis, inline
	 * styles, CSS classes, and any HTML not in the Google Merchant Center allowed subset.
	 *
	 * Output is safe for use inside a CDATA section.
	 *
	 * @param string $html Raw HTML from WooCommerce (get_description / get_short_description).
	 * @return string
	 */
	private function sanitize_rich_html( string $html ): string {
		if ( '' === $html ) {
			return '';
		}

		// -1. Remove page-builder / theme / custom shortcodes (WordPress-specific, not in the Hub mirror).
		$html = $this->strip_shortcodes_keep_content( $html );

		// 0. Remove <style>, <script>, <noscript> blocks entirely (tag + content).
		$html = preg_replace( '/<style[\s\S]*?<\/style>/i', '', $html );
		$html = preg_replace( '/<script[\s\S]*?<\/script>/i', '', $html );
		$html = preg_replace( '/<noscript[\s\S]*?<\/noscript>/i', '', $html );

		// 1. Strip ALL attributes from every tag (removes data-*, class, style, href, etc.).
		$html = preg_replace( '/<(\/?[\w][\w-]*)\b[^>]*>/i', '<$1>', $html );

		// 2. Unwrap <a> links — discard the tag, keep inner text.
		$html = preg_replace( '/<a>([\s\S]*?)<\/a>/i', '$1', $html );

		// 3. Convert headings to <p><strong>TEXT</strong></p>.
		$html = preg_replace( '/<h[1-6]>([\s\S]*?)<\/h[1-6]>/i', '<p><strong>$1</strong></p>', $html );

		// 4. Collapse duplicate nested same-tag wrappers
		//    e.g. <strong><strong>text</strong></strong> → <strong>text</strong>.
		$html = preg_replace( '/<(strong|b|u|em|i)><\1>/', '<$1>', $html );
		$html = preg_replace( '/<\/(strong|b|u|em|i)><\/\1>/', '</$1>', $html );

		// 5. Discard block wrapper tags that carry no semantic output (keep p, ul, ol, li).
		$html = preg_replace( '/<\/?(div|section|article|header|footer)>/i', '', $html );

		// 6. Normalise <br> variants (safety net after step 1).
		$html = preg_replace( '/<br>/i', '<br>', $html );

		// 7. Strip every remaining tag NOT in the allowed set.
		//    Allowed: p, ul, ol, li, strong, b, u, em, i, br (opening and closing, no attributes).
		$html = preg_replace( '/<(?!\/?(?:p|ul|ol|li|strong|b|u|em|i|br)\b)[^>]+>/i', '', $html );

		// 8. Remove emojis (pictographs, misc symbols, regional indicators, variation selectors).
		$html = preg_replace( '/[\x{1F000}-\x{1FFFF}]/u', '', $html );
		$html = preg_replace( '/[\x{2600}-\x{27BF}]/u',   '', $html );
		$html = preg_replace( '/[\x{FE00}-\x{FE0F}]/u',   '', $html );
		$html = preg_replace( '/\x{200D}/u',               '', $html );

		// 9. Decode HTML entities so the CDATA section contains readable text.
		$html = html_entity_decode( $html, ENT_QUOTES | ENT_HTML5, 'UTF-8' );

		// 10. Remove empty paragraphs left behind by stripped content.
		$html = preg_replace( '/<p>\s*<\/p>/i', '', $html );

		// 11. Trim.
		return trim( $html );
	}

	/**
	 * Remove WordPress shortcodes from product text while keeping the text they wrap.
	 *
	 * Page builders (WPBakery [vc_*], Divi [et_pb_*], Fusion, theme tabs…) and custom plugins
	 * store raw shortcodes in the product description. Marques de France does not run them,
	 * so `[vc_column_text]Texte[/vc_column_text]` must become `Texte` in the feed.
	 *
	 * WordPress' own strip_shortcodes() is not used because it deletes the content of
	 * enclosing shortcodes and only knows the shortcodes registered at request time
	 * (builders may not register theirs in a REST context).
	 *
	 * Rules:
	 *  1. A short deny-list of "raw code" shortcodes is removed together with its content
	 *     (filter `mdfcforwc_feed_shortcodes_remove_with_content`).
	 *  2. Every other `[name …]` / `[/name]` token is dropped, content kept, when it is a
	 *     registered shortcode, a closing token, carries a key="value" attribute, or has an
	 *     underscore in its name. Plain bracketed prose such as `[Lot de 2]`, `[NOUVEAU]` or
	 *     `[Pre-order]` matches none of these and is preserved. Escaped `[[tag]]` is preserved.
	 *
	 * The CDATA wrapper is added later by build_rss() and is never part of the input.
	 *
	 * @param string $html Raw product text.
	 * @return string
	 */
	private function strip_shortcodes_keep_content( string $html ): string {
		if ( false === strpos( $html, '[' ) ) {
			return $html;
		}

		// 1. Shortcodes whose content is code rather than prose: remove tag + content.
		$remove_with_content = apply_filters(
			'mdfcforwc_feed_shortcodes_remove_with_content',
			[ 'vc_raw_html', 'vc_raw_js', 'et_pb_code', 'fusion_code' ]
		);
		foreach ( (array) $remove_with_content as $tag ) {
			$tag = preg_quote( (string) $tag, '/' );
			if ( '' === $tag ) {
				continue;
			}
			$html = preg_replace( '/\[' . $tag . '\b[^\]]*\][\s\S]*?\[\/' . $tag . '\]/i', '', $html );
			$html = preg_replace( '/\[' . $tag . '\b[^\]]*\]/i', '', $html );
		}

		// 2. Every other shortcode token: drop the token, keep what it wraps.
		global $shortcode_tags;
		$registered = is_array( $shortcode_tags ) ? $shortcode_tags : [];

		$html = preg_replace_callback(
			'/(\[?)\[(\/?)([a-zA-Z_][\w-]*)((?:\s+[^\]]*?)?)\s*\/?\](\]?)/',
			static function ( array $m ) use ( $registered ) {
				// Escaped shortcode [[tag]] is literal text: leave it untouched.
				if ( '[' === $m[1] && ']' === $m[5] ) {
					return $m[0];
				}

				$name         = $m[3];
				$is_closing   = '/' === $m[2];
				$has_attrs    = (bool) preg_match( '/\s[\w-]+\s*=/', $m[4] );
				$is_shortcode = $is_closing
					|| $has_attrs
					|| isset( $registered[ $name ] )
					|| false !== strpos( $name, '_' );

				if ( ! $is_shortcode ) {
					return $m[0];
				}

				// Give back any stray bracket that was captured but is not part of an escape.
				return $m[1] . $m[5];
			},
			$html
		);

		// 3. Tidy: collapse the blank lines left behind by removed tokens.
		$html = preg_replace( '/(?:\r?\n[ \t]*){3,}/', "\n\n", $html );

		return $html;
	}
}

