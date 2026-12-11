<?php

namespace Bitrix\Tasks\Internals\Counter\State;

use Bitrix\Main\Config\Option;
use Bitrix\Tasks\Internals\Counter;
use Bitrix\Tasks\Internals\Counter\CounterState;

class Factory
{
	private static $instance;

	public static function getState(int $userId): CounterState
	{
		if (
			!self::$instance
			|| !array_key_exists($userId, self::$instance)
		)
		{
			$loader = new Counter\Loader($userId);

			if (self::useInMemoryState())
			{
				self::$instance[$userId] = new InMemory($userId, $loader);
			}
			elseif ($loader->getTotalCounters() >= Counter::getGlobalLimit())
			{
				// use db directly
				self::$instance[$userId] = new InDatabase($userId, $loader);
			}
			else
			{
				// by default
				self::$instance[$userId] = new InMemory($userId, $loader);
			}
		}

		return self::$instance[$userId];
	}

	/**
	 * Keeps a state already built in this hit in line with the rows just written. A state that is not built
	 * yet is left alone: it is read from the rows whenever it is requested.
	 */
	public static function updateStateIfLoaded(
		int $userId,
		array $rawCounters,
		array $types = [],
		array $taskIds = [],
	): void
	{
		if (!self::isLoaded($userId))
		{
			return;
		}

		self::$instance[$userId]->updateState($rawCounters, $types, $taskIds);
	}

	public static function reloadState(int $userId)
	{
		// The counter rows of the user are declared stale here, which holds no matter whether a state was
		// built in this hit: the narrow reading of the rows keeps no state of its own.
		Counter\CommentsCountCache::drop($userId);

		if (self::isLoaded($userId))
		{
			self::$instance[$userId]->init();
		}
	}

	private static function isLoaded(int $userId): bool
	{
		return self::$instance && array_key_exists($userId, self::$instance);
	}

	private static function useInMemoryState(): bool
	{
		return true;

		if (Option::get('tasks', 'tasks_use_in_memory_counter_state', 'null') !== 'null')
		{
			return true;
		}

		return false;
	}
}