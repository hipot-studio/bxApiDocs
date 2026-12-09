<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Entity\TemplateBlock;

use Bitrix\Main\ArgumentException;

final class TemplateBlockDefinitionCollection implements \IteratorAggregate, \Countable
{
	/** @param array<string, TemplateBlockDefinition> $definitions */
	private function __construct(private readonly array $definitions)
	{}

	public static function fromTemplate(array $template, ?string $purpose = null): self
	{
		$properties = $template[0]['Properties'] ?? [];
		if (!is_array($properties))
		{
			throw new ArgumentException('Template properties must be an array', 'Properties');
		}
		$definitions = array_key_exists('TemplateBlocks', $properties) ? $properties['TemplateBlocks'] : [];
		if (!is_array($definitions))
		{
			throw new ArgumentException('Template blocks must be a collection', 'TemplateBlocks');
		}
		$items = [];
		foreach ($definitions as $id => $data)
		{
			if (!is_array($data))
			{
				throw new ArgumentException('Invalid template block definition', 'TemplateBlocks');
			}
			$definition = TemplateBlockDefinition::fromArray($data, $purpose);
			if ((string)$id !== $definition->getId())
			{
				throw new ArgumentException('Template block ID does not match its collection key', 'Id');
			}
			$items[$id] = $definition;
		}

		return new self($items);
	}

	public function get(string $id): ?TemplateBlockDefinition
	{
		return $this->definitions[$id] ?? null;
	}

	public function toArray(): array
	{
		return array_map(static fn(TemplateBlockDefinition $definition): array => $definition->toArray(), $this->definitions);
	}

	public function count(): int
	{
		return count($this->definitions);
	}

	/** @return \ArrayIterator<string, TemplateBlockDefinition> */
	public function getIterator(): \ArrayIterator
	{
		return new \ArrayIterator($this->definitions);
	}

	public function findInnerActivity(string $name): ?array
	{
		foreach ($this->definitions as $definition)
		{
			$activity = $this->findActivity($definition->getChildren(), $name);
			if ($activity !== null)
			{
				return $activity;
			}
		}

		return null;
	}

	private function findActivity(array $children, string $name): ?array
	{
		foreach ($children as $child)
		{
			if ($child['Name'] === $name)
			{
				return $child;
			}
			$activity = $this->findActivity($child['Children'] ?? [], $name);
			if ($activity !== null)
			{
				return $activity;
			}
		}

		return null;
	}
}
