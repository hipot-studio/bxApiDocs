<?php

namespace Bitrix\Crm\Agent;

use Bitrix\Crm\Feature\SmartProcessPerson;
use Bitrix\Crm\Integrity\DynamicPersonIndexSynchronizer;
use Bitrix\Crm\Model\Dynamic\Type;
use Bitrix\Crm\Model\Dynamic\TypeTable;
use Bitrix\Main\Application;
use Bitrix\Main\Config\Option;
use Bitrix\Main\Error;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\Result;
use Bitrix\Main\SystemException;
use Bitrix\Main\Type\Callback;

Loc::loadMessages(dirname(__DIR__) . '/integrity/dynamicpersonindexsynchronizer.php');

final class DynamicPersonIndexRebuild
{
	public const BATCH_SIZE = 100;
	public const GENERATION_OPTION_PREFIX = '~dynamic_person_index_generation_';
	private const INTERVAL = 30;
	private const PENDING_SUFFIX = ':pending';

	public static function schedule(int $entityTypeId): Result
	{
		if (!\CCrmOwnerType::isPossibleDynamicTypeId($entityTypeId))
		{
			return self::failure();
		}

		try
		{
			$previous = self::getGeneration($entityTypeId);
			$generation = bin2hex(random_bytes(16));
			$callback = self::createCallback($entityTypeId, $generation, 'start', 0, false, $previous);
			// Keep recovery queued if the flag was saved but its lock or generation write fails.
			$result = self::enqueue($callback);
			$locked = DynamicPersonIndexSynchronizer::withTypeLock(
				$entityTypeId,
				static function () use ($entityTypeId, $generation, $result): Result {
					$type = TypeTable::query()->setSelect(['ID', 'IS_INITIALIZED'])
						->where('ENTITY_TYPE_ID', $entityTypeId)->fetch()
					;
					if (!$type)
					{
						return new Result();
					}
					if ($type['IS_INITIALIZED'] !== 'Y' && $type['IS_INITIALIZED'] !== true)
					{
						return self::failure();
					}
					$state = $generation . ($result->isSuccess() ? '' : self::PENDING_SUFFIX);
					Option::set('crm', self::GENERATION_OPTION_PREFIX . $entityTypeId, $state);

					return new Result();
				},
			);
			$locked->addErrors($result->getErrors());

			return $locked;
		}
		catch (SystemException)
		{
			return self::failure();
		}
	}

	public static function resumePendingSchedule(int $entityTypeId): Result
	{
		try
		{
			if (!str_ends_with(self::getState($entityTypeId), self::PENDING_SUFFIX))
			{
				return new Result();
			}

			return DynamicPersonIndexSynchronizer::withTypeLock(
				$entityTypeId,
				static function () use ($entityTypeId): Result {
					$state = self::getState($entityTypeId);
					if (!str_ends_with($state, self::PENDING_SUFFIX))
					{
						return new Result();
					}
					$generation = self::getGeneration($entityTypeId);
					$result = self::enqueue(self::createCallback($entityTypeId, $generation, 'start', 0, false));
					if ($result->isSuccess())
					{
						Option::set('crm', self::GENERATION_OPTION_PREFIX . $entityTypeId, $generation);
					}

					return $result;
				},
			);
		}
		catch (SystemException)
		{
			return self::failure();
		}
	}

	public static function run(
		int $entityTypeId,
		string $generation,
		string $phase = 'start',
		int $cursor = 0,
		bool $enabled = false,
		string $previous = '',
	): Callback|string
	{
		$retry = self::createCallback($entityTypeId, $generation, $phase, $cursor, $enabled, $previous);
		if (!SmartProcessPerson::isEnabled())
		{
			return $retry;
		}

		$next = '';
		$result = self::withCurrentType(
			$entityTypeId,
			static function (?Type $type) use (
				$entityTypeId,
				$generation,
				$phase,
				$cursor,
				$enabled,
				$previous,
				&$next,
			): Result {
				$state = self::getState($entityTypeId, true);
				$current = self::generationFromState($state);
				if ($current !== $generation && ($phase !== 'start' || $current !== $previous))
				{
					return new Result();
				}

				if (!$type)
				{
					$next = new Callback([self::class, 'cleanup'], [$entityTypeId]);

					return new Result();
				}
				if (!$type->get('IS_INITIALIZED'))
				{
					return self::failure();
				}
				if ($current !== $generation || str_ends_with($state, self::PENDING_SUFFIX))
				{
					Option::set('crm', self::GENERATION_OPTION_PREFIX . $entityTypeId, $generation);
				}

				$actualEnabled = $type->getIsPersonEnabled();
				if ($phase === 'start' || $enabled !== $actualEnabled)
				{
					$phase = 'codes';
					$cursor = 0;
					$enabled = $actualEnabled;
				}

				if ($phase === 'codes' || $phase === 'hashes')
				{
					$cleared = DynamicPersonIndexSynchronizer::clearIndexBatch($type, $phase, $cursor, self::BATCH_SIZE);
					if (!$cleared->isSuccess())
					{
						return $cleared;
					}
					$batch = $cleared->getData();
					$cursor = $batch['cursor'];
					if ($batch['count'] < self::BATCH_SIZE)
					{
						if ($phase === 'hashes' && !$enabled)
						{
							return new Result();
						}
						$phase = $phase === 'codes' ? 'hashes' : 'items';
						$cursor = 0;
					}
				}
				elseif ($phase === 'items')
				{
					$synchronized = DynamicPersonIndexSynchronizer::synchronizeItems($type, $cursor, self::BATCH_SIZE);
					if (!$synchronized->isSuccess())
					{
						return $synchronized;
					}
					$batch = $synchronized->getData();
					$cursor = $batch['cursor'];
					if ($batch['count'] < self::BATCH_SIZE)
					{
						return new Result();
					}
				}
				else
				{
					return self::failure();
				}

				$next = self::createCallback($entityTypeId, $generation, $phase, $cursor, $enabled);

				return new Result();
			},
		);

		return $result->isSuccess() ? $next : $retry;
	}

	public static function onTypeDeleted(int $entityTypeId): Result
	{
		$queued = self::enqueue(new Callback([self::class, 'cleanup'], [$entityTypeId]));
		$result = self::cleanDeletedType($entityTypeId);
		$result->addErrors($queued->getErrors());

		return $result;
	}

	public static function cleanup(int $entityTypeId): Callback|string
	{
		$result = self::cleanDeletedType($entityTypeId);

		return $result->isSuccess() ? '' : new Callback([self::class, 'cleanup'], [$entityTypeId]);
	}

	public static function getGeneration(int $entityTypeId): string
	{
		return self::generationFromState(self::getState($entityTypeId));
	}

	private static function generationFromState(string $state): string
	{
		return str_ends_with($state, self::PENDING_SUFFIX)
			? substr($state, 0, -strlen(self::PENDING_SUFFIX))
			: $state;
	}

	private static function getState(int $entityTypeId, bool $current = false): string
	{
		$connection = Application::getConnection();
		$name = $connection->getSqlHelper()->forSql(self::GENERATION_OPTION_PREFIX . $entityTypeId);
		// Both Option::get() and getRealValue() retain request and managed cache snapshots.
		$sql = "SELECT VALUE FROM b_option WHERE MODULE_ID = 'crm' AND NAME = '{$name}'";
		if (!$current)
		{
			$row = $connection->query($sql)->fetch();

			return (string)($row['VALUE'] ?? '');
		}

		$connection->getResource();
		$pool = Application::getInstance()->getConnectionPool();
		$pool->useMasterOnly(true);
		try
		{
			$row = $connection->query($sql . ' FOR UPDATE')->fetch();

			return (string)($row['VALUE'] ?? '');
		}
		finally
		{
			$pool->useMasterOnly(false);
		}
	}

	private static function withCurrentType(int $entityTypeId, callable $callback): Result
	{
		try
		{
			return DynamicPersonIndexSynchronizer::withTypeReadLock(
				$entityTypeId,
				static function (?Type $type) use ($entityTypeId, $callback): Result {
					return DynamicPersonIndexSynchronizer::withTypeLock(
						$entityTypeId,
						static fn(): Result => $callback($type),
					);
				},
			);
		}
		catch (SystemException)
		{
			return self::failure();
		}
	}

	private static function cleanDeletedType(int $entityTypeId): Result
	{
		return self::withCurrentType($entityTypeId, static function (?Type $type) use ($entityTypeId): Result {
			if ($type !== null)
			{
				return new Result();
			}
			$result = DynamicPersonIndexSynchronizer::removeType($entityTypeId);
			if (!$result->isSuccess())
			{
				return $result;
			}
			Option::delete('crm', ['name' => self::GENERATION_OPTION_PREFIX . $entityTypeId]);
			self::cancelOwnedJobs($entityTypeId);

			return $result;
		});
	}

	private static function cancelOwnedJobs(int $entityTypeId): void
	{
		$jobs = \CAgent::GetList([], ['MODULE_ID' => 'crm']);
		while ($job = $jobs->Fetch())
		{
			$callback = Callback::tryFromJson((string)$job['NAME']);
			if (
				$callback !== null
				&& in_array($callback->getCallback(), [[self::class, 'run'], [self::class, 'cleanup']], true)
				&& ($callback->getArguments()[0] ?? null) === $entityTypeId
			)
			{
				\CAgent::Delete((int)$job['ID']);
			}
		}
	}

	private static function createCallback(
		int $entityTypeId,
		string $generation,
		string $phase,
		int $cursor,
		bool $enabled,
		string $previous = '',
	): Callback
	{
		return new Callback([self::class, 'run'], [$entityTypeId, $generation, $phase, $cursor, $enabled, $previous]);
	}

	private static function enqueue(Callback $callback): Result
	{
		try
		{
			$id = \CAgent::AddAgent($callback, 'crm', 'N', self::INTERVAL, existError: false);

			return $id ? new Result() : self::failure();
		}
		catch (SystemException)
		{
			return self::failure();
		}
	}

	private static function failure(): Result
	{
		return (new Result())->addError(new Error(
			Loc::getMessage('CRM_DYNAMIC_PERSON_INDEX_ERROR'),
			DynamicPersonIndexSynchronizer::ERROR_SYNC,
		));
	}
}
