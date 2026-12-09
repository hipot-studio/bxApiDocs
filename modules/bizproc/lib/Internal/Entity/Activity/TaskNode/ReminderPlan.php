<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Entity\Activity\TaskNode;

use Bitrix\Main\Type\Contract\Arrayable;

/**
 * Reminder plan of the task (DTO-01): offsets from the deadline, each one a subscription of its own
 * at runtime. An empty plan is a valid plan - reminders are optional.
 */
final readonly class ReminderPlan implements Arrayable
{
	/**
	 * Every offset becomes an agent of its own for every task the node creates, so a plan that came from a
	 * saved template or from an import is bounded the way the buttons of the node are.
	 */
	public const MAX_OFFSETS = 10;

	public function __construct(
		/** @var list<Duration> */
		public array $offsets = [],
	) {}

	public static function tryFromArray(mixed $raw): ?self
	{
		if (!is_array($raw))
		{
			return null;
		}

		$offsets = [];
		foreach ($raw as $item)
		{
			if (!is_array($item))
			{
				return null;
			}

			$offset = Duration::tryFrom($item['Offset'] ?? null, $item['OffsetType'] ?? null);
			if ($offset === null)
			{
				return null;
			}

			$offsets[] = $offset;
		}

		return new self($offsets);
	}

	public function toArray(): array
	{
		return array_map(
			static fn(Duration $offset) => [
				'Offset' => $offset->value,
				'OffsetType' => $offset->type->value,
			],
			$this->offsets,
		);
	}
}
