<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Internal\Service\Summary;

use Bitrix\Crm\Activity\Provider\Call;
use Bitrix\Crm\Activity\Provider\Email;
use Bitrix\Crm\V2\Internal\Entity\SystemField\NameDictionary;
use Bitrix\Crm\V2\Internal\Service\Activity\Read\FormActivityConcealment;
use Bitrix\Crm\V2\Internal\Service\SystemField\LegacyHistoryGuard;
use Bitrix\Crm\V2\Internal\Service\SystemField\LegacySurfaceGuard;
use Bitrix\Crm\V2\Public\EntityType;
use CCrmOwnerType;

/**
 * What the system fields closed to the reader of a summary take out of it - the reader is the user the summary
 * is collected for, never the user of the hit: a summary is collected in the background on behalf of the one who
 * asked for it.
 *
 * - A deal whose client field holding the client of the summary is closed to the reader in its pipeline tells
 *   nothing of its bond to that client: it is no deal of the client for him.
 * - A field closed in the pipeline of a record is left out of the record, the way a closed date is shown empty.
 * - A letter and a call of a record whose client is closed to the reader keep no content for him.
 *
 * Nothing is read for an administrator and on a portal without settings; the rules are read once per entity type.
 *
 * @internal
 */
final class SummaryConcealment
{
	private ?bool $mayClose = null;
	private ?FormActivityConcealment $activities = null;

	/** @var array<int, array<int, array<string, true>>> the entity type => the pipeline => the closed names */
	private array $namesByCategory = [];

	private readonly LegacyHistoryGuard $guard;
	private readonly LegacySurfaceGuard $surfaceGuard;

	public function __construct(
		private readonly int $readerId,
		?LegacyHistoryGuard $guard = null,
		?LegacySurfaceGuard $surfaceGuard = null,
	)
	{
		$this->guard = $guard ?? new LegacyHistoryGuard();
		$this->surfaceGuard = $surfaceGuard ?? new LegacySurfaceGuard();
	}

	public function mayClose(): bool
	{
		return $this->mayClose ??= $this->guard->mayCloseAnythingTo($this->readerId);
	}

	/**
	 * The canonical names of the fields closed to the reader in the pipeline; a pipeline not known - the union
	 * of every pipeline of the type.
	 *
	 * @return array<string, true>
	 */
	public function closedNames(int $entityTypeId, ?int $categoryId): array
	{
		$byCategory = $this->namesByCategoryOf($entityTypeId);
		if ($byCategory === [])
		{
			return [];
		}

		if ($categoryId !== null && isset($byCategory[$categoryId]))
		{
			return $byCategory[$categoryId];
		}

		$union = [];
		foreach ($byCategory as $names)
		{
			$union += $names;
		}

		return $union;
	}

	/**
	 * The pipelines of deals in which the client field that holds a client of the type is closed to the reader.
	 *
	 * @return list<int>
	 */
	public function closedDealCategoryIdsOfClient(int $clientTypeId): array
	{
		$categoryIds = [];
		foreach ($this->namesByCategoryOf(CCrmOwnerType::Deal) as $categoryId => $names)
		{
			if ($names !== [] && $this->isClientClosed(CCrmOwnerType::Deal, $categoryId, $clientTypeId))
			{
				$categoryIds[] = $categoryId;
			}
		}

		return $categoryIds;
	}

	/**
	 * The pipelines of the type in which the field is closed to the reader.
	 *
	 * @return list<int>
	 */
	public function categoryIdsClosing(int $entityTypeId, string $fieldName): array
	{
		$categoryIds = [];
		foreach ($this->namesByCategoryOf($entityTypeId) as $categoryId => $names)
		{
			if (isset($names[$fieldName]))
			{
				$categoryIds[] = $categoryId;
			}
		}

		return $categoryIds;
	}

	/**
	 * Whether the client field that holds a client of the type is closed to the reader in the pipeline of a record.
	 */
	public function isClientClosed(int $ownerTypeId, ?int $ownerCategoryId, int $clientTypeId): bool
	{
		return $this->mayClose()
			&& $this->guard->isClientClosed($ownerTypeId, $ownerCategoryId, $clientTypeId, $this->readerId)
		;
	}

	/**
	 * The letters and the calls among the activities whose content is closed to the reader
	 * ({@see FormActivityConcealment::closedContentIdsAmong()}).
	 *
	 * @param array<int|string, array<string, mixed>> $activities `ID`, `TYPE_ID` and `PROVIDER_ID` of each
	 * @return array<int, true>
	 */
	public function closedContentIdsAmong(array $activities): array
	{
		return $activities === [] || !$this->mayClose() ? [] : $this->activities()->closedContentIdsAmong($activities);
	}

	/**
	 * The activities of the sources without the calls whose content is closed to the reader: neither their
	 * transcript nor the summary of the last call is told. A call is told by the marks the read gave it.
	 */
	public function withoutClosedCalls(SourceActivities $activities): SourceActivities
	{
		if (!$activities->areRead || $activities->items === [] || !$this->mayClose())
		{
			return $activities;
		}

		$calls = [];
		foreach ($activities->items as $activity)
		{
			if (
				!empty($activity[LastCallSummaryReader::IS_SUMMARY_CANDIDATE])
				|| !empty($activity[LastCallSummaryReader::IS_TRANSCRIPT_ASKED])
			)
			{
				$calls[] = ['ID' => (int)$activity['ID'], 'PROVIDER_ID' => Call::ACTIVITY_PROVIDER_ID];
			}
		}

		$closedIds = $this->closedContentIdsAmong($calls);
		if ($closedIds === [])
		{
			return $activities;
		}

		return SourceActivities::read(
			array_values(array_filter(
				$activities->items,
				static fn (array $activity): bool => !isset($closedIds[(int)$activity['ID']]),
			)),
			$activities->areOlderCallsUnsearched,
		);
	}

	/**
	 * The letters among the records the strategy of the e-mail found whose content is closed to the reader.
	 *
	 * @param int[] $activityIds
	 * @return array<int, true>
	 */
	public function closedLetterIds(array $activityIds): array
	{
		$letters = [];
		foreach ($activityIds as $activityId)
		{
			$letters[] = ['ID' => (int)$activityId, 'PROVIDER_ID' => Email::ACTIVITY_PROVIDER_ID];
		}

		return $this->closedContentIdsAmong($letters);
	}

	/**
	 * The types of the clients closed to the reader in the activities
	 * ({@see FormActivityConcealment::closedClientTypeIdsOfActivities()}).
	 *
	 * @param int[] $activityIds
	 * @return array<int, array<int, true>>
	 */
	public function closedClientTypeIdsOfActivities(array $activityIds): array
	{
		return $activityIds === [] || !$this->mayClose()
			? []
			: $this->activities()->closedClientTypeIdsOfActivities($activityIds)
		;
	}

	/**
	 * @return array<int, array<string, true>>
	 */
	private function namesByCategoryOf(int $entityTypeId): array
	{
		if (!$this->mayClose() || !EntityType::isValid($entityTypeId))
		{
			return [];
		}

		if (!isset($this->namesByCategory[$entityTypeId]))
		{
			$this->namesByCategory[$entityTypeId] = [];
			$byCategory = $this->surfaceGuard->namesByCategory(
				EntityType::fromId($entityTypeId),
				null,
				$this->readerId,
				NameDictionary::Canonical,
			);
			foreach ($byCategory as $categoryId => $names)
			{
				$this->namesByCategory[$entityTypeId][(int)$categoryId] = array_fill_keys($names, true);
			}
		}

		return $this->namesByCategory[$entityTypeId];
	}

	private function activities(): FormActivityConcealment
	{
		return $this->activities ??= new FormActivityConcealment($this->readerId);
	}
}
