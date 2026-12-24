<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\Definition\Dto;

use JsonSerializable;

class ModuleDefinitionsDto implements JsonSerializable
{
	/**
	 * @var array<string, array<string, DefinitionDto>> $definitions
	 */
	private array $definitions = [];

	public function addDefinition(string $type, string $code, DefinitionDto $definition): void
	{
		if (!isset($this->definitions[$type]))
		{
			$this->definitions[$type] = [];
		}

		$this->definitions[$type][$code] = $definition;
	}

	public function getDefinition(string $type, string $code): ?DefinitionDto
	{
		return $this->definitions[$type][$code] ?? null;
	}

	public function getDefinitionsByType(string $type): array
	{
		return $this->definitions[$type] ?? [];
	}

	public function getAllDefinitions(): array
	{
		return $this->definitions;
	}

	public function hasDefinitions(): bool
	{
		return !empty($this->definitions);
	}

	public function jsonSerialize(): array
	{
		$result = [];

		foreach ($this->definitions as $type => $typeDefinitions)
		{
			$result[$type] = [];
			foreach ($typeDefinitions as $code => $definition)
			{
				$result[$type][$code] = [
					'class' => $definition->class,
					'data' => $definition->data,
					'tools' => $definition->tools,
					'uri' => $definition->uri,
				];
			}
		}

		return $result;
	}

	public static function fromArray(array $data): self
	{
		$dto = new self();

		foreach ($data as $type => $typeDefinitions)
		{
			foreach ($typeDefinitions as $code => $definition)
			{
				$dto->addDefinition(
					$type,
					$code,
					new DefinitionDto(
						$definition['class'],
						$definition['data'],
						$definition['tools'],
						$definition['uri'],
					),
				);
			}
		}

		return $dto;
	}
}
