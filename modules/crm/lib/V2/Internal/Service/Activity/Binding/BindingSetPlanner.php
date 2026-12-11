<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Internal\Service\Activity\Binding;

use Bitrix\Crm\V2\Internal\Entity\Activity\ActivityBinding;

/**
 * The set of bindings an activity is to be stored with after bind, unbind or move, built over its current set in
 * the order of its rows.
 *
 * A new binding always goes last, and the limit of bindings is not applied here: the repository trims the set with
 * a stable sort by owner id, so among equal owner ids the bindings stored earlier survive and the new one is dropped.
 */
final class BindingSetPlanner
{
	/**
	 * @param ActivityBinding[] $current
	 * @return ActivityBinding[]
	 */
	public function bind(array $current, ActivityBinding $parent): array
	{
		$planned = array_values($current);
		if (!self::contains($planned, $parent))
		{
			$planned[] = $parent;
		}

		return $planned;
	}

	/**
	 * @param ActivityBinding[] $current
	 * @return ActivityBinding[]
	 */
	public function unbind(array $current, ActivityBinding $parent): array
	{
		return array_values(array_filter(
			$current,
			static fn(ActivityBinding $binding): bool => !$binding->equals($parent),
		));
	}

	/**
	 * @param ActivityBinding[] $current
	 * @return ActivityBinding[]|null null when `from` is not bound, `to` being the same binding included
	 */
	public function move(array $current, ActivityBinding $from, ActivityBinding $to): ?array
	{
		if (!self::contains($current, $from))
		{
			return null;
		}

		if ($from->equals($to))
		{
			return array_values($current);
		}

		return $this->bind($this->unbind($current, $from), $to);
	}

	/**
	 * @param ActivityBinding[] $a
	 * @param ActivityBinding[] $b
	 */
	public static function isSame(array $a, array $b): bool
	{
		return self::keysOf($a) === self::keysOf($b);
	}

	/**
	 * @param ActivityBinding[] $bindings
	 */
	private static function contains(array $bindings, ActivityBinding $needle): bool
	{
		foreach ($bindings as $binding)
		{
			if ($binding->equals($needle))
			{
				return true;
			}
		}

		return false;
	}

	/**
	 * @param ActivityBinding[] $bindings
	 * @return string[]
	 */
	private static function keysOf(array $bindings): array
	{
		return array_values(array_map(static fn(ActivityBinding $binding): string => $binding->getKey(), $bindings));
	}
}
