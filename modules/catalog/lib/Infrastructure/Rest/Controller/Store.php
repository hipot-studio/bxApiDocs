<?php

declare(strict_types=1);

namespace Bitrix\Catalog\Infrastructure\Rest\Controller;

use Bitrix\Catalog\Infrastructure\Rest\Dto\StoreDto;
use Bitrix\Catalog\Internal\Service\Rest\StoreService;
use Bitrix\Rest\V3\Attribute\DtoType;
use Bitrix\Rest\V3\Attribute\RequiredGroup;
use Bitrix\Rest\V3\Dto\DtoCollection;
use Bitrix\Rest\V3\Exception\InvalidFilterException;
use Bitrix\Rest\V3\Exception\Validation\InvalidRequestFieldTypeException;
use Bitrix\Rest\V3\Exception\Validation\RequiredFieldInRequestException;
use Bitrix\Rest\V3\Interaction\Request\AddRequest;
use Bitrix\Rest\V3\Interaction\Request\DeleteRequest;
use Bitrix\Rest\V3\Interaction\Request\GetRequest;
use Bitrix\Rest\V3\Interaction\Request\ListRequest;
use Bitrix\Rest\V3\Interaction\Request\UpdateRequest;
use Bitrix\Rest\V3\Interaction\Response\DeleteResponse;
use Bitrix\Rest\V3\Interaction\Response\GetResponse;
use Bitrix\Rest\V3\Interaction\Response\ListResponse;
use Bitrix\Rest\V3\Structure\FieldsStructure;

/**
 * Store DTOs come from the service already mapped: the image link is derived from the entity
 * after mapping, so the transport does not map ORM objects here.
 */
#[DtoType(StoreDto::class)]
class Store extends AbstractController
{
	private const FLAG_FIELDS = ['active', 'issuingCenter'];

	public function getAction(GetRequest $request, StoreService $service): GetResponse
	{
		$id = $this->requirePositiveId($request->id);
		$data = $this->requireResultData($service->get($id, $request->select));

		/** @var StoreDto $item */
		$item = $data['item'];

		return new GetResponse($item);
	}

	public function listAction(ListRequest $request, StoreService $service): ListResponse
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

	public function addAction(AddRequest $request, StoreService $service): GetResponse
	{
		$this->requireBooleanFlags($request->fields);
		$dto = $request->fields->convertToDto(RequiredGroup::Add->value);
		if (!$dto instanceof StoreDto)
		{
			throw new RequiredFieldInRequestException('fields');
		}

		$data = $this->requireResultData($service->add($dto));

		/** @var StoreDto $item */
		$item = $data['item'];

		return new GetResponse($item);
	}

	public function updateAction(UpdateRequest $request, StoreService $service): GetResponse
	{
		if ($request->filter !== null)
		{
			throw new InvalidFilterException('filter');
		}

		$id = $this->requirePositiveId($request->id);
		$this->requireBooleanFlags($request->fields);
		$dto = $request->fields->convertToDto(RequiredGroup::Update->value);
		if (!$dto instanceof StoreDto)
		{
			throw new RequiredFieldInRequestException('fields');
		}

		$data = $this->requireResultData($service->update($id, $dto));

		/** @var StoreDto $item */
		$item = $data['item'];

		return new GetResponse($item);
	}

	public function deleteAction(DeleteRequest $request, StoreService $service): DeleteResponse
	{
		// The domain deletes by id alone, so a filtered request has no meaning here.
		if ($request->filter !== null)
		{
			throw new InvalidFilterException('filter');
		}

		$data = $this->requireResultData($service->delete($this->requirePositiveId($request->id)));

		return new DeleteResponse((bool)($data['result'] ?? true));
	}

	/**
	 * The DTO is filled without strict types, so a flag sent as "N" or "false" would silently turn
	 * into true. The raw request value is checked first to refuse anything but a JSON boolean.
	 */
	private function requireBooleanFlags(FieldsStructure $fields): void
	{
		$items = $fields->getItems();
		foreach (self::FLAG_FIELDS as $field)
		{
			if (array_key_exists($field, $items) && !is_bool($items[$field]))
			{
				throw new InvalidRequestFieldTypeException($field, 'bool');
			}
		}
	}
}
