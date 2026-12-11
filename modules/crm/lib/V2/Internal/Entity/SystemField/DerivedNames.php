<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Internal\Entity\SystemField;

/**
 * The names one system field answers to on the surfaces of CRM, grouped by the layer that speaks them.
 *
 * This is what {@see \Bitrix\Crm\V2\Internal\Service\SystemField\CompositeFieldRegistry} hands out and
 * what a provider of derived names returns
 * ({@see \Bitrix\Crm\V2\Internal\Service\SystemField\DerivedNamesProvider}), so the two speak one shape.
 *
 * A layer holds the name it uses even when the name is spelled the way the modern dictionary spells it:
 * the grid of a deal shows `CREATED_TIME` under the legacy name `DATE_CREATE` while `TITLE` is the same
 * everywhere, and a caller has no reason to tell the two cases apart. The canonical name itself is not
 * here - it addresses the field, not a view of it.
 *
 * The layers are the ones of the contract and no others; a name that belongs to none of them - the
 * payload the card carries a composite field in, say - reaches a surface together with the field and is
 * not listed separately.
 *
 * @internal
 */
final readonly class DerivedNames
{
	/**
	 * @param list<string> $gridColumns identifiers of the columns of a list
	 * @param list<string> $exportColumns columns of an export
	 * @param list<string> $filterFields fields of a filter
	 * @param list<string> $restV3Keys camelCase keys of REST v3
	 * @param list<string> $rest20Keys keys of REST 2.0
	 * @param list<string> $kanbanTileKeys keys of an item of a tile of a kanban
	 * @param list<string> $aggregateFlags flags computed over the value of the field
	 */
	public function __construct(
		public array $gridColumns = [],
		public array $exportColumns = [],
		public array $filterFields = [],
		public array $restV3Keys = [],
		public array $rest20Keys = [],
		public array $kanbanTileKeys = [],
		public array $aggregateFlags = [],
	)
	{
	}

	/**
	 * Every name of every layer, each of them once - the set that has to disappear together with the
	 * field.
	 *
	 * @return list<string>
	 */
	public function all(): array
	{
		return array_values(array_unique([
			...$this->gridColumns,
			...$this->exportColumns,
			...$this->filterFields,
			...$this->restV3Keys,
			...$this->rest20Keys,
			...$this->kanbanTileKeys,
			...$this->aggregateFlags,
		]));
	}
}
