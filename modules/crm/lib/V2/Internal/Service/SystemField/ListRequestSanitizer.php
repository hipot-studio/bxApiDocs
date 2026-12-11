<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Internal\Service\SystemField;

use Bitrix\Crm\Component\EntityList\ClientDataProvider;
use Bitrix\Crm\V2\Internal\Entity\SystemField\NameDictionary;
use Bitrix\Crm\V2\Public\EntityType;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\ORM\Entity;
use Bitrix\Main\ORM\Fields\ExpressionField;

/**
 * Drops the conditions and the sorting keys of the system fields closed to the reader out of the
 * request of a list (API-09).
 *
 * Removing a field from the panel of the filter does not remove the condition already saved under it:
 * {@see \Bitrix\Main\UI\Filter\Options::fetchFieldValuesFromFilterSettings()} answers with every saved
 * value and takes the fields it is given only to mark the strict ones. So a reader whose panel no
 * longer offers a closed field still carries the condition they saved before it was closed, and a
 * condition is an oracle: it answers about values the reader may not see.
 *
 * The dropping is silent and complete on the surfaces of a list - the list itself, the kanban, the
 * export. A selection with a condition over a closed field is obliged to return exactly what the same
 * selection without it returns; an exception here would break the saved filters of the reader instead.
 * That is a property of these surfaces only: the same name in REST v3 answers with an error of an
 * unknown field (TPL-04), and this service is not put on that path.
 *
 * The keys are compared by the name of the field they belong to, not by their spelling: the answer of
 * the filter carries the operator in front of the name (`!TITLE`) and the part of the value behind it
 * (`DATE_CREATE_from`, `OPPORTUNITY_numsel`), and the same field is addressed by several keys at once.
 * The service keys of the answer name no field at all and are kept untouched. The case of the name is
 * not a spelling of its own either, and for the same reason: see {@see self::normalized()}.
 *
 * Nothing is memoized here, for the reason {@see SurfaceAvailability} is not memoized either: the
 * locator keeps one instance for the whole request, while a setting saved inside that request would
 * then be answered with the value it had before the save. The reads underneath are the memoized ones.
 *
 * @internal
 */
final class ListRequestSanitizer
{
	/**
	 * The keys of the answer of the filter that name no field: the applied mark, the preset the values
	 * came from and the string of the search ({@see \Bitrix\Main\UI\Filter\Options::getFilter()}), plus
	 * the identifiers a caller narrows the selection by. Dropping any of them would change the meaning
	 * of the request instead of narrowing it - `@ID` in particular carries the binding of a list of
	 * children and looks like a field addressed with an operator.
	 */
	private const SERVICE_KEYS = [
		'FILTER_APPLIED' => true,
		'PRESET_ID' => true,
		'FILTER_ID' => true,
		'FIND' => true,
		'@ID' => true,
	];

	/**
	 * The characters an operator in front of the name is spelled with, taken from the consumers of the
	 * request: every operator of {@see \CAllSQLWhere::$operations} and the chain a legacy list of CRM is
	 * read with - {@see \CSqlUtil::GetFilterOperation()} takes a negation `!`, then "or null" `+`, then the
	 * operation itself.
	 *
	 * An alphabet and not a list of prefixes, because a prefix does not stand alone: a consumer reads
	 * several in a row, and the long operators are the short ones put together. A list has to be complete
	 * for every consumer and ordered longest first, or `!==NAME` is read as `!=` in front of the name
	 * `=NAME` and survives the cut; an alphabet has no order to get wrong and covers any chain of its
	 * characters. No name of a field of CRM starts with one of them, so cutting all of them off leaves the
	 * name whichever way a consumer reads the key.
	 */
	private const OPERATOR_CHARACTERS = '!=<>@%?*+';

	/**
	 * The tails the filter appends to the name of a field to carry a part of the value: the ends of a
	 * range, the kind of the range chosen, the pieces a relative date is assembled from and the label
	 * shown for a chosen entity. Read off the source that writes them
	 * ({@see \Bitrix\Main\UI\Filter\Options::fetchFieldValuesFromFilterSettings()} and the fetching of
	 * the values of a date and of a number next to it), and not off a memory of them.
	 *
	 * They are lower case while the names of the fields of CRM are upper case, so a tail cannot be
	 * mistaken for the end of a name.
	 */
	private const VALUE_SUFFIXES = [
		'_from',
		'_to',
		'_quarter',
		'_year',
		'_month',
		'_days',
		'_name',
		'_label',
		'_datesel',
		'_numsel',
		'_isEmpty',
		'_hasAnyValue',
	];

	private readonly SurfaceAvailability $availability;

	public function __construct(?SurfaceAvailability $availability = null)
	{
		$this->availability = $availability ?? ServiceLocator::getInstance()->get(SurfaceAvailability::class);
	}

	/**
	 * The same conditions without the ones addressing a field closed to the reader; the service keys
	 * and the order of what is left are kept. `null` in $categoryIds means the pipeline is not known
	 * and asks for the union over every pipeline of the entity type, the way API-08 has it.
	 *
	 * One dictionary here against the two of {@see self::sanitizeOrder()}, and that is not an oversight:
	 * the conditions arrive spelled the way the panel of the filter spells them, and the panel is built
	 * by the provider of the entity type - the old ones name their fields in the legacy dictionary, the
	 * ones on the engine of a smart process in names where the canonical and the legacy spelling are the
	 * same. Checked over every entity type of a portal rather than reasoned about: no field of a type on
	 * that engine has a canonical name outside its legacy set.
	 *
	 * @param int[]|null $categoryIds
	 */
	public function sanitizeFilter(
		array $requestFilter,
		EntityType $entityType,
		?array $categoryIds,
		int $readerId,
	): array
	{
		return $this->withoutClosedFields(
			$requestFilter,
			$entityType,
			$categoryIds,
			$readerId,
			NameDictionary::Legacy,
		);
	}

	/**
	 * The same sorting without the keys addressing a field closed to the reader; the order of what is
	 * left is kept. Every key is looked at and not only the first one: a list sorts by several columns
	 * at once, and a closed one standing second would order the page by a value its reader may not see.
	 *
	 * Two dictionaries are cut by, because the consumer of a sorting key answers to two: the factory
	 * resolves a key through its map of names ({@see \Bitrix\Crm\Service\Factory::isFieldExists()}) and
	 * then rewrites it into the name of the entity ({@see \Bitrix\Crm\Service\Factory
	 * ::replaceCommonFieldNames()}), so `CREATED_TIME` orders by the very column `DATE_CREATE` does. A
	 * deny list that knows only the columns of the grid would let the canonical spelling of that same
	 * field through.
	 *
	 * @param int[]|null $categoryIds
	 */
	public function sanitizeOrder(
		array $order,
		EntityType $entityType,
		?array $categoryIds,
		int $readerId,
	): array
	{
		return $this->withoutClosedFields(
			$order,
			$entityType,
			$categoryIds,
			$readerId,
			NameDictionary::GridColumn,
			NameDictionary::Canonical,
		);
	}

	/**
	 * The pair "filter, order" of a request addressed to the table of an entity type itself, the way
	 * `crm.item.list` is, without the conditions and the keys of the fields closed to the reader.
	 *
	 * Such a request differs from the state of a panel in three ways, and each is a way past the cut above.
	 * It names a field in two layers at once - the canonical name and the column of the table. It nests:
	 * a group of conditions stands under a numeric key, and a group left with no condition goes with them.
	 * And it may name a computed column of the table, which answers about the columns it is computed from.
	 *
	 * @param int[]|null $categoryIds
	 * @return array{0: array, 1: array} the filter and the order
	 */
	public function sanitizeTableRequest(
		array $filter,
		array $order,
		Entity $table,
		EntityType $entityType,
		?array $categoryIds,
		int $readerId,
	): array
	{
		if ($filter === [] && $order === [])
		{
			return [$filter, $order];
		}

		$closed = $this->closedNames(
			$entityType,
			$categoryIds,
			$readerId,
			NameDictionary::Canonical,
			NameDictionary::Legacy,
		);
		if ($closed === [])
		{
			return [$filter, $order];
		}

		$closed += $this->computedColumnsOver($table, $closed);
		$filter = $this->withoutClosedConditions($filter, $closed);

		return [
			$this->hasNoConditions($filter) ? [] : $filter,
			array_filter(
				$order,
				fn ($value, $key): bool => !$this->isClosedSortingKey($key, $value, $closed),
				ARRAY_FILTER_USE_BOTH,
			),
		];
	}

	/**
	 * The computed columns of the table standing over the given columns, directly or through another computed one,
	 * by the names of the table: what a reader may not see of those columns they may not see of these either. The
	 * answer of a request is cut by them as well as its conditions and its sorting: `DATE_CREATE_SHORT` selected by
	 * name tells the day `DATE_CREATE` holds.
	 *
	 * @param list<string> $columnNames
	 * @return list<string>
	 */
	public function computedColumnNamesOver(Entity $table, array $columnNames): array
	{
		$columns = [];
		foreach ($columnNames as $columnName)
		{
			$columns[$this->normalized($columnName)] = true;
		}

		return $columns === [] ? [] : array_map('strval', array_keys($this->computedColumnsOver($table, $columns)));
	}

	/**
	 * @param array<string, true> $closed
	 */
	private function withoutClosedConditions(array $filter, array $closed): array
	{
		$result = [];
		foreach ($filter as $key => $value)
		{
			if (is_string($key) && $this->addressesClosedField($key, $closed))
			{
				continue;
			}

			if (self::isPositional($key) && is_array($value))
			{
				$value = $this->withoutClosedConditions($value, $closed);
				if ($this->hasNoConditions($value))
				{
					continue;
				}
			}

			$result[$key] = $value;
		}

		return $result;
	}

	/**
	 * Whether a key of a request names no field but a place: a group of conditions stands under it, and so does
	 * a sorting key spelled as a value. The very test the consumer makes
	 * ({@see \Bitrix\Main\ORM\Query\Query::setFilterChains()}, {@see \Bitrix\Main\ORM\Query\Query::setOrder()}),
	 * and not the type of the key: PHP turns `"1"` into an integer and keeps `"01"`, `"1E0"` and a number too long
	 * for an integer as strings, while the consumer reads every one of them as a place.
	 */
	private static function isPositional(int|string $key): bool
	{
		return is_numeric($key);
	}

	/**
	 * @param array<string, true> $closed
	 */
	private function isClosedSortingKey(int|string $key, mixed $value, array $closed): bool
	{
		$name = self::isPositional($key) ? $value : $key;

		return is_string($name) && $this->addressesClosedField($name, $closed);
	}

	private function hasNoConditions(array $group): bool
	{
		return array_diff_key(array_change_key_case($group, CASE_UPPER), ['LOGIC' => true]) === [];
	}

	/**
	 * The computed columns of the table standing over a closed column, directly or through another
	 * computed one: `DATE_CREATE_SHORT` tells the day `DATE_CREATE` holds.
	 *
	 * @param array<string, true> $closed
	 * @return array<string, true>
	 */
	private function computedColumnsOver(Entity $table, array $closed): array
	{
		$computed = [];
		do
		{
			$isFound = false;
			foreach ($table->getFields() as $field)
			{
				$name = $this->normalized($field->getName());
				if (!($field instanceof ExpressionField) || isset($closed[$name]) || isset($computed[$name]))
				{
					continue;
				}

				foreach ($field->getBuildFrom() as $source)
				{
					$column = $this->normalized(explode('.', (string)$source)[0]);
					if (isset($closed[$column]) || isset($computed[$column]))
					{
						$computed[$name] = true;
						$isFound = true;

						break;
					}
				}
			}
		}
		while ($isFound);

		return $computed;
	}

	/**
	 * @param int[]|null $categoryIds
	 */
	private function withoutClosedFields(
		array $request,
		EntityType $entityType,
		?array $categoryIds,
		int $readerId,
		NameDictionary ...$dictionaries,
	): array
	{
		if ($request === [])
		{
			return $request;
		}

		$closed = $this->closedNames($entityType, $categoryIds, $readerId, ...$dictionaries);
		[$closedOfClients, $closedClientPrefixes] = $this->closedFieldsOfClients($entityType, $categoryIds, $readerId);
		$closed += $closedOfClients;
		if ($closed === [] && $closedClientPrefixes === [])
		{
			return $request;
		}

		$result = [];
		foreach ($request as $key => $value)
		{
			if (
				is_string($key)
				&& (
					$this->addressesClosedField($key, $closed)
					|| $this->addressesClosedClient($key, $closedClientPrefixes)
				)
			)
			{
				continue;
			}

			$result[$key] = $value;
		}

		return $result;
	}

	/**
	 * The fields of the clients a list of the entity type filters and sorts by, closed to the reader - from the
	 * source the columns of the client read, so a field missing from the columns is missing from the request too
	 * ({@see ClientDataProvider::closedClientFieldsOf()}). Asked of an entity type whose lists carry the fields
	 * of its clients only: elsewhere the prefix of a client starts a field of the record itself.
	 *
	 * @param int[]|null $categoryIds
	 * @return array{0: array<string, true>, 1: list<string>} normalized closed names and prefixes of a closed client
	 */
	private function closedFieldsOfClients(EntityType $entityType, ?array $categoryIds, int $readerId): array
	{
		if (!ClientDataProvider::isClientFieldsOwner($entityType->getId()))
		{
			return [[], []];
		}

		$closedOwnerNames = array_fill_keys(
			$this->availability->unavailableNames($entityType, $categoryIds, $readerId, NameDictionary::Legacy),
			true,
		);
		[$closedIds, $closedPrefixes] = ClientDataProvider::closedClientFieldsOf($closedOwnerNames, $readerId);

		$closed = [];
		foreach (array_keys($closedIds) as $fieldId)
		{
			$closed[$this->normalized($fieldId)] = true;
		}

		return [$closed, array_map(fn (string $prefix): string => $this->normalized($prefix), $closedPrefixes)];
	}

	/**
	 * @param list<string> $closedPrefixes
	 */
	private function addressesClosedClient(string $key, array $closedPrefixes): bool
	{
		if ($closedPrefixes === [])
		{
			return false;
		}

		foreach ($this->fieldNamesOfKey($key) as $name)
		{
			foreach ($closedPrefixes as $prefix)
			{
				if (str_starts_with($name, $prefix))
				{
					return true;
				}
			}
		}

		return false;
	}

	/**
	 * The closed names of the given dictionaries, as one set of normalized names.
	 *
	 * The dictionaries are chosen here rather than asked of the caller, because the contract of API-09
	 * has no place for them and a caller would then have to know the layers its own surface speaks.
	 * Which of them a surface needs is decided by the consumer of its keys, and asking for a second one
	 * is cheap where the consumer needs it: rule 6 of the decision counts the reads of the STORAGE, and
	 * a further dictionary adds none. The rules and the access codes underneath are read once and kept
	 * ({@see AvailabilityService}), and a dictionary is a projection of the canonical answer done in
	 * memory ({@see SurfaceAvailability::unavailableNames()}).
	 *
	 * @param int[]|null $categoryIds
	 * @return array<string, true>
	 */
	private function closedNames(
		EntityType $entityType,
		?array $categoryIds,
		int $readerId,
		NameDictionary ...$dictionaries,
	): array
	{
		$closed = [];
		foreach ($dictionaries as $dictionary)
		{
			$names = $this->availability->unavailableNames($entityType, $categoryIds, $readerId, $dictionary);
			foreach ($names as $name)
			{
				$closed[$this->normalized($name)] = true;
			}
		}

		return $closed;
	}

	/**
	 * The names of the fields a key of the request may address, normalized, and an empty array where the
	 * key addresses no field. The shape of the key is read off the key as it arrived - the tails of a
	 * value are lower case against upper case names and telling them apart is what keeps `CONTACT_NAME`
	 * whole - so the normalization comes after the reading and not before it.
	 *
	 * Both readings answer, the whole name and the one a tail was cut off, because the shape of a key is
	 * not certain. A key spelled all in lower case ends in what looks like a tail while it is a name of
	 * its own: `last_name` reads as `LAST` here and as the whole field `LAST_NAME` at the consumer
	 * ({@see \CSQLWhere::GetQueryEx()} upper cases the key it is given). Cutting by one reading alone
	 * lets such a key past the deny list; a field closed under either reading closes the key.
	 */
	private function fieldNamesOfKey(string $key): array
	{
		if (isset(self::SERVICE_KEYS[$key]))
		{
			return [];
		}

		$name = $this->withoutOperator($key);

		$names = [];
		foreach ([$name, $this->withoutValueSuffix($name)] as $reading)
		{
			if ($reading !== '')
			{
				$names[$this->normalized($reading)] = true;
			}
		}

		return array_keys($names);
	}

	/**
	 * @param array<string, true> $closed
	 */
	private function addressesClosedField(string $key, array $closed): bool
	{
		foreach ($this->fieldNamesOfKey($key) as $name)
		{
			if (isset($closed[$name]))
			{
				return true;
			}
		}

		return false;
	}

	/**
	 * The spelling both sides of the cut are brought to, and it is the one the consumer of the key
	 * uses: {@see \Bitrix\Main\ORM\Entity::hasField()} upper cases the name it is given through
	 * {@see \Bitrix\Main\Text\StringHelper::strtoupper()}, so `source_id` addresses the very column
	 * `SOURCE_ID` does. A set cutting by a deny list has to normalize its input the same way the
	 * consumer does, or the key survives the cut in any case but the one the set is spelled in and
	 * orders the page by a field closed to its reader.
	 */
	private function normalized(string $name): string
	{
		return mb_strtoupper($name);
	}

	private function withoutOperator(string $key): string
	{
		return ltrim($key, self::OPERATOR_CHARACTERS);
	}

	private function withoutValueSuffix(string $key): string
	{
		foreach (self::VALUE_SUFFIXES as $suffix)
		{
			if (strlen($key) > strlen($suffix) && str_ends_with($key, $suffix))
			{
				return substr($key, 0, -strlen($suffix));
			}
		}

		return $key;
	}
}
