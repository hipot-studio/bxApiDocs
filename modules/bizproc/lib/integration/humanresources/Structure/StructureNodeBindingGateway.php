<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Integration\HumanResources\Structure;

/**
 * The binding of an employee trigger to the nodes of humanresources: the selector field the binding is
 * picked in, the turn of a stored binding into that field and back, and the check of the employee of an
 * event against it. Every value answers empty while the module is not installed.
 */
interface StructureNodeBindingGateway
{
	public function isAvailable(): bool;

	/**
	 * The entity-selector entity of the binding field, options included.
	 */
	public function selectorEntity(): array;

	/**
	 * Selector tags of the nodes the stored binding names.
	 */
	public function selectorItems(mixed $storedValue): array;

	/**
	 * @return list<string> expressions first, then the selector ids of the picked nodes
	 */
	public function toDialogValue(mixed $storedValue): array;

	/**
	 * The part of the stored binding no selector id can carry, packed for a hidden form field.
	 */
	public function carriedValue(mixed $storedValue): string;

	/**
	 * @param mixed $picked Value of the binding field as the form sends it.
	 * @param mixed $typed What was typed into the field of expressions.
	 * @param mixed $carried Value of the carrier field as the form sends it back.
	 * @return list<string> access codes the template stores
	 */
	public function toStoredValue(mixed $picked, mixed $typed, mixed $carried): array;

	/**
	 * @param mixed $storedValue Binding as the template saved it.
	 * @param mixed $resolvedValue The same binding with its expressions resolved.
	 * @param bool $withInactiveMembership Read the membership of the employee whatever its activity.
	 */
	public function check(
		int $userId,
		mixed $storedValue,
		mixed $resolvedValue,
		bool $withInactiveMembership = false,
	): StructureNodeBindingVerdict;
}
