<?php

declare(strict_types=1);

namespace Bitrix\Crm\Badge\Type;

use Bitrix\Crm\ActivityTable;
use Bitrix\Crm\Activity\Provider\StaffTrack\Visit;
use Bitrix\Crm\Badge\Badge;
use Bitrix\Crm\Badge\Model\BadgeTable;
use Bitrix\Crm\Badge\SourceIdentifier;
use Bitrix\Crm\Badge\ValueItem;
use Bitrix\Crm\Badge\ValueItemOptions;
use Bitrix\Crm\ItemIdentifier;
use Bitrix\Crm\Service\Container;
use Bitrix\Main\Localization\Loc;
use CCrmOwnerType;

/**
 * Status of an issued delivery visit of the stafftrack module on the deal card.
 *
 * The source is the visit activity. The kanban shows the badge row with the greatest ID, and it must be
 * the row of the visit created last (the greatest visit ID), whichever visit changed its status last.
 * The visit ID is taken and not the activity ID: an activity restored from the recycle bin is added anew
 * with a greater ID, while its visit keeps its own.
 */
class StaffTrackVisitStatus extends Badge
{
	public const PLANNED = 'planned';
	public const DELIVERED = 'delivered';
	public const NOT_DELIVERED = 'not_delivered';

	protected const TYPE = 'stafftrack_visit_status';

	public function getFieldName(): string
	{
		return Loc::getMessage('CRM_BADGE_STAFFTRACK_VISIT_STATUS_FIELD_NAME') ?? '';
	}

	public function getValuesMap(): array
	{
		return [
			new ValueItem(
				self::PLANNED,
				Loc::getMessage('CRM_BADGE_STAFFTRACK_VISIT_STATUS_PLANNED') ?? '',
				ValueItemOptions::TEXT_COLOR_PRIMARY,
				ValueItemOptions::BG_COLOR_PRIMARY,
			),
			new ValueItem(
				self::DELIVERED,
				Loc::getMessage('CRM_BADGE_STAFFTRACK_VISIT_STATUS_DELIVERED') ?? '',
				ValueItemOptions::TEXT_COLOR_SUCCESS,
				ValueItemOptions::BG_COLOR_SUCCESS,
			),
			new ValueItem(
				self::NOT_DELIVERED,
				Loc::getMessage('CRM_BADGE_STAFFTRACK_VISIT_STATUS_NOT_DELIVERED') ?? '',
				ValueItemOptions::TEXT_COLOR_FAILURE,
				ValueItemOptions::BG_COLOR_FAILURE,
			),
		];
	}

	public function getType(): string
	{
		return self::TYPE;
	}

	/**
	 * Sets the status of the visit activity on the deal.
	 *
	 * A value change updates the existing row, so the row keeps its ID and its place in the order. A new
	 * row of a visit takes the greatest ID; the rows of visits created later are written anew after it,
	 * so that the visit created last keeps the greatest ID.
	 */
	public static function put(ItemIdentifier $deal, int $activityId, string $value): void
	{
		// validates the value
		$badge = Container::getInstance()->getBadge(self::TYPE, $value);
		$source = self::createSource($activityId);

		$rows = self::queryRows($deal)
			->where('SOURCE_ENTITY_ID', $activityId)
			->fetchAll()
		;
		if (!empty($rows))
		{
			$row = array_shift($rows);
			foreach ($rows as $duplicate)
			{
				BadgeTable::delete($duplicate['ID']);
			}

			if ($row['VALUE'] !== $value || !empty($rows))
			{
				BadgeTable::update($row['ID'], ['VALUE' => $value]);
				Container::getInstance()->getPullEventsQueue()->onBadgeChange($deal);
			}

			return;
		}

		$badge->bind($deal, $source);

		$otherRows = array_filter(
			self::queryRows($deal)->fetchAll(),
			static fn (array $row): bool => (int)$row['SOURCE_ENTITY_ID'] !== $activityId,
		);
		if (empty($otherRows))
		{
			return;
		}

		$visitIds = self::visitIdsOfActivities(
			array_merge([$activityId], array_map('intval', array_column($otherRows, 'SOURCE_ENTITY_ID'))),
		);
		$orderKey = static fn (int $rowActivityId): int => $visitIds[$rowActivityId] ?? $rowActivityId;
		$ownKey = $orderKey($activityId);

		$laterRows = array_filter(
			$otherRows,
			static fn (array $row): bool => $orderKey((int)$row['SOURCE_ENTITY_ID']) > $ownKey,
		);
		usort(
			$laterRows,
			static fn (array $a, array $b): int => [$orderKey((int)$a['SOURCE_ENTITY_ID']), (int)$a['ID']]
				<=> [$orderKey((int)$b['SOURCE_ENTITY_ID']), (int)$b['ID']],
		);
		foreach ($laterRows as $laterRow)
		{
			$id = $laterRow['ID'];
			unset($laterRow['ID']);

			BadgeTable::delete($id);
			BadgeTable::add($laterRow);
		}
	}

	/**
	 * Removes the status of the visit activity from the deal, whatever its value.
	 */
	public static function remove(ItemIdentifier $deal, int $activityId): void
	{
		BadgeTable::deleteByIdentifiersAndType($deal, self::createSource($activityId), self::TYPE);
		Container::getInstance()->getPullEventsQueue()->onBadgeChange($deal);
	}

	private static function createSource(int $activityId): SourceIdentifier
	{
		return new SourceIdentifier(
			SourceIdentifier::CRM_OWNER_TYPE_PROVIDER,
			CCrmOwnerType::Activity,
			$activityId,
		);
	}

	/**
	 * @param int[] $activityIds
	 * @return array<int, int> activity ID => visit ID, for the visit activities found
	 */
	private static function visitIdsOfActivities(array $activityIds): array
	{
		$rows = ActivityTable::query()
			->setSelect(['ID', 'ASSOCIATED_ENTITY_ID'])
			->whereIn('ID', array_unique($activityIds))
			->where('PROVIDER_ID', Visit::PROVIDER_ID)
			->fetchAll()
		;

		$visitIds = [];
		foreach ($rows as $row)
		{
			if ((int)$row['ASSOCIATED_ENTITY_ID'] > 0)
			{
				$visitIds[(int)$row['ID']] = (int)$row['ASSOCIATED_ENTITY_ID'];
			}
		}

		return $visitIds;
	}

	private static function queryRows(ItemIdentifier $deal): \Bitrix\Main\ORM\Query\Query
	{
		return BadgeTable::query()
			->setSelect(['*'])
			->where('TYPE', self::TYPE)
			->where('ENTITY_TYPE_ID', $deal->getEntityTypeId())
			->where('ENTITY_ID', $deal->getEntityId())
			->where('SOURCE_PROVIDER_ID', SourceIdentifier::CRM_OWNER_TYPE_PROVIDER)
			->where('SOURCE_ENTITY_TYPE_ID', CCrmOwnerType::Activity)
			->setOrder(['ID' => 'ASC'])
		;
	}
}
