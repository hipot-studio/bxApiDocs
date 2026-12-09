<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Integration\HumanResources\Structure;

use Bitrix\HumanResources\Integration\Bizproc\StructureNodeBinding;
use Bitrix\HumanResources\Integration\Bizproc\StructureNodeFilter;
use Bitrix\Main\Loader;

final class HumanResourcesStructureNodeBindingGateway implements StructureNodeBindingGateway
{
	/**
	 * @param \Closure(): bool|null $isModuleIncluded replaces Loader::includeModule('humanresources')
	 */
	public function __construct(private readonly ?\Closure $isModuleIncluded = null)
	{
	}

	public function isAvailable(): bool
	{
		return $this->isModuleIncluded ? (bool)($this->isModuleIncluded)() : Loader::includeModule('humanresources');
	}

	public function selectorEntity(): array
	{
		return $this->isAvailable() ? StructureNodeBinding::selectorEntity() : [];
	}

	public function selectorItems(mixed $storedValue): array
	{
		return $this->isAvailable() ? StructureNodeBinding::selectorItems($storedValue) : [];
	}

	public function toDialogValue(mixed $storedValue): array
	{
		return $this->isAvailable() ? StructureNodeBinding::toDialogValue($storedValue) : [];
	}

	public function carriedValue(mixed $storedValue): string
	{
		return $this->isAvailable() ? StructureNodeBinding::carriedValue($storedValue) : '';
	}

	public function toStoredValue(mixed $picked, mixed $typed, mixed $carried): array
	{
		return $this->isAvailable() ? StructureNodeBinding::toStoredValue($picked, $typed, $carried) : [];
	}

	/**
	 * Without the module the employee is left out: a binding that cannot be read must not take everyone.
	 */
	public function check(
		int $userId,
		mixed $storedValue,
		mixed $resolvedValue,
		bool $withInactiveMembership = false,
	): StructureNodeBindingVerdict
	{
		if (!$this->isAvailable())
		{
			return StructureNodeBindingVerdict::OutsideSelection;
		}

		$verdict = (new StructureNodeFilter())->check($userId, $storedValue, $resolvedValue, $withInactiveMembership);

		return constant(StructureNodeBindingVerdict::class . '::' . $verdict->name);
	}
}
