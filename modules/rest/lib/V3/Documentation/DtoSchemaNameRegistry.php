<?php

declare(strict_types=1);

namespace Bitrix\Rest\V3\Documentation;

/**
 * Keeps the DTO class of every schema name documented in one pass.
 */
final class DtoSchemaNameRegistry
{
	/** @var array<string, class-string> */
	private array $classesBySchemaName = [];

	/**
	 * Registers the DTO class under its schema name.
	 *
	 * @param string $schemaName
	 * @param class-string $dtoClass
	 * @return bool true for a new schema name, false when the same class is already registered under it
	 * @throws DtoSchemaNameCollisionException when another class is already registered under the schema name
	 */
	public function register(string $schemaName, string $dtoClass): bool
	{
		$registeredClass = $this->classesBySchemaName[$schemaName] ?? null;
		if ($registeredClass === null)
		{
			$this->classesBySchemaName[$schemaName] = $dtoClass;

			return true;
		}

		if ($registeredClass === $dtoClass)
		{
			return false;
		}

		throw new DtoSchemaNameCollisionException($schemaName, $registeredClass, $dtoClass);
	}

	/**
	 * Returns the DTO class registered under the schema name.
	 *
	 * @param string $schemaName
	 * @return class-string|null
	 */
	public function getClass(string $schemaName): ?string
	{
		return $this->classesBySchemaName[$schemaName] ?? null;
	}

	/**
	 * Returns the registered DTO classes by schema names.
	 *
	 * @return array<string, class-string>
	 */
	public function toArray(): array
	{
		return $this->classesBySchemaName;
	}
}
