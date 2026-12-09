<?php

declare(strict_types=1);

namespace Bitrix\Catalog\Internal\Service\Product;

use Bitrix\Catalog\v2\Internal\ProductInternalService;
use Bitrix\Main\Result;

final class ProductWriteService
{
	public function __construct(
		private readonly bool $shouldRegisterEvents = false,
	)
	{
	}

	/**
	 * Adds an iblock element and its catalog product.
	 *
	 * @param array $fields element, property and product fields of the record
	 * @return Result data ['ID' => int] on success
	 */
	public function add(array $fields): Result
	{
		return (new ProductInternalService($this->shouldRegisterEvents))->add($fields);
	}

	/**
	 * Updates an iblock element and its catalog product.
	 * Sends onAfterCatalogProductUpdate when event registration is enabled.
	 *
	 * @param int $id
	 * @param array $fields element, property and product fields of the record
	 * @return Result
	 */
	public function update(int $id, array $fields): Result
	{
		return (new ProductInternalService($this->shouldRegisterEvents))->update($id, $fields);
	}
}
