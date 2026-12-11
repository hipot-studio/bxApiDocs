<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Public\Provider\ProductRow;

use Bitrix\Crm\V2\Public\Entity\ProductRow\ProductRowViewCollection;
use Bitrix\Main\Error;
use Bitrix\Main\Result;

final class ProductRowListResult extends Result
{
	public const ACCESS_DENIED = 'CRM_PRODUCT_ROW_ACCESS_DENIED';

	private readonly ProductRowViewCollection $productRows;

	public function __construct(?ProductRowViewCollection $productRows = null)
	{
		parent::__construct();
		$this->productRows = $productRows ?? new ProductRowViewCollection();
	}

	public static function accessDenied(): self
	{
		$result = new self();
		$result->addError(new Error('Access denied.', self::ACCESS_DENIED));

		return $result;
	}

	public function getProductRows(): ?ProductRowViewCollection
	{
		return $this->isSuccess() ? $this->productRows : null;
	}
}
