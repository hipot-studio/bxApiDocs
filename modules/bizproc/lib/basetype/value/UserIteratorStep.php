<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\BaseType\Value;

/**
 * One step of the chain: the employees that answer together.
 */
final readonly class UserIteratorStep implements IterableValueItem
{
	/**
	 * @param list<int> $userIds
	 * @param int $filteredOut the employees of the step dropped by the availability filters
	 * @param bool $fromMemory the step was given out earlier and is read back as it was
	 * @param array|null $position the level of the walk the step was taken from, for a source that walks
	 *   levels ({@see \Bitrix\Bizproc\Internal\Service\User\Iterator\PositionedUserIteratorStepSource})
	 */
	public function __construct(
		public array $userIds,
		public bool $fromReserve = false,
		public int $filteredOut = 0,
		public bool $fromMemory = false,
		public ?array $position = null,
	)
	{
	}

	/**
	 * @return list<string> the codes of the employees of the step in their order
	 */
	public function value(): array
	{
		return array_map(static fn(int $userId): string => 'user_' . $userId, $this->userIds);
	}
}
