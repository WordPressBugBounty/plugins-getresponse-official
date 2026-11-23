<?php

declare(strict_types=1);

namespace GetResponse\WordPress\Integrations\Woocommerce;

use GetResponse\WordPress\Core\Gr_Configuration;
use GetResponse\WordPress\Core\Hook\Gr_Hook_Service;
use Psr\Log\LoggerInterface;
use WP_Post;

class Product_Change_Handler {
	private const POST_TYPE_PRODUCT   = 'product';
	private const POST_TYPE_VARIATION = 'product_variation';
	private const STATUS_PUBLISH      = 'publish';
	private const STATUS_TRASH        = 'trash';
	private const STATUS_NEW          = 'new';
	private const STATUS_AUTO_DRAFT   = 'auto-draft';

	private const MODE_UPSERT = 'upsert';
	private const MODE_STATUS = 'status';

	private Gr_Configuration $gr_configuration;
	private Gr_Hook_Service $hook_service;
	private LoggerInterface $logger;

	/** @var array<int, true> */
	private array $deleted_product_ids = array();
	/** @var array<int, array{mode: string, excluded: array<int>}> */
	private array $updated_products = array();

	public function __construct( Gr_Configuration $gr_configuration, Gr_Hook_Service $hook_service, LoggerInterface $logger ) {
		$this->gr_configuration = $gr_configuration;
		$this->hook_service     = $hook_service;
		$this->logger           = $logger;
	}

	public function handle_status_transition( string $new_status, string $old_status, WP_Post $post ): void {
		if ( $new_status === $old_status || in_array( $old_status, array( self::STATUS_NEW, self::STATUS_AUTO_DRAFT ), true ) ) {
			return;
		}

		if ( self::POST_TYPE_PRODUCT === $post->post_type ) {
			if ( self::STATUS_TRASH === $new_status ) {
				$this->queue_delete( $post->ID );

				return;
			}

			if ( in_array( self::STATUS_PUBLISH, array( $old_status, $new_status ), true ) || self::STATUS_TRASH === $old_status ) {
				unset( $this->deleted_product_ids[ $post->ID ] );
				$this->queue_update( $post->ID );
			}

			return;
		}

		if ( self::POST_TYPE_VARIATION === $post->post_type && $post->post_parent > 0 ) {
			$this->queue_update( (int) $post->post_parent );
		}
	}

	public function restore_untrashed_status( string $new_status, int $post_id, string $previous_status ): string {
		if ( '' === $previous_status || ! in_array( get_post_type( $post_id ), array( self::POST_TYPE_PRODUCT, self::POST_TYPE_VARIATION ), true ) ) {
			return $new_status;
		}

		return $previous_status;
	}

	public function handle_before_delete( int $post_id, WP_Post $post ): void {
		if ( self::POST_TYPE_PRODUCT === $post->post_type ) {
			$this->queue_delete( $post_id );

			return;
		}

		if ( self::POST_TYPE_VARIATION === $post->post_type && $post->post_parent > 0 ) {
			$this->queue_update( (int) $post->post_parent, $post_id );
		}
	}

	public function queue_upsert( int $product_id ): void {
		if ( ! isset( $this->updated_products[ $product_id ] ) ) {
			$this->updated_products[ $product_id ] = array(
				'mode'     => self::MODE_UPSERT,
				'excluded' => array(),
			);
		}
	}

	public function flush(): void {
		$upsert_handler = new Product_Upsert_Handler( $this->gr_configuration, $this->hook_service, $this->logger );

		foreach ( array_keys( $this->deleted_product_ids ) as $product_id ) {
			$upsert_handler->handle_delete( $product_id );
		}

		foreach ( $this->updated_products as $product_id => $update ) {
			if ( isset( $this->deleted_product_ids[ $product_id ] ) ) {
				continue;
			}

			if ( self::MODE_STATUS === $update['mode'] ) {
				$upsert_handler->handle_status_change( $product_id, $update['excluded'] );
			} else {
				$upsert_handler->handle( $product_id );
			}
		}

		$this->deleted_product_ids = array();
		$this->updated_products    = array();
	}

	private function queue_delete( int $product_id ): void {
		$this->deleted_product_ids[ $product_id ] = true;
		unset( $this->updated_products[ $product_id ] );
	}

	private function queue_update( int $product_id, ?int $excluded_variant_id = null ): void {
		if ( ! isset( $this->updated_products[ $product_id ] ) ) {
			$this->updated_products[ $product_id ] = array(
				'mode'     => self::MODE_STATUS,
				'excluded' => array(),
			);
		}

		$this->updated_products[ $product_id ]['mode'] = self::MODE_STATUS;

		if ( null !== $excluded_variant_id && ! in_array( $excluded_variant_id, $this->updated_products[ $product_id ]['excluded'], true ) ) {
			$this->updated_products[ $product_id ]['excluded'][] = $excluded_variant_id;
		}
	}
}
