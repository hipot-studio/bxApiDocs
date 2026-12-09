<?php

declare(strict_types=1);

namespace Bitrix\Catalog\Infrastructure\Rest\Controller\Product\Property;

use Bitrix\Catalog\Infrastructure\Rest\Controller\AbstractController;
use Bitrix\Catalog\Infrastructure\Rest\Dto\ProductPropertySectionDto;
use Bitrix\Catalog\Infrastructure\Rest\Request\ProductPropertySection\GetRequest;
use Bitrix\Catalog\Infrastructure\Rest\Request\ProductPropertySection\SetRequest;
use Bitrix\Catalog\Internal\Service\Rest\ProductPropertySectionService;
use Bitrix\Rest\V3\Attribute\DtoType;
use Bitrix\Rest\V3\Exception\Validation\RequiredFieldInRequestException;
use Bitrix\Rest\V3\Interaction\Request\ListRequest;
use Bitrix\Rest\V3\Interaction\Response\GetResponse;
use Bitrix\Rest\V3\Interaction\Response\ListResponse;

/**
 * Smart filter settings of a product property, addressed by the pair (propertyId, sectionId).
 *
 * There is no `add`, `update` or `delete`: `set` is a single domain upsert, and a row disappears
 * only together with the property or the section it belongs to.
 */
#[DtoType(ProductPropertySectionDto::class)]
class Section extends AbstractController
{
	private const SET_GROUP = 'set';

	public function getAction(GetRequest $request, ProductPropertySectionService $service): GetResponse
	{
		$data = $this->requireResultData($service->get(
			$request->propertyId,
			$request->sectionId,
			$request->select,
		));

		return new GetResponse(
			$this->getDtoMapper()->mapOne($data['item'], $request->select?->getList() ?? []),
		);
	}

	public function listAction(ListRequest $request, ProductPropertySectionService $service): ListResponse
	{
		$data = $this->requireResultData($service->list(
			$request->select,
			$request->filter,
			$request->order,
			$request->pagination,
		));

		return new ListResponse(
			$this->getDtoMapper()->mapCollection($data['items'] ?? [], $request->select?->getList() ?? []),
		);
	}

	/**
	 * Upsert: the client does not know whether the row exists, and the response carries the row as
	 * it was stored, not an echo of the request.
	 */
	public function setAction(SetRequest $request, ProductPropertySectionService $service): GetResponse
	{
		$dto = $request->fields->convertToDto(self::SET_GROUP);
		if (!$dto instanceof ProductPropertySectionDto)
		{
			throw new RequiredFieldInRequestException('fields');
		}

		$data = $this->requireResultData($service->set(
			$request->propertyId,
			$request->sectionId,
			$dto,
		));

		return new GetResponse($this->getDtoMapper()->mapOne($data['item']));
	}
}
