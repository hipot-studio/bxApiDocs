<?php

declare(strict_types=1);

namespace Bitrix\Sale\Infrastructure\Rest\Controller;

use Bitrix\Rest\V3\Attribute\DtoType;
use Bitrix\Rest\V3\Interaction\Request\ListRequest;
use Bitrix\Rest\V3\Interaction\Response\ListResponse;
use Bitrix\Sale\Infrastructure\Rest\Dto\TradeBindingDto;
use Bitrix\Sale\Infrastructure\Rest\Service\TradeBindingService;

/**
 * Bindings of orders to trading platforms: sale.tradebinding.list.
 *
 * The resource stays on the module scope `sale`, as in V1, so there is no #[Scope] attribute here.
 * The order resource gives out the bindings of one order; this one lists the bindings of every
 * order, so that an order is found by its number on a platform, as V1 does.
 */
#[DtoType(TradeBindingDto::class)]
final class TradeBinding extends AbstractController
{
	public function listAction(ListRequest $request, TradeBindingService $service): ListResponse
	{
		$data = $this->requireResultData(
			$service->list($request->filter, $request->order, $request->pagination),
		);

		return new ListResponse(
			$this->getDtoMapper()->mapCollection($data['items'], $request->select?->getStructuredList() ?? []),
		);
	}
}
