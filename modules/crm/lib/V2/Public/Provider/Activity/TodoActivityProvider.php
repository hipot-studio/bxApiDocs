<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Public\Provider\Activity;

use Bitrix\Crm\Activity\Provider\ToDo\ToDo;
use Bitrix\Crm\V2\Internal\Entity\Activity\Activity;
use Bitrix\Crm\V2\Internal\Service\Activity\Todo\TodoSectionReader;
use Bitrix\Crm\V2\Public\Provider\Activity\Param\ActivityListFilter;
use Bitrix\Crm\V2\Public\Provider\Activity\Param\ActivityListSort;
use Bitrix\Main\ArgumentException;
use Bitrix\Main\Error;
use Bitrix\Main\ORM\Query\Filter\ConditionTree;
use Bitrix\Main\Provider\Params\Pager;
use Bitrix\Main\Result;

/**
 * Read-side boundary of the to-dos for REST: {@see ActivityProvider} in the context of an entity, narrowed to the
 * activities of the to-do provider, with the section of a to-do beside each of them.
 *
 * The answer is the one of {@see ActivityProvider} - {@see ActivityProvider::DATA_ACTIVITY},
 * {@see ActivityProvider::DATA_FILES}, {@see ActivityProvider::DATA_ITEMS} and the one error
 * {@see ActivityProvider::ERROR_NOT_FOUND} - with the section under {@see DATA_SECTION}: a
 * {@see \Bitrix\Crm\V2\Internal\Entity\Activity\Activity}-side internal model, as the rest of the payload, and null
 * where the select names no field of it.
 *
 * An activity of another provider is not found: the list narrows its statement to the to-dos, so another provider
 * neither shortens a page nor shifts the offset, and the rights are those of {@see ActivityProvider}.
 */
final class TodoActivityProvider
{
	/** Result data key: the {@see \Bitrix\Crm\V2\Internal\Service\Activity\Todo\TodoSection} of the to-do. */
	public const DATA_SECTION = 'todo';

	/** The published fields of the section: a select naming none of them reads no section. */
	public const SECTION_FIELDS = [
		'colorId',
		'pingOffsets',
		'clients',
		'address',
		'link',
		'calendar',
		'calendarEventId',
		'isOverlappingEvent',
	];

	private readonly ActivityProvider $activityProvider;

	private readonly TodoSectionReader $sectionReader;

	public function __construct(
		private readonly int $userId,
	)
	{
		$this->activityProvider = new ActivityProvider($userId);
		$this->sectionReader = new TodoSectionReader();
	}

	/**
	 * A to-do by its id, as {@see ActivityProvider::getByIdInContext()} reads it, with its section.
	 *
	 * @param int $entityTypeId the type the caller reads in, a trusted one: it is not validated here.
	 * @param string[] $select as {@see ActivityProvider::getByIdInContext()} takes it, and the fields of the section.
	 */
	public function getInContext(int $id, int $entityTypeId, array $select = []): Result
	{
		$reading = $this->activityProvider->getByIdInContext($id, $entityTypeId, $select);
		if (!$reading->isSuccess())
		{
			return $reading;
		}

		$data = $reading->getData();
		/** @var Activity $activity */
		$activity = $data[ActivityProvider::DATA_ACTIVITY];
		if ($activity->getProviderId() !== ToDo::PROVIDER_ID)
		{
			return self::notFound();
		}

		$data[self::DATA_SECTION] = self::isSectionSelected($select)
			? ($this->sectionReader->readMany($this->userId, $activity)[(int)$activity->getId()] ?? null)
			: null
		;

		return (new Result())->setData($data);
	}

	/**
	 * A page of the to-dos bound to the parent, as {@see ActivityProvider::getListInContext()} reads it: the
	 * conditions of the filter are joined by AND with the to-do provider before the statement is paged.
	 *
	 * @param int $entityTypeId the type of the parent, a trusted one: it is not validated here.
	 * @param string[] $select as {@see getInContext()} takes it
	 * @throws ArgumentException as {@see ActivityProvider::getListInContext()} throws it.
	 */
	public function listInContext(
		int $entityTypeId,
		int $ownerId,
		ActivityListFilter $filter,
		ActivityListSort $sort,
		Pager $pager,
		array $select = [],
	): Result
	{
		$conditions = new ConditionTree();
		$callerConditions = $filter->getConditions();
		if ($callerConditions->hasConditions())
		{
			$conditions->where($callerConditions);
		}
		$conditions->where(Activity::providerId, ToDo::PROVIDER_ID);

		$reading = $this->activityProvider->getListInContext(
			$entityTypeId,
			$ownerId,
			new ActivityListFilter($filter->getBindingEntityTypeId(), $filter->getBindingEntityId(), $conditions),
			$sort,
			$pager,
			$select,
		);
		if (!$reading->isSuccess())
		{
			return $reading;
		}

		$items = $reading->getData()[ActivityProvider::DATA_ITEMS];
		$sections = self::isSectionSelected($select)
			? $this->sectionReader->readMany(
				$this->userId,
				...array_map(static fn(array $item): Activity => $item[ActivityProvider::DATA_ACTIVITY], $items),
			)
			: []
		;
		foreach ($items as &$item)
		{
			$item[self::DATA_SECTION] = $sections[(int)$item[ActivityProvider::DATA_ACTIVITY]->getId()] ?? null;
		}
		unset($item);

		return (new Result())->setData([ActivityProvider::DATA_ITEMS => $items]);
	}

	/**
	 * @param string[] $select
	 */
	private static function isSectionSelected(array $select): bool
	{
		return $select === [] || array_intersect($select, self::SECTION_FIELDS) !== [];
	}

	private static function notFound(): Result
	{
		return (new Result())->addError(
			new Error(ActivityProvider::MESSAGE_NOT_FOUND, ActivityProvider::ERROR_NOT_FOUND),
		);
	}
}
