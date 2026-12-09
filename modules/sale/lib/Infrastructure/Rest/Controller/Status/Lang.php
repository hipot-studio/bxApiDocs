<?php

declare(strict_types=1);

namespace Bitrix\Sale\Infrastructure\Rest\Controller\Status;

use Bitrix\Rest\V3\Attribute\DtoType;
use Bitrix\Rest\V3\Attribute\RequiredGroup;
use Bitrix\Rest\V3\Exception\InvalidFilterException;
use Bitrix\Rest\V3\Exception\Validation\RequiredFieldInRequestException;
use Bitrix\Rest\V3\Interaction\Request\AddRequest;
use Bitrix\Rest\V3\Interaction\Request\DeleteRequest;
use Bitrix\Rest\V3\Interaction\Request\ListRequest;
use Bitrix\Rest\V3\Interaction\Response\ArrayResponse;
use Bitrix\Rest\V3\Interaction\Response\DeleteResponse;
use Bitrix\Rest\V3\Interaction\Response\GetResponse;
use Bitrix\Rest\V3\Interaction\Response\ListResponse;
use Bitrix\Rest\V3\Structure\Filtering\Condition;
use Bitrix\Rest\V3\Structure\Filtering\FilterStructure;
use Bitrix\Rest\V3\Structure\Filtering\Logic;
use Bitrix\Rest\V3\Structure\Filtering\Operator;
use Bitrix\Sale\Infrastructure\Rest\Controller\AbstractController;
use Bitrix\Sale\Infrastructure\Rest\Dto\Status\LangDto;
use Bitrix\Sale\Infrastructure\Rest\Service\StatusLangService;

/**
 * Names and descriptions of statuses in the languages of the portal: sale.status.lang.*.
 *
 * The resource stays on the module scope `sale`, as in V1, so there is no #[Scope] attribute here.
 * A row has no identifier: it is keyed by the status and the language together, so it is deleted
 * by a filter naming exactly that key, as V1 `sale.statuslang.deletebyfilter` deletes it. There
 * is neither `get` nor `update`, as in V1.
 */
#[DtoType(LangDto::class)]
final class Lang extends AbstractController
{
	private const KEY_FIELDS = ['statusId', 'lid'];

	public function listAction(ListRequest $request, StatusLangService $service): ListResponse
	{
		$data = $this->requireResultData(
			$service->list($request->filter, $request->order, $request->pagination),
		);

		return new ListResponse(
			$this->getDtoMapper()->mapCollection($data['items'], $request->select?->getStructuredList() ?? []),
		);
	}

	public function addAction(AddRequest $request, StatusLangService $service): GetResponse
	{
		$dto = $request->fields->convertToDto(RequiredGroup::Add->value);
		if (!$dto instanceof LangDto)
		{
			throw new RequiredFieldInRequestException('fields');
		}

		$data = $this->requireResultData($service->add($dto));

		return new GetResponse($this->getDtoMapper()->mapOne($data['item']));
	}

	/**
	 * One row by its key: a filter of anything else would turn a mistyped condition into the
	 * removal of names the statuses of the portal are shown by.
	 */
	public function deleteAction(DeleteRequest $request, StatusLangService $service): DeleteResponse
	{
		if ($request->id !== null)
		{
			throw new InvalidFilterException('id');
		}

		if ($request->filter === null)
		{
			throw new RequiredFieldInRequestException('filter');
		}

		$key = $this->readKey($request->filter);
		if ($key === null)
		{
			throw new InvalidFilterException('filter');
		}

		[$statusId, $lid] = $key;
		$this->requireResultData($service->delete($statusId, $lid));

		return new DeleteResponse(true);
	}

	public function getLanguagesAction(StatusLangService $service): ArrayResponse
	{
		$data = $this->requireResultData($service->getLanguages());

		return new ArrayResponse([
			'languages' => $data['languages'] ?? [],
		]);
	}

	/**
	 * The key named by a filter of exactly two equalities, one on `statusId` and one on `lid`, in a
	 * plain conjunction. The platform wraps every condition of a list into a group of its own; such a
	 * group of one condition is read as the condition, any other group is refused.
	 *
	 * @return array{0: string, 1: string}|null
	 */
	private function readKey(FilterStructure $filter): ?array
	{
		if (!$this->isPlainConjunction($filter))
		{
			return null;
		}

		$key = [];
		foreach ($filter->getConditions() as $item)
		{
			$condition = $this->unwrapCondition($item);
			if ($condition === null || $condition->getOperator() !== Operator::Equal)
			{
				return null;
			}

			$field = $condition->getLeftOperand();
			$value = $condition->getRightOperand();
			if (
				!is_string($field)
				|| !in_array($field, self::KEY_FIELDS, true)
				|| isset($key[$field])
				|| !is_string($value)
				|| trim($value) === ''
			)
			{
				return null;
			}

			$key[$field] = $value;
		}

		if (count($key) !== count(self::KEY_FIELDS))
		{
			return null;
		}

		return [$key['statusId'], $key['lid']];
	}

	private function unwrapCondition(mixed $item): ?Condition
	{
		if ($item instanceof Condition)
		{
			return $item;
		}

		if (!$item instanceof FilterStructure || !$this->isPlainConjunction($item))
		{
			return null;
		}

		$conditions = $item->getConditions();
		if (count($conditions) !== 1 || !$conditions[0] instanceof Condition)
		{
			return null;
		}

		return $conditions[0];
	}

	private function isPlainConjunction(FilterStructure $filter): bool
	{
		return !$filter->isNegative() && $filter->logic() === Logic::And;
	}
}
