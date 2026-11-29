<?php

declare(strict_types=1);

namespace Bitrix\Disk\Internal\Service\Quota;

use Bitrix\Disk\Internal\Entity\UserQuota;
use Bitrix\Disk\Internal\Enum\UsageStatus;
use Bitrix\Disk\Internal\Repository\Interface\UserQuotaAssignmentRepositoryInterface;
use Bitrix\Disk\Internal\Repository\Interface\UserQuotaRepositoryInterface;
use Bitrix\Disk\Internal\Service\Logger\LoggerFactory;
use Bitrix\Main\Application;
use Bitrix\Main\UserTable;
use Throwable;

/**
 * Assigns one limit to a batch of employees and names everybody it was not assigned to, with a reason.
 *
 * The state of the batch is read again rather than taken from the preview the administrator saw: the
 * confirmations are given against that preview, and a limit that appeared or a usage that grew since
 * then is what they did not confirm. Those who pass are written by one statement, so a failure of the
 * write fails all of them alike and leaves the decision to repeat to the administrator.
 *
 * The usage of a fresh row is counted after the response, one employee after another: a count walks
 * the whole personal storage, and a hundred of them would hold the answer for no reason of its own.
 */
class QuotaBatchAssignment
{
	public const FAILURE_EMPLOYEE_UNAVAILABLE = 'EMPLOYEE_UNAVAILABLE';
	public const FAILURE_REPLACE_NOT_CONFIRMED = 'REPLACE_NOT_CONFIRMED';
	public const FAILURE_BELOW_USAGE_NOT_CONFIRMED = 'BELOW_USAGE_NOT_CONFIRMED';
	public const FAILURE_INTERNAL_FAILURE = 'INTERNAL_FAILURE';

	private const BYTES_IN_GIGABYTE = 1024 ** 3;

	protected const LOG_FEATURE = 'disk personal quota assignment';

	public function __construct(
		private readonly UserQuotaRepositoryInterface $repository,
		private readonly UserQuotaAssignmentRepositoryInterface $assignmentRepository,
		private readonly StorageUsageCounter $usageCounter,
	)
	{
	}

	/**
	 * @param int[] $userIds Employees to assign the limit to, answered about in this order.
	 * @param int $quotaGb Limit in whole gigabytes.
	 * @param bool $confirmReplace Whether a limit an employee already has may be replaced.
	 * @param bool $confirmBelowUsage Whether a limit below the counted usage may be assigned.
	 * @return array{assigned: int[], failed: list<array{userId: int, name: string, code: string}>}
	 */
	public function assign(array $userIds, int $quotaGb, bool $confirmReplace, bool $confirmBelowUsage): array
	{
		$userIds = array_values(array_unique(array_filter(
			array_map('intval', $userIds),
			static fn(int $userId): bool => $userId > 0,
		)));
		$quotaSize = $quotaGb * self::BYTES_IN_GIGABYTE;

		$active = array_fill_keys($this->findActiveUserIds($userIds), true);
		$quotas = $this->repository->findByUserIds(array_keys($active));
		$usage = $confirmBelowUsage ? [] : $this->findKnownUsage(array_keys($active), $quotas);

		$failures = [];
		$eligible = [];
		$unchanged = [];
		foreach ($userIds as $userId)
		{
			// The limit is already the one assigned: nothing is replaced or lowered, and nothing written.
			if (isset($active[$userId]) && ($quotas[$userId] ?? null)?->getQuotaSize() === $quotaSize)
			{
				$unchanged[] = $userId;

				continue;
			}

			$code = match (true)
			{
				!isset($active[$userId]) => self::FAILURE_EMPLOYEE_UNAVAILABLE,
				!$confirmReplace && isset($quotas[$userId]) => self::FAILURE_REPLACE_NOT_CONFIRMED,
				!$confirmBelowUsage && ($usage[$userId] ?? 0) > $quotaSize => self::FAILURE_BELOW_USAGE_NOT_CONFIRMED,
				default => null,
			};

			if ($code === null)
			{
				$eligible[] = $userId;
			}
			else
			{
				$failures[$userId] = $code;
			}
		}

		$assigned = $this->write($eligible, $quotaSize, $quotaGb);
		foreach (array_diff($eligible, $assigned) as $userId)
		{
			$failures[$userId] = self::FAILURE_INTERNAL_FAILURE;
		}

		return [
			'assigned' => array_values(array_intersect($userIds, array_merge($unchanged, $assigned))),
			'failed' => $this->describeFailures($userIds, $failures),
		];
	}

	/**
	 * @param int[] $userIds
	 * @return int[] Employees the limit was written to; none of them when the write failed.
	 */
	private function write(array $userIds, int $quotaSize, int $quotaGb): array
	{
		if ($userIds === [])
		{
			return [];
		}

		try
		{
			$newUserIds = $this->assignmentRepository->assignMany($userIds, $quotaSize);
		}
		catch (Throwable $exception)
		{
			$this->logFailure(
				'Personal quotas of users {userIds} were not stored: {exception}',
				['userIds' => implode(',', $userIds), 'quotaGb' => $quotaGb],
				$exception,
			);

			return [];
		}

		$this->scheduleRecalculation($newUserIds);

		return $userIds;
	}

	/**
	 * A used size is known when a row keeps one nobody is recalculating right now, or when it is
	 * aggregated for an employee without a row. An employee whose usage is not known is not held back:
	 * the limit is applied as soon as the recalculation counts them.
	 *
	 * @param int[] $userIds
	 * @param array<int, UserQuota> $quotas
	 * @return array<int, int> Used size in bytes by the employee, for those it is known of.
	 */
	private function findKnownUsage(array $userIds, array $quotas): array
	{
		$usage = [];
		$withoutQuota = [];
		foreach ($userIds as $userId)
		{
			$quota = $quotas[$userId] ?? null;
			if ($quota === null)
			{
				$withoutQuota[] = $userId;
			}
			elseif ($quota->getUsedSizeStatus() !== UsageStatus::Calculating && $quota->getUsedSize() !== null)
			{
				$usage[$userId] = (int)$quota->getUsedSize();
			}
		}

		$counted = array_slice($withoutQuota, 0, StorageUsageCounter::MAX_GROUPED_AGGREGATION);

		return $usage + $this->usageCounter->aggregateVersionsSizes($counted);
	}

	/**
	 * @param int[] $userIds
	 */
	private function scheduleRecalculation(array $userIds): void
	{
		if ($userIds === [])
		{
			return;
		}

		Application::getInstance()->addBackgroundJob(function () use ($userIds): void {
			foreach ($userIds as $userId)
			{
				$this->usageCounter->forget($userId);

				try
				{
					$this->usageCounter->computeNow($userId);
				}
				catch (Throwable $exception)
				{
					// the row waits in the recalculation queue, which finishes the count
					$this->logFailure(
						'Used size of user {userId} was not counted after the personal quota was stored: {exception}',
						['userId' => $userId],
						$exception,
					);
				}
			}
		});
	}

	/**
	 * @param int[] $userIds Employees of the batch, in the order of the answer.
	 * @param array<int, string> $failures Code of the failure by the employee.
	 * @return list<array{userId: int, name: string, code: string}>
	 */
	private function describeFailures(array $userIds, array $failures): array
	{
		if ($failures === [])
		{
			return [];
		}

		$names = $this->findNames(array_keys($failures));

		$described = [];
		foreach ($userIds as $userId)
		{
			if (isset($failures[$userId]))
			{
				$described[] = ['userId' => $userId, 'name' => $names[$userId] ?? '', 'code' => $failures[$userId]];
			}
		}

		return $described;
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

	protected function logFailure(string $message, array $context, Throwable $exception): void
	{
		LoggerFactory::create(feature: self::LOG_FEATURE)->error(
			$message,
			$context + ['exception' => $exception],
		);
	}
}
