<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Entity\Workflow;

class ExecutionPayload
{
	private ?string $parentName = null;
	private int $parentPort = 0;
	private int $inputPort = 0;

	/**
	 * Output snapshots by activity name. Objects are copied on the way in and on the way out and never handed
	 * out as they are stored, so clones of the payload share the snapshots instead of copying the whole
	 * context on every transition. A workflow saved before the snapshots became objects holds plain arrays.
	 *
	 * @var array<string, PropertyContextEntry|array>
	 */
	private array $propertyContext = [];

	public function getPropertyContext(): array
	{
		return array_map(
			static fn(PropertyContextEntry|array $entry): array => self::copyValue(self::fieldsOf($entry)),
			$this->propertyContext,
		);
	}

	public function setPropertyContext(array $propertyContext): static
	{
		$this->propertyContext = array_map(
			static fn(array $fields): PropertyContextEntry => new PropertyContextEntry(self::copyValue($fields)),
			$propertyContext,
		);

		return $this;
	}

	public function hasPropertyContext(): bool
	{
		return $this->propertyContext !== [];
	}

	public function setPropertyContextFrom(?self $source): static
	{
		$this->propertyContext = $source?->propertyContext ?? [];

		return $this;
	}

	public function getPropertyContextEntry(string $activityName): array
	{
		return self::copyValue(self::fieldsOf($this->propertyContext[$activityName] ?? []));
	}

	/**
	 * One field of the snapshot of an activity, or null when the snapshot does not hold it. Only that field
	 * is copied: a reference to one output of a block does not pay for the values of the others.
	 */
	public function getPropertyContextField(string $activityName, string $field): ?array
	{
		$fields = self::fieldsOf($this->propertyContext[$activityName] ?? []);

		return is_array($fields[$field] ?? null) ? self::copyValue($fields[$field]) : null;
	}

	public function setPropertyContextEntry(string $activityName, array $fields, ?int $generation = null): static
	{
		$this->propertyContext[$activityName] = new PropertyContextEntry(self::copyValue($fields), $generation);

		return $this;
	}

	public function getPropertyContextGeneration(string $activityName): ?int
	{
		$entry = $this->propertyContext[$activityName] ?? null;

		return $entry instanceof PropertyContextEntry ? ($entry->generation ?? null) : null;
	}

	public function removePropertyContextEntry(string $activityName): static
	{
		unset($this->propertyContext[$activityName]);

		return $this;
	}

	private static function fieldsOf(PropertyContextEntry|array $entry): array
	{
		return $entry instanceof PropertyContextEntry ? $entry->fields : $entry;
	}

	private static function copyValue(mixed $value): mixed
	{
		if (is_array($value))
		{
			return array_map(self::copyValue(...), $value);
		}

		return is_object($value) ? clone $value : $value;
	}

	public function getParentName(): ?string
	{
		return $this->parentName;
	}

	public function setParentName(string $parentName): static
	{
		$this->parentName = $parentName;

		return $this;
	}

	public function getParentPort(): int
	{
		return $this->parentPort;
	}

	public function setParentPort(int $parentPort): static
	{
		$this->parentPort = $parentPort;

		return $this;
	}

	public function getParentLink(): string
	{
		$name = $this->getParentName();
		if ($name === null)
		{
			throw new \CBPArgumentNullException('parentName');
		}

		return implode(':o', [$name, $this->getParentPort()]);
	}

	public function getInputPort(): int
	{
		return $this->inputPort;
	}

	public function setInputPort(int $inputPort): static
	{
		$this->inputPort = $inputPort;

		return $this;
	}
}
