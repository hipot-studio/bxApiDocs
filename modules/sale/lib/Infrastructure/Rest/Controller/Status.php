<?php

declare(strict_types=1);

namespace Bitrix\Sale\Infrastructure\Rest\Controller;

use Bitrix\Rest\V3\Attribute\DtoType;
use Bitrix\Rest\V3\Attribute\RequiredGroup;
use Bitrix\Rest\V3\Exception\InvalidFilterException;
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
use Bitrix\Sale\Infrastructure\Rest\Dto\StatusDto;
use Bitrix\Sale\Infrastructure\Rest\Service\StatusService;

/**
 * Statuses of orders and shipments: sale.status.*.
 *
 * The resource stays on the module scope `sale`, as in V1, so there is no #[Scope] attribute here.
 * A status is keyed by its code, a string of one or two letters, rather than by a number.
 */
#[DtoType(StatusDto::class)]
final class Status extends AbstractController
{
	public function getAction(GetRequest $request, StatusService $service): GetResponse
	{
		$id = $this->requireKey($request->id);

		$data = $this->requireResultData($service->get($id));

		return new GetResponse(
			$this->getDtoMapper()->mapOne($data['item'], $request->select?->getStructuredList() ?? []),
		);
	}

	public function listAction(ListRequest $request, StatusService $service): ListResponse
	{
		$data = $this->requireResultData(
			$service->list($request->filter, $request->order, $request->pagination),
		);

		return new ListResponse(
			$this->getDtoMapper()->mapCollection($data['items'], $request->select?->getStructuredList() ?? []),
		);
	}

	public function addAction(AddRequest $request, StatusService $service): GetResponse
	{
		$dto = $this->requireStatusDto($request->fields, RequiredGroup::Add->value);

		$data = $this->requireResultData($service->add($dto));

		return new GetResponse($this->getDtoMapper()->mapOne($data['item']));
	}

	public function updateAction(UpdateRequest $request, StatusService $service): GetResponse
	{
		// A status is changed one by one, as in V1: a filter would change statuses nobody named.
		if ($request->filter !== null)
		{
			throw new InvalidFilterException('filter');
		}

		$id = $this->requireKey($request->id);
		$dto = $this->requireStatusDto($request->fields, RequiredGroup::Update->value);

		$data = $this->requireResultData($service->update($id, $dto));

		return new GetResponse($this->getDtoMapper()->mapOne($data['item']));
	}

	public function deleteAction(DeleteRequest $request, StatusService $service): DeleteResponse
	{
		// A status is deleted one by one, as in V1: a filter would turn a mistyped condition into
		// the removal of statuses the orders of the portal stand in.
		if ($request->filter !== null)
		{
			throw new InvalidFilterException('filter');
		}

		$id = $this->requireKey($request->id);

		$this->requireResultData($service->delete($id));

		return new DeleteResponse(true);
	}

	private function requireKey(?string $id): string
	{
		if ($id === null || trim($id) === '')
		{
			throw new RequiredFieldInRequestException('id');
		}

		return $id;
	}

	private function requireStatusDto(FieldsStructure $fields, string $group): StatusDto
	{
		$dto = $fields->convertToDto($group);
		if (!$dto instanceof StatusDto)
		{
			throw new RequiredFieldInRequestException('fields');
		}

		return $dto;
	}
}
