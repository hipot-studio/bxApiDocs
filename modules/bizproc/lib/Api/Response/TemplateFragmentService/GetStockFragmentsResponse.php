<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Api\Response\TemplateFragmentService;

use Bitrix\Bizproc\Result;
use Bitrix\Bizproc\Workflow\Template\Fragment\Stock\StockFragment;

/**
 * The stock fragments the portal can show, the whole set at once: it is as small as the module ships it, so
 * it has no pages.
 */
final class GetStockFragmentsResponse extends Result
{
	/**
	 * @return list<StockFragment>
	 */
	public function getFragments(): array
	{
		return $this->data['fragments'] ?? [];
	}

	/**
	 * @param list<StockFragment> $fragments
	 */
	public function setFragments(array $fragments): self
	{
		$this->data['fragments'] = $fragments;

		return $this;
	}
}
