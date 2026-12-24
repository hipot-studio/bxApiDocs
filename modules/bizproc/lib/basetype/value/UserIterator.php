<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\BaseType\Value;

use Bitrix\Bizproc\FieldType;
use Bitrix\Bizproc\Internal\Container;
use Bitrix\Bizproc\Internal\Service\User\Iterator\PositionedUserIteratorStepSource;
use Bitrix\Bizproc\Internal\Service\User\Iterator\UserIteratorSourceRegistry;
use Bitrix\Bizproc\Internal\Service\User\Iterator\UserIteratorStepSource;

/**
 * A chain of employees computed lazily: the kind of the source and its rules describe the generator, and
 * the steps given out to any cursor of {@see self::cursor()} are kept. Every other read starts from the first
 * step, takes the kept steps as they are, computes the rest for itself and keeps nothing. The value holds no
 * position of a walk: a walk is held by {@see UserIteratorCursor}. The level of the source the last kept step
 * was taken from is kept with it, so the chain goes on after that level and never returns to a level passed.
 */
final class UserIterator implements \IteratorAggregate, \JsonSerializable, \Stringable, IterableValue
{
	private string $kind;
	private array $rules;
	/** @var list<list<int>> */
	private array $issued;
	private bool $exhausted;
	/** The level of the last kept step, as its source named it. */
	private ?array $position;

	/** Runtime only, never serialized: false is a kind no source answers for. */
	private UserIteratorStepSource|false|null $source = null;

	/**
	 * @param list<list<int>> $issued
	 */
	public function __construct(
		string $kind,
		array $rules,
		array $issued = [],
		bool $exhausted = false,
		?array $position = null,
	)
	{
		$this->kind = $kind;
		$this->rules = $rules;
		$this->issued = self::normalizeSteps($issued);
		$this->exhausted = $exhausted;
		$this->position = $position;
	}

	/**
	 * @param list<list<int|string>> $steps
	 */
	public static function fromSteps(array $steps): self
	{
		return new self(UserIteratorSourceRegistry::KIND_STATIC, ['steps' => self::normalizeSteps($steps)]);
	}

	/**
	 * A new walk over this object from the first step, without a copy.
	 */
	public function cursor(): UserIteratorCursor
	{
		return new UserIteratorCursor($this);
	}

	/**
	 * The step of a cursor by its number: a step given out before is read from the memory, the next one is
	 * computed at the moment of the call and kept. Consumers walk the value by {@see self::cursor()}.
	 *
	 * @see UserIteratorCursor::next()
	 */
	public function issue(int $index): ?UserIteratorStep
	{
		if ($index < 0)
		{
			return null;
		}

		if (isset($this->issued[$index]))
		{
			return new UserIteratorStep($this->issued[$index], fromMemory: true);
		}

		while (!$this->exhausted)
		{
			$step = $this->computeNext();
			if ($step === null)
			{
				$this->exhausted = true;

				break;
			}

			$this->issued[] = $step->userIds;
			$this->position = $step->position ?? $this->position;
			if ($step->fromReserve)
			{
				// the reserve answers for a chain that gave nobody, so nothing follows it
				$this->exhausted = true;
			}

			if (count($this->issued) > $index)
			{
				return $step;
			}
		}

		return null;
	}

	public function itemType(): array
	{
		return ['Type' => FieldType::USER, 'Multiple' => true];
	}

	/**
	 * @return \Generator<int, list<int>>
	 */
	public function getIterator(): \Generator
	{
		$index = 0;
		foreach ($this->issued as $step)
		{
			yield $index++ => $step;
		}

		if ($this->exhausted)
		{
			return;
		}

		$source = $this->source();
		if ($source === null)
		{
			return;
		}

		$steps = $source instanceof PositionedUserIteratorStepSource
			? $source->readAfter($this->rules, $this->issued, $this->position)
			: $source->steps($this->rules, $this->issued)
		;
		foreach ($steps as $step)
		{
			yield $index++ => $step->userIds;
		}
	}

	/**
	 * The first employee of the chain for a reader that needs one: the steps are computed one by one with the
	 * availability of each, up to the first step that names anybody. Nothing after it is read and nothing is kept.
	 */
	public function firstUserId(): ?int
	{
		if ($this->issued !== [])
		{
			return $this->issued[0][0];
		}

		$source = $this->exhausted ? null : $this->source();
		if ($source === null)
		{
			return null;
		}

		$steps = $source instanceof PositionedUserIteratorStepSource
			? $source->stepsAfter($this->rules, [], null)
			: $source->steps($this->rules, [])
		;
		foreach ($steps as $step)
		{
			foreach ($step->userIds as $userId)
			{
				return (int)$userId;
			}
		}

		return null;
	}

	/**
	 * @return list<list<int>>
	 */
	public function issuedSteps(): array
	{
		return $this->issued;
	}

	public function isExhausted(): bool
	{
		return $this->exhausted;
	}

	public function kind(): string
	{
		return $this->kind;
	}

	public function rules(): array
	{
		return $this->rules;
	}

	/**
	 * @return list<int>
	 */
	public function allUserIds(): array
	{
		$userIds = [];
		foreach ($this as $step)
		{
			foreach ($step as $userId)
			{
				$userIds[$userId] = $userId;
			}
		}

		return array_values($userIds);
	}

	/**
	 * @return list<string>
	 */
	public function jsonSerialize(): array
	{
		$codes = static fn(array $step): array => array_map(static fn(int $id): string => 'user_' . $id, $step);

		return array_map(static fn(array $step): string => implode(',', $codes($step)), $this->issued);
	}

	public function __serialize(): array
	{
		return [
			'kind' => $this->kind,
			'rules' => $this->rules,
			'issued' => $this->issued,
			'exhausted' => $this->exhausted,
			'position' => $this->position,
		];
	}

	public function __unserialize(array $data): void
	{
		$this->kind = (string)($data['kind'] ?? '');
		$this->rules = is_array($data['rules'] ?? null) ? $data['rules'] : [];
		$this->issued = self::normalizeSteps(is_array($data['issued'] ?? null) ? $data['issued'] : []);
		$this->exhausted = (bool)($data['exhausted'] ?? false);
		// a value saved before the level was kept goes on from the first level, skipping who was given out
		$this->position = is_array($data['position'] ?? null) ? $data['position'] : null;
		$this->source = null;
	}

	public function __toString(): string
	{
		return implode('; ', $this->jsonSerialize());
	}

	private function computeNext(): ?UserIteratorStep
	{
		$source = $this->source();
		if ($source === null)
		{
			return null;
		}

		$steps = $source instanceof PositionedUserIteratorStepSource
			? $source->stepsAfter($this->rules, $this->issued, $this->position)
			: $source->steps($this->rules, $this->issued)
		;
		foreach ($steps as $step)
		{
			return $step;
		}

		return null;
	}

	private function source(): ?UserIteratorStepSource
	{
		$this->source ??= Container::getUserIteratorSourceRegistry()->get($this->kind) ?? false;

		return $this->source ?: null;
	}

	/**
	 * @return list<list<int>> positive ids of every step that names anybody
	 */
	private static function normalizeSteps(array $steps): array
	{
		$normalized = [];
		foreach ($steps as $step)
		{
			if (!is_array($step))
			{
				continue;
			}

			$userIds = [];
			foreach ($step as $userId)
			{
				$userId = is_numeric($userId) ? (int)$userId : 0;
				if ($userId > 0)
				{
					$userIds[] = $userId;
				}
			}

			if ($userIds !== [])
			{
				$normalized[] = $userIds;
			}
		}

		return $normalized;
	}
}
