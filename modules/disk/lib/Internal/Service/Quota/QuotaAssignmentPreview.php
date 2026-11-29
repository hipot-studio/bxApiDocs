<?php

declare(strict_types=1);

namespace Bitrix\Disk\Internal\Service\Quota;

use Bitrix\Disk\Internal\Entity\UserQuota;
use Bitrix\Disk\Internal\Enum\UsageStatus;
use Bitrix\Disk\Internal\Repository\Interface\UserQuotaRepositoryInterface;
use Bitrix\Main\UserTable;

/**
 * Tells the administrator what assigning one limit to a batch of employees would do before anything is
 * written: who drops out of the batch, whose limit gets replaced and who already takes more than the limit.
 *
 * The used size of an employee without a quota row has never been counted. It is aggregated for the
 * first self::MAX_COUNTED_WITHOUT_QUOTA of them, the rest are reported as unknown, as are the rows a
 * recalculation holds right now: a number the counter itself does not trust is no ground for a warning.
 */
class QuotaAssignmentPreview
{
	private const BYTES_IN_GIGABYTE = 1024 ** 3;

	/** Distinct limits of the batch named in the answer at most; past one the interface says they differ. */
	private const MAX_EXISTING_SIZES = 2;

	public const MAX_COUNTED_WITHOUT_QUOTA = StorageUsageCounter::MAX_GROUPED_AGGREGATION;

	public function __construct(
		private readonly UserQuotaRepositoryInterface $repository,
		private readonly StorageUsageCounter $usageCounter,
	)
	{
	}

	/**
	 * @param int[] $userIds Employees the limit is about to be assigned to.
	 * @param int $quotaGb Limit in whole gigabytes.
	 * @return array{
	 *     activeUserIds: int[],
	 *     excluded: list<array{userId: int, name: string}>,
	 *     existingCount: int,
	 *     existingSizes: int[],
	 *     belowUsageCount: int,
	 *     unknownUsageCount: int,
	 * }
	 */
	public function preview(array $userIds, int $quotaGb): array
	{
		$userIds = array_values(array_unique(array_filter(
			array_map('intval', $userIds),
			static fn(int $userId): bool => $userId > 0,
		)));

		$activeIds = array_fill_keys($this->findActiveUserIds($userIds), true);
		$activeUserIds = [];
		$excludedIds = [];
		foreach ($userIds as $userId)
		{
			if (isset($activeIds[$userId]))
			{
				$activeUserIds[] = $userId;
			}
			else
			{
				$excludedIds[] = $userId;
			}
		}

		$quotas = $this->repository->findByUserIds($activeUserIds);
		$knownUsage = [];
		$unknownUsageCount = 0;
		$withoutQuota = [];
		$existingSizes = [];

		foreach ($activeUserIds as $userId)
		{
			$quota = $quotas[$userId] ?? null;
			if ($quota === null)
			{
				$withoutQuota[] = $userId;

				continue;
			}

			$existingSizes[(int)$quota->getQuotaSize()] = true;

			$usedSize = $this->readKnownUsage($quota);
			if ($usedSize === null)
			{
				$unknownUsageCount++;
			}
			else
			{
				$knownUsage[] = $usedSize;
			}
		}

		$counted = array_slice($withoutQuota, 0, self::MAX_COUNTED_WITHOUT_QUOTA);
		$unknownUsageCount += count($withoutQuota) - count($counted);
		foreach ($this->usageCounter->aggregateVersionsSizes($counted) as $usedSize)
		{
			$knownUsage[] = $usedSize;
		}

		$quotaSize = $quotaGb * self::BYTES_IN_GIGABYTE;
		$belowUsageCount = count(array_filter($knownUsage, static fn(int $usedSize): bool => $usedSize > $quotaSize));

		$existingSizes = array_keys($existingSizes);
		sort($existingSizes, SORT_NUMERIC);

		return [
			'activeUserIds' => $activeUserIds,
			'excluded' => $this->describeExcluded($excludedIds),
			'existingCount' => count($quotas),
			'existingSizes' => array_slice($existingSizes, 0, self::MAX_EXISTING_SIZES),
			'belowUsageCount' => $belowUsageCount,
			'unknownUsageCount' => $unknownUsageCount,
		];
	}

	/**
	 * A row a recalculation holds is about to be overwritten, and a row nobody has counted yet keeps
	 * no size at all: neither of them is a usage to compare the limit against.
	 */
	private function readKnownUsage(UserQuota $quota): ?int
	{
		if ($quota->getUsedSizeStatus() === UsageStatus::Calculating)
		{
			return null;
		}

		return $quota->getUsedSize();
	}

	/**
	 * @param int[] $userIds
	 * @return int[] Employees among them who are active real users of the portal.
	 */
	protected function findActiveUserIds(array $userIds): array
	{
		if ($userIds === [])
		{
			return [];
		}

		$rows = UserTable::query()
			->setSelect(['ID'])
			->whereIn('ID', $userIds)
			->where('ACTIVE', 'Y')
			->where('REAL_USER', 'expr', true)
			->fetchAll()
		;

		return array_map('intval', array_column($rows, 'ID'));
	}

	/**
	 * An employee the portal does not know at all is excluded all the same, with no name to show.
	 *
	 * @param int[] $userIds
	 * @return list<array{userId: int, name: string}>
	 */
	private function describeExcluded(array $userIds): array
	{
		$names = $userIds === [] ? [] : $this->findNames($userIds);

		return array_map(
			static fn(int $userId): array => ['userId' => $userId, 'name' => $names[$userId] ?? ''],
			$userIds,
		);
	}

	/**
	 * @param int[] $userIds
	 * @return array<int, string> Name by the id of the employee, under the name template of the portal.
	 */
	protected function findNames(array $userIds): array
	{
		$rows = UserTable::query()
			->setSelect(['ID', 'NAME', 'LAST_NAME', 'SECOND_NAME', 'EMAIL', 'LOGIN'])
			->whereIn('ID', $userIds)
			->fetchAll()
		;

		$names = [];
		$nameFormat = \CSite::getNameFormat();
		foreach ($rows as $row)
		{
			$names[(int)$row['ID']] = (string)\CUser::formatName($nameFormat, $row, true, false);
		}

		return $names;
	}
}
