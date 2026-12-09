<?php

declare(strict_types=1);

namespace Bitrix\Sale\Infrastructure\Rest\Controller;

use Bitrix\Rest\V3\Attribute\DtoType;
use Bitrix\Rest\V3\Interaction\Request\ListRequest;
use Bitrix\Rest\V3\Interaction\Response\ListResponse;
use Bitrix\Sale\Infrastructure\Rest\Dto\TradePlatformDto;
use Bitrix\Sale\Infrastructure\Rest\Service\TradePlatformService;

/**
 * Trading platforms of the portal: sale.tradeplatform.list.
 *
 * The resource stays on the module scope `sale`, as in V1, so there is no #[Scope] attribute here.
 * A platform is made and set up by its own module, so the resource only lists them, as V1 does.
 */
#[DtoType(TradePlatformDto::class)]
final class TradePlatform extends AbstractController
{
	public function listAction(ListRequest $request, TradePlatformService $service): ListResponse
	{
		$data = $this->requireResultData(
			$service->list($request->filter, $request->order, $request->pagination),
		);

		return new ListResponse(
			$this->getDtoMapper()->mapCollection($data['items'], $request->select?->getStructuredList() ?? []),
		);
	}
}
