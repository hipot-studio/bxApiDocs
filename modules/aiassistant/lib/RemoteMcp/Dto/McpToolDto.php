<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\RemoteMcp\Dto;

/**
 * DTO for representing MCP tool data
 */
final class McpToolDto
{
	public function __construct(
		public readonly string $name,
		public readonly string $description,
		public readonly ?array $inputSchema,
		public readonly string $category,
		public readonly string $id,
	)
	{
	}

	/**
	 * Create DTO from array data
	 */
	public static function createFromArray(array $data): self
	{
		return new self(
			name: $data['name'] ?? 'Unknown',
			description: $data['description'] ?? '',
			inputSchema: $data['inputSchema'] ?? null,
			category: $data['category'] ?? 'general',
			id: $data['id'] ?? $data['name'] ?? 'unknown',
		);
	}

	/**
	 * Convert to array
	 */
	public function toArray(): array
	{
		return [
			'name' => $this->name,
			'description' => $this->description,
			'inputSchema' => $this->inputSchema,
			'category' => $this->category,
			'id' => $this->id,
		];
	}

	/**
	 * Check if tool has required parameter
	 */
	public function hasRequiredParameter(string $parameterName): bool
	{
		if (!$this->inputSchema || !isset($this->inputSchema['required']))
		{
			return false;
		}

		return in_array($parameterName, $this->inputSchema['required'], true);
	}

	/**
	 * Get parameter type from input schema
	 */
	public function getParameterType(string $parameterName): ?string
	{
		if (!$this->inputSchema || !isset($this->inputSchema['properties'][$parameterName]))
		{
			return null;
		}

		return $this->inputSchema['properties'][$parameterName]['type'] ?? null;
	}
}
