<?php

declare(strict_types=1);

namespace Bitrix\Timeman\V2\Public\Provider;

use Bitrix\Main\Loader;
use Bitrix\Main\ORM\Fields\Relations\Reference;
use Bitrix\Main\ORM\Objectify\EntityObject;
use Bitrix\Main\ORM\Query\Join;
use Bitrix\Main\ORM\Query\Query;
use Bitrix\Main\UserTable;
use Bitrix\Timeman\Integration\Humanresources\SubordinateAccessUsersResolver;
use Bitrix\Timeman\Model\Worktime\Record\WorktimeRecord;
use Bitrix\Timeman\Repository\Query\RealUserFilter;
use Bitrix\Timeman\V2\Internal\Model\RecordStartTable;
use Bitrix\Timeman\V2\Internal\Repository\RecordStartRepository;
use Bitrix\Timeman\V2\Public\Event\OnBeforeWorkdayStartEvent;

class RecordStartDisplayProvider
{
	public function __construct(private readonly RecordStartRepository $repository = new RecordStartRepository())
	{
	}

	public static function addToRecordQuery(Query $query): void
	{
		$query
			->registerRuntimeField(
				(new Reference('START_METADATA', RecordStartTable::class, Join::on('this.ID', 'ref.RECORD_ID')))
					->configureJoinType(Join::TYPE_LEFT),
			)
			->addSelect('START_METADATA.ID')
			->addSelect('START_METADATA.USER_ID')
			->addSelect('START_METADATA.IS_AUTO_START')
			->addSelect('START_METADATA.LOCATION_STATUS')
		;
	}

	/**
	 * @param list<WorktimeRecord> $records records selected with addToRecordQuery that the viewer may read
	 * @return array<int, array{isAutoStart: bool, locationStatus: ?string}>
	 */
	public function getFromReadableJoinedRecords(array $records, int $viewerUserId): array
	{
		if ($viewerUserId <= 0)
		{
			return [];
		}

		$ownerIdByRecordId = [];
		$startByRecordId = [];
		foreach ($records as $record)
		{
			/** @var EntityObject|null $start */
			$start = $record->get('START_METADATA');
			if ($start === null)
			{
				continue;
			}

			$recordId = (int)$record->getId();
			$ownerIdByRecordId[$recordId] = (int)$record->get('USER_ID');
			$startByRecordId[$recordId] = [
				'userId' => (int)$start->get('USER_ID'),
				'isAutoStart' => $start->get('IS_AUTO_START') === 'Y',
				'locationStatus' => $start->get('LOCATION_STATUS'),
			];
		}

		return $this->filterForViewer($ownerIdByRecordId, $startByRecordId, $viewerUserId);
	}

	/**
	 * @param array<int, int> $ownerIdByRecordId the actual owners of records the viewer may read
	 * @param int $viewerUserId the authenticated viewer from the server context
	 * @return array<int, array{isAutoStart: bool, locationStatus: ?string}>
	 */
	public function getByReadableRecords(array $ownerIdByRecordId, int $viewerUserId): array
	{
		if ($viewerUserId <= 0 || $ownerIdByRecordId === [])
		{
			return [];
		}

		return $this->filterForViewer(
			$ownerIdByRecordId,
			$this->repository->findByRecordIds(array_keys($ownerIdByRecordId)),
			$viewerUserId,
		);
	}

	/**
	 * @param array<int, int> $ownerIdByRecordId
	 * @param array<int, array{userId: int, isAutoStart: bool, locationStatus: ?string}> $startByRecordId
	 * @return array<int, array{isAutoStart: bool, locationStatus: ?string}>
	 */
	private function filterForViewer(array $ownerIdByRecordId, array $startByRecordId, int $viewerUserId): array
	{
		$result = [];
		$candidateOwners = [];
		foreach ($startByRecordId as $recordId => $start)
		{
			$ownerId = $ownerIdByRecordId[$recordId] ?? 0;
			if ($ownerId <= 0 || $ownerId !== $start['userId'])
			{
				continue;
			}

			$status = $start['locationStatus'];
			if ($ownerId === $viewerUserId || !in_array($status, [
				OnBeforeWorkdayStartEvent::LOCATION_STATUS_DENIED,
				OnBeforeWorkdayStartEvent::LOCATION_STATUS_UNKNOWN,
			], true))
			{
				$status = null;
			}
			else
			{
				$candidateOwners[$ownerId] = true;
			}

			$result[$recordId] = ['isAutoStart' => $start['isAutoStart'], 'locationStatus' => $status];
		}

		if ($candidateOwners === [])
		{
			return $result;
		}

		$ownerIds = array_keys($candidateOwners);
		$subordinateIds = array_fill_keys(array_merge(
			$this->getLegacySubordinateUserIds($viewerUserId, $ownerIds),
			$this->getStructureSubordinateUserIds($viewerUserId, $ownerIds),
		), true);
		foreach ($result as $recordId => $start)
		{
			if ($start['locationStatus'] !== null && !isset($subordinateIds[$ownerIdByRecordId[$recordId]]))
			{
				$result[$recordId]['locationStatus'] = null;
			}
		}

		return $result;
	}

	/**
	 * @param list<int> $ownerIds
	 * @return list<int>
	 */
	protected function getLegacySubordinateUserIds(int $viewerUserId, array $ownerIds): array
	{
		$cachedIds = \CTimeMan::getCachedLegacyReadSubordinateIds($viewerUserId);
		if ($cachedIds !== null)
		{
			return array_values(array_intersect($ownerIds, $cachedIds));
		}

		if (!Loader::includeModule('intranet'))
		{
			return [];
		}

		$accessSettings = \CTimeMan::GetAccessSettings();
		$includeChildDepartments = (int)($accessSettings['READ']['HEAD'] ?? 0) === 1;
		// @phpstan-ignore argument.type (the legacy API accepts an explicit user ID as well as null)
		$departments = \CIntranetUtils::GetSubordinateDepartments($viewerUserId, $includeChildDepartments);
		if ($departments === [])
		{
			return [];
		}

		$query = UserTable::query()
			->setSelect(['ID'])
			->whereIn('ID', $ownerIds)
			->where('ACTIVE', 'Y')
			->whereIn('UF_DEPARTMENT', $departments)
			->disableDataDoubling()
		;

		$ids = [];
		foreach (RealUserFilter::applyToUserQuery($query)->fetchAll() as $row)
		{
			$ids[] = (int)$row['ID'];
		}

		return $ids;
	}

	/**
	 * @param list<int> $ownerIds
	 * @return list<int>
	 */
	protected function getStructureSubordinateUserIds(int $viewerUserId, array $ownerIds): array
	{
		$ids = (new SubordinateAccessUsersResolver())->getSubordinateAccessUsers($viewerUserId, $ownerIds);

		return array_values(array_filter($ids, is_int(...)));
	}
}
