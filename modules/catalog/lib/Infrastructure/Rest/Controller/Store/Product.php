<?php

declare(strict_types=1);

namespace Bitrix\Catalog\Infrastructure\Rest\Controller\Store;

use Bitrix\Catalog\Infrastructure\Rest\Controller\AbstractController;
use Bitrix\Catalog\Infrastructure\Rest\Dto\StoreProductDto;
use Bitrix\Catalog\Internal\Service\Rest\StoreProductService;
use Bitrix\Rest\V3\Attribute\DtoType;
use Bitrix\Rest\V3\Dto\DtoCollection;
use Bitrix\Rest\V3\Interaction\Request\GetRequest;
use Bitrix\Rest\V3\Interaction\Request\ListRequest;
use Bitrix\Rest\V3\Interaction\Response\GetResponse;
use Bitrix\Rest\V3\Interaction\Response\ListResponse;

/**
 * Stock is written by the inventory domain only, so the transport exposes reading alone.
 */
#[DtoType(StoreProductDto::class)]
class Product extends AbstractController
{
	public function getAction(GetRequest $request, StoreProductService $service): GetResponse
	{
		$id = $this->requirePositiveId($request->id);
		$data = $this->requireResultData($service->get($id, $request->select));

		/** @var StoreProductDto $item */
		$item = $data['item'];

		return new GetResponse($item);
	}

	public function listAction(ListRequest $request, StoreProductService $service): ListResponse
	{
		$data = $this->requireResultData($service->list(
			$request->select,
			$request->filter,
			$request->order,
			$request->pagination,
		));

		/** @var DtoCollection $items */
		$items = $data['items'];

		return new ListResponse($items);
	}
}
