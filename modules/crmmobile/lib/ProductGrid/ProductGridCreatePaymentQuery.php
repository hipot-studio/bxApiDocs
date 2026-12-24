<?php

namespace Bitrix\CrmMobile\ProductGrid;

use Bitrix\Crm\Item;
use Bitrix\CrmMobile\ProductGrid\Enricher\CompleteBasketFields;

class ProductGridCreatePaymentQuery extends ProductGridQuery
{
	/**
	 * @param int|null $orderId the order the payment goes to, 0 for a new one; the order of the entity when not given
	 * @param bool $withEntityRows false gives the grid of the entity with no rows: its currency, summary and settings
	 */
	public function __construct(
		Item $entity,
		?string $currencyId = null,
		private readonly ?int $orderId = null,
		private readonly bool $withEntityRows = true,
	)
	{
		parent::__construct($entity, $currencyId);
	}

	protected function getEnrichers(): array
	{
		if (!$this->withEntityRows)
		{
			return parent::getEnrichers();
		}

		return [
			...parent::getEnrichers(),
			new CompleteBasketFields($this->entity, $this->orderId),
		];
	}

	protected function getEntityProductRows(): array
	{
		return $this->withEntityRows ? parent::getEntityProductRows() : [];
	}

	protected function getSummaryQuery(array $products): SummaryQuery
	{
		return new SummaryQuery(
			$this->entity,
			$products,
			$this->currencyId,
			[
				'addDeliveryToTotal' => false,
			]
		);
	}
}
