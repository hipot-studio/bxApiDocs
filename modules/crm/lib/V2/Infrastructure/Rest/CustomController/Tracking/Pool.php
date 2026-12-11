<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Infrastructure\Rest\CustomController\Tracking;

use Bitrix\Crm\V2\Infrastructure\Rest\Dto\Tracking\PoolItemDto;
use Bitrix\Crm\V2\Infrastructure\Rest\Request\Tracking\PoolValueRequest;
use Bitrix\Crm\V2\Internal\Entity\Tracking\CommunicationKind;
use Bitrix\Crm\V2\Internal\Entity\Tracking\PoolItem;
use Bitrix\Crm\V2\Internal\Service\Tracking\PoolService;
use Bitrix\Crm\V2\Internal\Service\Tracking\TrackingAccess;
use Bitrix\Main\Request;
use Bitrix\Rest\V3\Attribute\DtoType;
use Bitrix\Rest\V3\Attribute\RequiredGroup;
use Bitrix\Rest\V3\Controller\RestController;
use Bitrix\Rest\V3\Dto\DtoCollection;
use Bitrix\Rest\V3\Exception\InvalidFilterException;
use Bitrix\Rest\V3\Interaction\Request\AddRequest;
use Bitrix\Rest\V3\Interaction\Request\ListRequest;
use Bitrix\Rest\V3\Interaction\Response\DeleteResponse;
use Bitrix\Rest\V3\Interaction\Response\GetResponse;
use Bitrix\Rest\V3\Interaction\Response\ListResponse;
use Bitrix\Rest\V3\Structure\Filtering\Condition;
use Bitrix\Rest\V3\Structure\Filtering\FilterStructure;
use Bitrix\Rest\V3\Structure\Filtering\Operator;
use Bitrix\Rest\V3\Structure\PaginationStructure;

/**
 * `crm.tracking.pool.*`: the phone numbers and the emails of the pool of the end-to-end analytics - listed, added
 * and removed one by one, as the screen crm.tracking.pool keeps them.
 *
 * A list is filtered by the kind alone, `[["type", "=", "phone"|"email"]]`; any other filter is refused, and the
 * values come in the order of the pool. A value is removed by its kind and the value itself: a number of a line has
 * no identifier. Every action asks the rights before it reads the input; the refusals reach the client through
 * {@see TranslatesTrackingRefusals}. The tariff of the call tracking limits the distribution, not the pool.
 *
 * The end-to-end analytics has no public API yet, so the actions call `V2\Internal` directly, as {@see Trace}
 * does.
 */
#[DtoType(PoolItemDto::class)]
final class Pool extends RestController
{
	use TranslatesTrackingRefusals;

	private const FILTER_FIELD = 'type';

	public function __construct(
		?Request $request = null,
		private readonly TrackingAccess $access = new TrackingAccess(),
		private readonly PoolService $service = new PoolService(),
	)
	{
		parent::__construct($request);
	}

	/**
	 * The lines of the telephony first, then the own numbers, then the own emails; a filter by the kind keeps one
	 * of them.
	 */
	public function listAction(ListRequest $request): ListResponse
	{
		$userId = $this->getUserId();

		$values = $this->runTracking(0, function () use ($userId, $request): array {
			$this->access->assertCanRead($userId);
			$kind = self::kindOfFilter($request->filter);
			$pagination = $request->pagination ?? PaginationStructure::create([]);

			return $this->service->list($userId, $kind, $pagination->getLimit(), $pagination->getOffset());
		});

		$select = $request->select?->getResponseKeys() ?? [];
		$items = new DtoCollection(PoolItemDto::class);
		foreach ($values as $value)
		{
			$items->add(self::toDto($value, $select));
		}

		return new ListResponse($items);
	}

	/**
	 * A value into the pool; a value the pool has already, a line included, is answered without a write. The answer
	 * is the value as the pool keeps it.
	 */
	public function addAction(AddRequest $request): GetResponse
	{
		$userId = $this->getUserId();

		$item = $this->runTracking(0, function () use ($userId, $request): PoolItem {
			$this->access->assertCanModify($userId);
			/** @var PoolItemDto $dto */
			$dto = $request->fields->convertToDto(RequiredGroup::Add->value);

			return $this->service->add($userId, CommunicationKind::from($dto->type), $dto->value);
		});

		return new GetResponse(self::toDto($item));
	}

	/**
	 * A value out of the pool is removed without a change; a line and a value of an active source are refused.
	 */
	public function removeAction(PoolValueRequest $request): DeleteResponse
	{
		$userId = $this->getUserId();

		$this->runTracking(0, function () use ($userId, $request): void {
			$this->access->assertCanModify($userId);
			$this->service->remove($userId, CommunicationKind::from($request->type), $request->value);
		});

		return new DeleteResponse();
	}

	private function getUserId(): int
	{
		return (int)$this->getCurrentUser()?->getId();
	}

	/**
	 * The kind a filter keeps: the one condition `type = phone|email`, alone or in groups that only wrap it.
	 *
	 * @return CommunicationKind|null null - no filter, every kind
	 * @throws InvalidFilterException any other filter
	 */
	private static function kindOfFilter(?FilterStructure $filter): ?CommunicationKind
	{
		if ($filter === null)
		{
			return null;
		}

		$conditions = self::conditionsOf($filter);
		if ($conditions === [])
		{
			return null;
		}

		$condition = $conditions[0];
		$kind = is_string($condition->getRightOperand())
			? CommunicationKind::tryFrom($condition->getRightOperand())
			: null
		;
		if (
			count($conditions) > 1
			|| $condition->getLeftOperand() !== self::FILTER_FIELD
			|| $condition->getOperator() !== Operator::Equal
			|| $kind === null
		)
		{
			throw new InvalidFilterException($filter->getList());
		}

		return $kind;
	}

	/**
	 * @return list<Condition> the conditions of the filter and of its groups
	 * @throws InvalidFilterException a negated group
	 */
	private static function conditionsOf(FilterStructure $filter): array
	{
		if ($filter->isNegative())
		{
			throw new InvalidFilterException($filter->getList());
		}

		$conditions = [];
		foreach ($filter->getConditions() as $condition)
		{
			if ($condition instanceof FilterStructure)
			{
				array_push($conditions, ...self::conditionsOf($condition));

				continue;
			}

			$conditions[] = $condition;
		}

		return $conditions;
	}

	/**
	 * @param string[] $select the fields to answer; empty answers every field
	 */
	private static function toDto(PoolItem $item, array $select = []): PoolItemDto
	{
		$dto = new PoolItemDto();
		$dto->type = $item->kind->value;
		$dto->value = $item->value;
		$dto->isLine = $item->isLine;
		$dto->isUsed = $item->isUsed;
		if ($select === [])
		{
			return $dto;
		}

		$selected = new PoolItemDto();
		$fields = $dto->getFields();
		foreach ($select as $field)
		{
			if (isset($fields[$field]))
			{
				$selected->{$field} = $dto->{$field};
			}
		}

		return $selected;
	}
}
