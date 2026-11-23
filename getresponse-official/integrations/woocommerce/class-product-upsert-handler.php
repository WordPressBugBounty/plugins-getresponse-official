<?php

declare(strict_types=1);

namespace GetResponse\WordPress\Integrations\Woocommerce;

use GetResponse\WordPress\Core\Functions;
use GetResponse\WordPress\Core\Gr_Configuration;
use GetResponse\WordPress\Core\Hook\Gr_Hook_Service;
use GetResponse\WordPress\Core\Hook\Gr_Image_Url;
use GetResponse\WordPress\Core\Hook\Model\Category_Model;
use GetResponse\WordPress\Core\Hook\Model\Image_Model;
use GetResponse\WordPress\Core\Hook\Model\Product_Delete_Model;
use GetResponse\WordPress\Core\Hook\Model\Product_Model;
use GetResponse\WordPress\Core\Hook\Model\Variant_Model;
use Psr\Log\LoggerInterface;
use Throwable;
use WC_Product;

class Product_Upsert_Handler {
	private const PRODUCT_TYPE_VARIABLE = 'variable';
	private const MAX_DESC_LENGTH       = 10000;

	private const WP_STATUS_PUBLISH = 'publish';
	private const WP_STATUS_TRASH   = 'trash';
	private const WP_STATUS_DRAFT   = 'draft';

	private const NOT_ALLOWED_PRODUCT_TYPES = array(
		'variation',
	);

	private Gr_Configuration $gr_configuration;
	private Gr_Hook_Service $hook_service;
	private LoggerInterface $logger;

	public function __construct( Gr_Configuration $gr_configuration, Gr_Hook_Service $hook_service, LoggerInterface $logger ) {
		$this->gr_configuration = $gr_configuration;
		$this->hook_service     = $hook_service;
		$this->logger           = $logger;
	}

	public function handle( int $product_id ): void {

		try {
			if ( ! $this->gr_configuration->is_full_ecommerce_live_sync_active() ) {
				return;
			}

			$product = wc_get_product( $product_id );

			if ( false === $product ) {
				return;
			}

			if ( in_array( $product->get_status(), array( self::WP_STATUS_DRAFT, self::WP_STATUS_TRASH ), true ) ) {
				return;
			}

			$this->send_product_update( $product, array() );
		} catch ( Throwable $e ) {
			$this->logger->error( 'Product handler error', Functions::get_error_context( $e ) );
		}
	}

	public function handle_status_change( int $product_id, array $excluded_variant_ids ): void {

		try {
			if ( ! $this->gr_configuration->is_full_ecommerce_live_sync_active() ) {
				return;
			}

			$product = wc_get_product( $product_id );

			if ( false === $product ) {
				return;
			}

			if ( self::WP_STATUS_TRASH === $product->get_status() ) {
				$this->send_product_delete( $product_id );

				return;
			}

			$this->send_product_update( $product, $excluded_variant_ids );
		} catch ( Throwable $e ) {
			$this->logger->error( 'Product handler error', Functions::get_error_context( $e ) );
		}
	}

	public function handle_delete( int $product_id ): void {

		try {
			if ( ! $this->gr_configuration->is_full_ecommerce_live_sync_active() ) {
				return;
			}

			$this->send_product_delete( $product_id );
		} catch ( Throwable $e ) {
			$this->logger->error( 'Product handler error', Functions::get_error_context( $e ) );
		}
	}

	private function send_product_delete( int $product_id ): void {
		$this->hook_service->send_callback( $this->gr_configuration, new Product_Delete_Model( $product_id ) );
	}

	private function send_product_update( WC_Product $product, array $excluded_variant_ids ): void {
		if ( in_array( $product->get_type(), self::NOT_ALLOWED_PRODUCT_TYPES, true ) ) {
			return;
		}

		$model = $this->build_product_model( $product, $excluded_variant_ids );

		$this->hook_service->send_callback( $this->gr_configuration, $model );
	}

	private function build_product_model( WC_Product $product, array $excluded_variant_ids ): Product_Model {
		$variants = $product->is_type( self::PRODUCT_TYPE_VARIABLE ) ?
			$this->get_variable_product_variants( $product, $excluded_variant_ids ) :
			$this->get_simple_product_variant( $product );

		return new Product_Model(
			$product->get_id(),
			$product->get_name(),
			$product->get_type(),
			$product->get_permalink(),
			'',
			$this->get_product_categories( $product ),
			$variants,
			$product->get_date_created() ? $product->get_date_created()->date_i18n( DATE_ATOM ) : gmdate( DATE_ATOM ),
			null === $product->get_date_modified() ? null : $product->get_date_modified()->date_i18n( DATE_ATOM ),
			$product->get_status()
		);
	}

	private function get_product_categories( WC_Product $product ): array {
		$categories = array();

		foreach ( $product->get_category_ids() as $category_id ) {
			$term = get_term_by( 'id', $category_id, 'product_cat' );
			if ( $term ) {
				$categories[] = new Category_Model(
					$term->term_id,
					$term->parent,
					$term->name
				);
			}
		}

		return $categories;
	}

	private function get_variable_product_variants( WC_Product $product, array $excluded_variant_ids ): array {
		$variants = array();

		foreach ( $product->get_children() as $child_id ) {
			if ( in_array( (int) $child_id, $excluded_variant_ids, true ) ) {
				continue;
			}

			$variation = wc_get_product( $child_id );

			if ( false === $variation ) {
				continue;
			}

			if ( self::WP_STATUS_TRASH === $variation->get_status() ) {
				continue;
			}

			$variants[] = $this->create_variant_model( $variation, $product );
		}

		if ( empty( $variants ) ) {
			return $this->get_simple_product_variant( $product );
		}

		return $variants;
	}

	private function get_variant_status( WC_Product $variant, ?WC_Product $parent_product ): string {
		$status = $variant->get_status();

		if ( null !== $parent_product && self::WP_STATUS_PUBLISH === $status && self::WP_STATUS_PUBLISH !== $parent_product->get_status() ) {
			return $parent_product->get_status();
		}

		return $status;
	}

	private function get_simple_product_variant( WC_Product $product ): array {
		return array( $this->create_variant_model( $product ) );
	}

	private function create_variant_model( WC_Product $product, ?WC_Product $parent_product = null ): Variant_Model {
		return new Variant_Model(
			$product->get_id(),
			$product->get_name(),
			'' === $product->get_sku() ? (string) $product->get_id() : $product->get_sku(),
			round( (float) $product->get_regular_price(), 2 ),
			round( (float) $product->get_regular_price(), 2 ),
			null,
			null,
			(int) $product->get_stock_quantity(),
			$this->get_product_availability( $product ),
			$product->get_permalink(),
			null,
			null,
			$this->reduce_description( $product->get_short_description(), self::MAX_DESC_LENGTH ),
			$this->reduce_description( $product->get_description(), self::MAX_DESC_LENGTH ),
			$this->get_product_images( $product ),
			$this->get_variant_status( $product, $parent_product ),
			'' === $product->get_sale_price() ? null : round( (float) $product->get_sale_price(), 2 ),
			null === $product->get_date_on_sale_from() ? null : $product->get_date_on_sale_from()->date_i18n( DATE_ATOM ),
			null === $product->get_date_on_sale_to() ? null : $product->get_date_on_sale_to()->date_i18n( DATE_ATOM )
		);
	}

	private function get_product_availability( WC_Product $product ): string {
		switch ( $product->get_stock_status() ) {
			case 'instock':
			case 'lowstock':
				return Variant_Model::AVAILABILITY_IN_STOCK;
			case 'onbackorder':
				return Variant_Model::AVAILABILITY_BACKORDER;
			case 'outofstock':
			default:
				return Variant_Model::AVAILABILITY_OUT_OF_STOCK;
		}
	}

	private function reduce_description( string $description, int $max_length ): string {
		$clean_description = (string) preg_replace( '#<style(.*?)>(.*?)</style>#is', '', $description );
		$clean_description = (string) preg_replace( '#<script(.*?)>(.*?)</script>#is', '', $clean_description );
		$clean_description = html_entity_decode( $clean_description, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		$clean_description = html_entity_decode( $clean_description, ENT_COMPAT );
		$clean_description = wp_strip_all_tags( $clean_description );
		$clean_description = trim( $clean_description );
		$clean_description = (string) preg_replace( '/\s+/', ' ', $clean_description );

		if ( mb_strlen( $clean_description ) <= $max_length ) {
			return $clean_description;
		}

		return mb_substr( $clean_description, 0, $max_length - 3 ) . '...';
	}

	/**
	 * @return array<Image_Model>
	 */
	private function get_product_images( WC_Product $product ): array {
		$image_model = array();

		if ( ! empty( $product->get_image_id() ) ) {
			$url = wp_get_attachment_url( $product->get_image_id() );
			if ( is_string( $url ) ) {
				$image_url = new Gr_Image_Url( $url );
				if ( $image_url->is_valid() ) {
					$image_model[] = new Image_Model( $image_url->get_url(), 0 );

					return $image_model;
				}
			}
		}

		$gallery_image_ids = $product->get_gallery_image_ids();

		if ( ! empty( $gallery_image_ids ) ) {
			$url = wp_get_attachment_url( $gallery_image_ids[0] );
			if ( is_string( $url ) ) {
				$image_url = new Gr_Image_Url( $url );
				if ( $image_url->is_valid() ) {
					$image_model[] = new Image_Model( $image_url->get_url(), 0 );
				}
			}
		}

		return $image_model;
	}
}
