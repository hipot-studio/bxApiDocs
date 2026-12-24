<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\RemoteMcp\Dto;

/**
 * Collection for holding McpToolDto objects
 */
final class McpToolCollection extends BaseCollection
{
	/**
	 * @var McpToolDto[]
	 */
	protected array $items = [];

	public function __construct(McpToolDto ...$tools)
	{
		$this->items = $tools;
	}

	/**
	 * Create collection from array of tool data
	 */
	public static function createFromArray(array $toolsData): self
	{
		$tools = array_map(
			fn(array $toolData) => McpToolDto::createFromArray($toolData),
			$toolsData
		);

		return new self(...$tools);
	}

	/**
	 * Add a tool to the collection
	 */
	public function add(mixed $tool): static
	{
		if (!$tool instanceof McpToolDto)
		{
			throw new \InvalidArgumentException('Value must be an instance of McpToolDto');
		}
		
		$newTools = $this->items;
		$newTools[] = $tool;
		return new self(...$newTools);
	}

	/**
	 * Get tool by ID
	 */
	public function getById(string $id): ?McpToolDto
	{
		foreach ($this->items as $tool)
		{
			if ($tool->id === $id)
			{
				return $tool;
			}
		}

		return null;
	}

	/**
	 * Get tool by name
	 */
	public function getByName(string $name): ?McpToolDto
	{
		foreach ($this->items as $tool)
		{
			if ($tool->name === $name)
			{
				return $tool;
			}
		}

		return null;
	}

	/**
	 * Filter tools by category
	 */
	public function filterByCategory(string $category): self
	{
		$filteredTools = array_filter(
			$this->items,
			fn(McpToolDto $tool) => $tool->category === $category
		);

		return new self(...$filteredTools);
	}

	/**
	 * Get all tools as array
	 */
	public function toArray(): array
	{
		return array_map(
			fn(McpToolDto $tool) => $tool->toArray(),
			$this->items
		);
	}

	/**
	 * Get tool IDs
	 */
	public function getIds(): array
	{
		return array_map(fn(McpToolDto $tool) => $tool->id, $this->items);
	}

	/**
	 * Get tool names
	 */
	public function getNames(): array
	{
		return array_map(fn(McpToolDto $tool) => $tool->name, $this->items);
	}

	/**
	 * Get unique categories
	 */
	public function getCategories(): array
	{
		$categories = array_map(fn(McpToolDto $tool) => $tool->category, $this->items);
		return array_unique($categories);
	}

	/**
	 * Create new instance with tools
	 */
	protected function createNew(mixed ...$tools): static
	{
		return new self(...$tools);
	}
}
