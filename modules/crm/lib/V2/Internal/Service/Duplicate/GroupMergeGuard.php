<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Internal\Service\Duplicate;

use Bitrix\Crm\V2\Internal\Repository\Duplicate\SearchGroupRepository;
use Bitrix\Crm\V2\Internal\Repository\Duplicate\SearchRunRepository;
use Bitrix\Main\Application;
use Bitrix\Main\Localization\Loc;

Loc::loadMessages(__FILE__);

final class GroupMergeGuard
{
	private const LOCK_TIMEOUT = 5;

	public function __construct(
		private readonly SearchRunRepository $runs = new SearchRunRepository(),
		private readonly SearchGroupRepository $groups = new SearchGroupRepository(),
		private readonly RunLock $lock = new RunLock(),
	)
	{
	}

	/**
	 * Run merge mutation under the result lock when the request belongs to a duplicate-search group.
	 * Calls without that context keep the existing merge behavior.
	 *
	 * @param array{runId: int, groupId: int}|null $context
	 * @param int[] $entityIds
	 */
	public function run(
		?array $context,
		int $userId,
		int $entityTypeId,
		array $entityIds,
		callable $mutation,
	): mixed
	{
		if ($context === null)
		{
			return $mutation();
		}

		$runId = isset($context['runId']) ? (int)$context['runId'] : 0;
		$groupId = isset($context['groupId']) ? (int)$context['groupId'] : 0;
		if ($runId <= 0 || $groupId <= 0 || $userId <= 0 || $entityTypeId <= 0 || $entityIds === [])
		{
			throw new GroupMergeRejectedException();
		}

		$connection = Application::getConnection();
		$lockName = $this->lock->buildPassLockName($runId);
		if (!$connection->lock($lockName, self::LOCK_TIMEOUT))
		{
			throw new GroupMergeRejectedException();
		}

		$pool = Application::getInstance()->getConnectionPool();
		$pool->useMasterOnly(true);
		try
		{
			$run = $this->runs->getById($runId);
			if ($run === null)
			{
				throw new GroupMergeRejectedException();
			}

			$selectedIds = array_values(array_unique(array_map('intval', $entityIds)));
			if ((int)$run['USER_ID'] !== $userId || (int)$run['ENTITY_TYPE_ID'] !== $entityTypeId)
			{
				throw new GroupMergeRejectedException();
			}

			try
			{
				if ($this->groups->isGroupStale($runId, $groupId) !== false)
				{
					throw new GroupMergeRejectedException();
				}

				foreach (array_chunk($selectedIds, 500) as $chunk)
				{
					$members = $this->groups->findGroupIds($runId, $chunk);
					foreach ($chunk as $id)
					{
						if (($members[$id] ?? null) !== $groupId)
						{
							throw new GroupMergeRejectedException();
						}
					}
				}
			}
			catch (\UnexpectedValueException)
			{
				throw new GroupMergeRejectedException();
			}

			return $mutation();
		}
		finally
		{
			try
			{
				$connection->unlock($lockName);
			}
			finally
			{
				$pool->useMasterOnly(false);
			}
		}
	}
}

final class GroupMergeRejectedException extends \RuntimeException
{
	public const ERROR_CODE = 'DUPLICATE_SEARCH_RESULT_STALE';

	public function __construct()
	{
		parent::__construct(Loc::getMessage('CRM_DUPLICATE_SEARCH_MERGE_REJECTED'));
	}
}
