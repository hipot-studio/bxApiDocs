<?php

declare(strict_types=1);

namespace Bitrix\Catalog\Infrastructure\Rest\Controller\PriceType;

use Bitrix\Catalog\Infrastructure\Rest\Controller\AbstractController;
use Bitrix\Catalog\Infrastructure\Rest\Dto\PriceTypeLangDto;
use Bitrix\Catalog\Internal\Service\Rest\PriceTypeLangService;
use Bitrix\Rest\V3\Attribute\DtoType;
use Bitrix\Rest\V3\Attribute\RequiredGroup;
use Bitrix\Rest\V3\Exception\InvalidFilterException;
use Bitrix\Rest\V3\Exception\Validation\RequiredFieldInRequestException;
use Bitrix\Rest\V3\Interaction\Request\AddRequest;
use Bitrix\Rest\V3\Interaction\Request\DeleteRequest;
use Bitrix\Rest\V3\Interaction\Request\GetRequest;
use Bitrix\Rest\V3\Interaction\Request\ListRequest;
use Bitrix\Rest\V3\Interaction\Request\UpdateRequest;
use Bitrix\Rest\V3\Interaction\Response\ArrayResponse;
use Bitrix\Rest\V3\Interaction\Response\DeleteResponse;
use Bitrix\Rest\V3\Interaction\Response\GetResponse;
use Bitrix\Rest\V3\Interaction\Response\ListResponse;

#[DtoType(PriceTypeLangDto::class)]
class Lang extends AbstractController
{
	public function getAction(GetRequest $request, PriceTypeLangService $service): GetResponse
	{
		$id = $this->requirePositiveId($request->id);
		$data = $this->requireResultData($service->get($id, $request->select));

		return new GetResponse($this->mapOrmRow(PriceTypeLangDto::class, $data['item']));
	}

	public function listAction(ListRequest $request, PriceTypeLangService $service): ListResponse
	{
		$data = $this->requireResultData($service->list(
			$request->select,
			$request->filter,
			$request->order,
			$request->pagination,
		));

		return new ListResponse(
			$this->mapOrmRows(PriceTypeLangDto::class, $data['items']),
		);
	}

	public function addAction(AddRequest $request, PriceTypeLangService $service): GetResponse
	{
		$dto = $request->fields->convertToDto(RequiredGroup::Add->value);
		if (!$dto instanceof PriceTypeLangDto)
		{
			throw new RequiredFieldInRequestException('fields');
		}

		$data = $this->requireResultData($service->add($dto));

		return new GetResponse($this->mapOrmRow(PriceTypeLangDto::class, $data['item']));
	}

	public function updateAction(UpdateRequest $request, PriceTypeLangService $service): GetResponse
	{
		if ($request->filter !== null)
		{
			throw new InvalidFilterException('filter');
		}

		$id = $this->requirePositiveId($request->id);
		$dto = $request->fields->convertToDto(RequiredGroup::Update->value);
		if (!$dto instanceof PriceTypeLangDto)
		{
			throw new RequiredFieldInRequestException('fields');
		}

		$data = $this->requireResultData($service->update($id, $dto));

		return new GetResponse($this->mapOrmRow(PriceTypeLangDto::class, $data['item']));
	}

	public function deleteAction(DeleteRequest $request, PriceTypeLangService $service): DeleteResponse
	{
		if ($request->filter !== null)
		{
			throw new InvalidFilterException('filter');
		}

		$data = $this->requireResultData($service->delete($this->requirePositiveId($request->id)));

		return new DeleteResponse((bool)($data['result'] ?? true));
	}

	public function getLanguagesAction(PriceTypeLangService $service): ArrayResponse
	{
		$data = $this->requireResultData($service->getLanguages());

		return new ArrayResponse([
			'languages' => $data['languages'] ?? [],
		]);
	}
}
