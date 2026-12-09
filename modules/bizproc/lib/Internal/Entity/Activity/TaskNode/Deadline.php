<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Entity\Activity\TaskNode;

use Bitrix\Main\Type\Contract\Arrayable;

/**
 * Deadline of the task (DTO-01): either a duration from the moment the task is created, or a fixed
 * date. Exactly one of them is set - the named constructors are the only way in, so a half-filled
 * deadline cannot exist. The date is kept as a string: a bizproc expression is a valid value here
 * and is resolved at runtime.
 */
final readonly class Deadline implements Arrayable
{
	private function __construct(
		public ?Duration $duration = null,
		public ?string $date = null,
	) {}

	public static function fromDuration(Duration $duration): self
	{
		return new self(duration: $duration);
	}

	public static function fromDate(string $date): self
	{
		return new self(date: $date);
	}

	public static function tryFromArray(mixed $raw): ?self
	{
		if (!is_array($raw))
		{
			return null;
		}

		$date = $raw['Date'] ?? null;
		$hasDate = is_string($date) && $date !== '';
		$duration = Duration::tryFrom($raw['Duration'] ?? null, $raw['DurationType'] ?? null);

		// a deadline is one of the two, never both and never neither
		if ($hasDate === ($duration !== null))
		{
			return null;
		}

		return $hasDate ? self::fromDate($date) : self::fromDuration($duration);
	}

	public function toArray(): array
	{
		if ($this->duration !== null)
		{
			return [
				'Duration' => $this->duration->value,
				'DurationType' => $this->duration->type->value,
			];
		}

		return ['Date' => (string)$this->date];
	}
}
