<?php

declare(strict_types=1);

namespace GetResponse\WordPress\Core\Hook\Model;

use GetResponse\WordPress\Core\Hook\Gr_Hook_Type;

class Product_Delete_Model implements Model {

	private int $id;

	public function __construct( int $id ) {
		$this->id = $id;
	}

	public function to_api_callback(): array {
		return array(
			'callback_type' => Gr_Hook_Type::PRODUCTS_DELETE,
			'id'            => $this->id,
		);
	}
}
