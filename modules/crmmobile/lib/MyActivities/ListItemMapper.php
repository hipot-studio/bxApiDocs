<?php

declare(strict_types=1);

namespace Bitrix\CrmMobile\MyActivities;

use Bitrix\Crm\Activity\Provider\Tasks\Task;
use Bitrix\Main\Type\DateTime;
use Bitrix\Mobile\Provider\UserRepository;

/**
 * Turns activity rows into items of the JN list.
 */
final class ListItemMapper
{
	/** @var \Closure(int $typeId, int[] $ids): array<int, string> */
	private \Closure $ownerTitlesLoader;
	/** @var \Closure(int[] $ids): array<int, array{id: int, name: string, avatarUrl: string}> */
	private \Closure $responsiblesLoader;

	/**
	 * Without the complete access no item of mapList() can be completed.
	 */
	public function __construct(
		?\Closure $ownerTitlesLoader = null,
		?\Closure $responsiblesLoader = null,
		private readonly ?ActivityCompleteAccess $completeAccess = null,
	)
	{
		$this->ownerTitlesLoader = $ownerTitlesLoader ?? self::loadOwnerTitles(...);
		$this->responsiblesLoader = $responsiblesLoader ?? self::loadResponsibles(...);
	}

	/**
	 * @return ActivityListItem[]
	 */
	public function map(array $rows): array
	{
		$ownerTitles = $this->loadOwners($rows);

		$items = [];
		foreach ($rows as $row)
		{
			$items[] = $this->mapRow($row, $ownerTitles);
		}

		return $items;
	}

	/**
	 * Items of a list page: the responsible users of the page are loaded at once.
	 *
	 * @return ActivityListPageItem[]
	 */
	public function mapList(array $rows): array
	{
		$rows = array_values($rows);
		$responsibles = $this->loadResponsiblesOf($rows);
		$canComplete = $this->completeAccess?->canCompleteRows($rows) ?? [];

		$ownerTitles = $this->loadOwners($rows);

		$items = [];
		foreach ($rows as $index => $row)
		{
			$text = ActivityTitle::withPreview($row);
			$items[] = new ActivityListPageItem(
				item: $this->mapRow($row, $ownerTitles, $text),
				descriptionPreview: $text['descriptionPreview'],
				responsible: $responsibles[(int)($row['RESPONSIBLE_ID'] ?? 0)] ?? null,
				canComplete: $canComplete[$index] ?? false,
			);
		}

		return $items;
	}

	/**
	 * @param array{title: string, descriptionPreview: string}|null $text the title is taken from it when given
	 */
	private function mapRow(array $row, array $ownerTitles, ?array $text = null): ActivityListItem
	{
		$typeId = (int)($row['TYPE_ID'] ?? 0);
		$providerId = (string)($row['PROVIDER_ID'] ?? '');
		$associatedEntityId = (int)($row['ASSOCIATED_ENTITY_ID'] ?? 0);
		$isTask = $typeId === \CCrmActivityType::Task || $providerId === Task::getId();

		$ownerTypeId = (int)($row['OWNER_TYPE_ID'] ?? 0);
		$ownerId = (int)($row['OWNER_ID'] ?? 0);
		$ownerTitle = $ownerTitles[$ownerTypeId][$ownerId] ?? null;

		return new ActivityListItem(
			id: (int)$row['ID'],
			typeId: $typeId,
			providerId: $providerId,
			direction: (int)($row['DIRECTION'] ?? 0),
			subject: (string)($row['SUBJECT'] ?? ''),
			title: $text['title'] ?? ActivityTitle::fromRow($row),
			deadline: self::toTimestamp($row['DEADLINE'] ?? null),
			isImportant: (int)($row['PRIORITY'] ?? 0) === \CCrmActivityPriority::High,
			isCompleted: ($row['COMPLETED'] ?? 'N') === 'Y',
			taskId: ($isTask && $associatedEntityId > 0) ? $associatedEntityId : null,
			owner: $ownerTitle === null
				? null
				: ['typeId' => $ownerTypeId, 'id' => $ownerId, 'title' => $ownerTitle],
		);
	}

	/**
	 * Converts a date of an activity row to a timestamp. An empty date is stored as the max database date,
	 * it is given as null ("no deadline").
	 */
	public static function toTimestamp(mixed $value): ?int
	{
		if (!is_string($value) || $value === '' || \CCrmDateTimeHelper::IsMaxDatabaseDate($value))
		{
			return null;
		}

		return DateTime::createFromUserTime($value)->getTimestamp();
	}

	/**
	 * @return array<int, array<int, string>> titles by owner type and id
	 */
	private function loadOwners(array $rows): array
	{
		$idsByType = [];
		foreach ($rows as $row)
		{
			$ownerTypeId = (int)($row['OWNER_TYPE_ID'] ?? 0);
			$ownerId = (int)($row['OWNER_ID'] ?? 0);
			if ($ownerTypeId > 0 && $ownerId > 0)
			{
				$idsByType[$ownerTypeId][$ownerId] = $ownerId;
			}
		}

		$titles = [];
		foreach ($idsByType as $ownerTypeId => $ids)
		{
			$titles[$ownerTypeId] = ($this->ownerTitlesLoader)($ownerTypeId, array_values($ids));
		}

		return $titles;
	}

	/**
	 * Titles of the owners the current user can read; unavailable and deleted owners are absent.
	 */
	private static function loadOwnerTitles(int $typeId, array $ids): array
	{
		$infos = array_fill_keys($ids, []);
		\CCrmOwnerType::PrepareEntityInfoBatch($typeId, $infos, true);

		$titles = [];
		foreach ($infos as $id => $info)
		{
			if (isset($info['TITLE']))
			{
				$titles[(int)$id] = (string)$info['TITLE'];
			}
		}

		return $titles;
	}

	/**
	 * @return array<int, array{id: int, name: string, avatarUrl: string}> by user id
	 */
	private function loadResponsiblesOf(array $rows): array
	{
		$ids = [];
		foreach ($rows as $row)
		{
			$id = (int)($row['RESPONSIBLE_ID'] ?? 0);
			if ($id > 0)
			{
				$ids[$id] = $id;
			}
		}

		return empty($ids) ? [] : ($this->responsiblesLoader)(array_values($ids));
	}

	/**
	 * The same shape as the responsible of the view (ActivityViewQuery).
	 *
	 * @param int[] $ids
	 */
	private static function loadResponsibles(array $ids): array
	{
		$responsibles = [];
		foreach (UserRepository::getByIds($ids) as $user)
		{
			$responsibles[(int)$user->id] = [
				'id' => (int)$user->id,
				'name' => (string)$user->fullName,
				'avatarUrl' => (string)$user->avatarSize100,
			];
		}

		return $responsibles;
	}
}
