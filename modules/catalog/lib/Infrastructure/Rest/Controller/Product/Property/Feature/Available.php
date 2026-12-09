<?php

declare(strict_types=1);

namespace Bitrix\Catalog\Infrastructure\Rest\Controller\Product\Property\Feature;

use Bitrix\Catalog\Infrastructure\Rest\Controller\AbstractController;
use Bitrix\Catalog\Infrastructure\Rest\Dto\ProductPropertyAvailableFeatureDto;
use Bitrix\Catalog\Infrastructure\Rest\Request\ProductPropertyAvailableFeature\ListRequest;
use Bitrix\Catalog\Internal\Service\Rest\ProductPropertyFeatureService;
use Bitrix\Rest\V3\Attribute\DtoType;
use Bitrix\Rest\V3\Exception\Validation\RequiredFieldsInRequestFilterPropertyException;
use Bitrix\Rest\V3\Interaction\Response\ListResponse;
use Bitrix\Rest\V3\Structure\Filtering\Condition;
use Bitrix\Rest\V3\Structure\Filtering\Expressions\ColumnExpression;
use Bitrix\Rest\V3\Structure\Filtering\FilterStructure;
use Bitrix\Rest\V3\Structure\Filtering\Logic;
use Bitrix\Rest\V3\Structure\Filtering\Operator;

/**
 * Read-only reference book of the features a product property may be given.
 *
 * The list is built by the iblock domain from the property description, so it carries neither row
 * ids nor the current state of the features.
 */
#[DtoType(ProductPropertyAvailableFeatureDto::class)]
class Available extends AbstractController
{
	public function listAction(ListRequest $request, ProductPropertyFeatureService $service): ListResponse
	{
		$data = $this->requireResultData($service->availableList(
			$this->resolvePropertyId($request->filter),
			$request->pagination,
		));

		return new ListResponse(
			$this->getDtoMapper()->mapCollection($data['items'], $request->select?->getList() ?? []),
		);
	}

	/**
	 * The only supported filter is `propertyId` compared with one plain value. Anything else is
	 * reported as the missing required filter field: the book has no other way of being addressed.
	 */
	private function resolvePropertyId(?FilterStructure $filter): int
	{
		$condition = $filter === null ? null : $this->unwrapSingleCondition($filter);
		if (
			$condition === null
			|| $this->resolveFieldName($condition->getLeftOperand()) !== 'propertyId'
			|| $condition->getOperator() !== Operator::Equal
			|| !is_scalar($condition->getRightOperand())
		)
		{
			throw new RequiredFieldsInRequestFilterPropertyException('filter', ['propertyId']);
		}

		return (int)$condition->getRightOperand();
	}

	/**
	 * The transport accepts an expression as an operand. A column expression names a resource field
	 * and reads exactly as that field; any other expression names no field at all.
	 */
	private function resolveFieldName(mixed $operand): ?string
	{
		if (is_string($operand))
		{
			return $operand;
		}

		if ($operand instanceof ColumnExpression)
		{
			return $operand->getProperty();
		}

		return null;
	}

	/**
	 * The book is addressed by one plain equality. An OR group, a negation or a second condition
	 * is not a narrowing of the request but a different request, so it is rejected instead of
	 * being silently reduced to the equality inside it.
	 */
	private function unwrapSingleCondition(FilterStructure $filter): ?Condition
	{
		if ($filter->isNegative() || $filter->logic() !== Logic::And)
		{
			return null;
		}

		$conditions = $filter->getConditions();
		if (count($conditions) !== 1)
		{
			return null;
		}

		$condition = $conditions[0];
		if ($condition instanceof FilterStructure)
		{
			return $this->unwrapSingleCondition($condition);
		}

		return $condition instanceof Condition ? $condition : null;
	}
}
