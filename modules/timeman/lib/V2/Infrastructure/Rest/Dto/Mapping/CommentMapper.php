<?php

declare(strict_types=1);

namespace Bitrix\Timeman\V2\Infrastructure\Rest\Dto\Mapping;

use Bitrix\Main\ArgumentException;
use Bitrix\Main\DB\Order;
use Bitrix\Main\Provider\Params\Pager;
use Bitrix\Main\Type\DateTime;
use Bitrix\Rest\V3\Dto\Dto;
use Bitrix\Rest\V3\Dto\DtoCollection;
use Bitrix\Rest\V3\Exception\InvalidFilterException;
use Bitrix\Rest\V3\Exception\InvalidOrderException;
use Bitrix\Rest\V3\Exception\Validation\RequiredFieldsInRequestFilterPropertyException;
use Bitrix\Rest\V3\Interaction\Request\ListRequest;
use Bitrix\Rest\V3\Structure\Filtering\Condition;
use Bitrix\Rest\V3\Structure\Filtering\Expressions\Expression;
use Bitrix\Rest\V3\Structure\Filtering\FilterStructure;
use Bitrix\Rest\V3\Structure\Filtering\Logic;
use Bitrix\Rest\V3\Structure\Filtering\Operator;
use Bitrix\Rest\V3\Structure\Ordering\OrderStructure;
use Bitrix\Rest\V3\Structure\PaginationStructure;
use Bitrix\Timeman\V2\Public\Dto\Comment\Comment;
use Bitrix\Timeman\V2\Public\Dto\Comment\CommentCollection;
use Bitrix\Timeman\V2\Public\Dto\Comment\CommentField;

/**
 * The request and the items of the methods of comments, the ones to reports and to workday records alike. The filter
 * names the parents of the comments by one field and nothing else: a parent by "=" or a list of them by "in". The
 * relation of comments asks the method so for the comments of a whole page of parents, with no pagination: a list
 * holds as many parents as a page does, and no pagination means every comment of the parents.
 */
final class CommentMapper
{
	private const MAX_PARENT_IDS = PaginationStructure::MAX_LIMIT;
	private const ORDER_FIELD = 'id';
	private const GROUP_KEYS = ['type', 'logic', 'conditions', 'negative'];
	private const TEXT_FIELDS = ['text' => CommentField::Text, 'textPlain' => CommentField::TextPlain];

	/**
	 * The fields are the texts the select names, null for every field when the select names none.
	 *
	 * @return array{ids: list<int>, order: Order, pager: ?Pager, fields: list<CommentField>|null}
	 * @throws ArgumentException
	 * @throws InvalidFilterException
	 * @throws InvalidOrderException
	 * @throws RequiredFieldsInRequestFilterPropertyException
	 */
	public function mapQuery(ListRequest $request, string $parentField): array
	{
		$parentIds = null;
		foreach ($this->getConditions($request->filter) as $condition)
		{
			$field = (string)$condition->getLeftOperand();
			if ($field !== $parentField)
			{
				throw new InvalidFilterException("Field \"{$field}\" is not supported in the filter.");
			}

			if ($parentIds !== null)
			{
				throw new InvalidFilterException("filter.{$parentField} accepts a single condition.");
			}

			$parentIds = $this->mapParentIds($condition, $parentField);
		}

		if ($parentIds === null)
		{
			// The answer of #[FilterRequired], which counts equalities only and so cannot require a list
			throw new RequiredFieldsInRequestFilterPropertyException('filter', [$parentField]);
		}

		$pager = $request->pagination !== null
			? new Pager($request->pagination->getLimit(), $request->pagination->getOffset())
			: null;

		return [
			'ids' => $parentIds,
			'order' => $this->mapOrder($request->order),
			'pager' => $pager,
			'fields' => $this->mapTextFields($request),
		];
	}

	/**
	 * Fills the fields of the select, every field when there is none; the parent field takes the entity of the
	 * comment as an integer, the type the relation of comments matches the parent ID by.
	 *
	 * @param class-string<Dto> $dtoClass
	 */
	public function mapCollection(
		CommentCollection $comments,
		string $dtoClass,
		string $parentField,
		?ListRequest $request,
	): DtoCollection
	{
		$result = new DtoCollection($dtoClass);
		$values = $this->getItemValues($request?->select?->getList() ?? [], $parentField);

		foreach ($comments as $comment)
		{
			if (!$comment instanceof Comment)
			{
				continue;
			}

			$dto = $dtoClass::create();
			foreach ($values as $field => $value)
			{
				$dto->{$field} = $value($comment);
			}

			$result->add($dto);
		}

		return $result;
	}

	/**
	 * The values of an item by its fields in their order: the fields of the select, every field when there is none.
	 *
	 * @param string[] $select
	 * @return array<string, \Closure(Comment): mixed>
	 */
	private function getItemValues(array $select, string $parentField): array
	{
		$values = [
			'id' => static fn (Comment $comment): int => $comment->id,
			$parentField => static fn (Comment $comment): int => $comment->entityId,
			'authorId' => static fn (Comment $comment): int => $comment->authorId,
			'text' => static fn (Comment $comment): ?string => $comment->text,
			'textPlain' => static fn (Comment $comment): ?string => $comment->textPlain,
			'createdAt' => static fn (Comment $comment): ?DateTime => (
				$comment->createdAt > 0 ? DateTime::createFromTimestamp($comment->createdAt) : null
			),
		];

		return $select === [] ? $values : array_intersect_key($values, array_flip($select));
	}

	/**
	 * @return list<CommentField>|null
	 */
	private function mapTextFields(ListRequest $request): ?array
	{
		$select = $request->select?->getList() ?? [];

		return $select === [] ? null : array_values(array_intersect_key(self::TEXT_FIELDS, array_flip($select)));
	}

	/**
	 * @return list<Condition>
	 * @throws InvalidFilterException
	 */
	private function getConditions(?FilterStructure $filter): array
	{
		if ($filter === null)
		{
			return [];
		}

		if ($filter->logic() !== Logic::And || $filter->isNegative())
		{
			throw new InvalidFilterException($filter->getList());
		}

		$conditions = [];
		foreach ($filter->getConditions() as $item)
		{
			$condition = $item instanceof FilterStructure ? $this->unwrapCondition($item) : $item;
			if (!is_string($condition->getLeftOperand()) || $condition->getRightOperand() instanceof Expression)
			{
				throw new InvalidFilterException('Expressions are not supported in the filter.');
			}

			$conditions[] = $condition;
		}

		return $conditions;
	}

	/**
	 * An item of a filter list comes as a structure of one condition, while the relation sends the condition
	 * itself. A structure of its own logic, negation or of several items is a nested group.
	 *
	 * @throws InvalidFilterException
	 */
	private function unwrapCondition(FilterStructure $filter): Condition
	{
		$items = $filter->getConditions();
		$isGroup = (
			$filter->logic() !== Logic::And
			|| $filter->isNegative()
			|| count($items) !== 1
			|| array_intersect_key($filter->getList(), array_flip(self::GROUP_KEYS)) !== []
		);
		if ($isGroup)
		{
			throw new InvalidFilterException($filter->getList());
		}

		$item = $items[0];

		return $item instanceof FilterStructure ? $this->unwrapCondition($item) : $item;
	}

	/**
	 * @return list<int>
	 * @throws InvalidFilterException
	 */
	private function mapParentIds(Condition $condition, string $parentField): array
	{
		$value = $condition->getRightOperand();
		$values = match ($condition->getOperator())
		{
			Operator::Equal => is_array($value) ? null : [$value],
			Operator::In => is_array($value) ? array_values($value) : null,
			default => null,
		};

		if ($values === null)
		{
			throw new InvalidFilterException(
				"filter.{$parentField} accepts a value with the \"=\" operator or a list with the \"in\" operator.",
			);
		}

		if ($values === [] || count($values) > self::MAX_PARENT_IDS)
		{
			throw new InvalidFilterException(
				"filter.{$parentField} accepts from 1 to " . self::MAX_PARENT_IDS . ' values.',
			);
		}

		$parentIds = [];
		foreach ($values as $parentId)
		{
			if (!is_int($parentId))
			{
				throw new InvalidFilterException("filter.{$parentField} accepts integer values only.");
			}

			$parentIds[$parentId] = $parentId;
		}

		return array_values($parentIds);
	}

	/**
	 * @throws InvalidOrderException
	 */
	private function mapOrder(?OrderStructure $order): Order
	{
		$result = Order::Asc;
		foreach ($order?->getItems() ?? [] as $item)
		{
			if ($item->getProperty() !== self::ORDER_FIELD)
			{
				throw new InvalidOrderException($order?->getList());
			}

			$result = $item->getOrder();
		}

		return $result;
	}
}
