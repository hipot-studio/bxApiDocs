<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Internal\Service\SystemField;

use Bitrix\Crm\Component\EntityList\ClientDataProvider;
use Bitrix\Crm\Component\EntityList\ClientFieldHelper;
use Bitrix\Crm\V2\Internal\Entity\SystemField\NameDictionary;
use Bitrix\Crm\V2\Public\EntityType;
use Bitrix\Main\DI\ServiceLocator;

/**
 * REST 2.0 (`crm.deal.*`, `crm.lead.*`, `crm.contact.*`, `crm.company.*` and the rest of the proxies of
 * {@see \CCrmRestProxyBase}): the composition "for reading" apart from the composition "for writing"
 * (API-62). This is the one mechanism of that split in the transport - the types of a multifield come in
 * through the same dictionary ({@see Multifield\MultifieldDerivedNames}) and have no second one.
 *
 * Reading loses the fields closed to the reader: their descriptions, their values, their conditions and
 * their sorting keys. Writing is not touched by any method here - hiding does not block a write.
 *
 * **A closed name behaves as an unknown field**, and an unknown field is dropped by this transport
 * silently everywhere: a condition ({@see \CCrmRestProxyBase::internalizeFilterFields()}), a field of the
 * selection and a key of the sorting ({@see \CSqlUtil::PrepareSql()}). So is a closed one: the answer comes
 * without an error, and a filter by a closed field answers what the request without it answers. REST v3
 * answers the same name with an error (TPL-04) - the two transports differ on purpose.
 *
 * The names are those of the dictionary of REST 2.0, and a key of a condition is read the way the
 * transport reads it ({@see \CSqlUtil::GetFilterOperation()}) rather than the way the panel of a filter of
 * a list does ({@see ListRequestSanitizer}): the name that reaches the query is the name that is cut.
 *
 * **One instance serves one call of a method.** The answer is remembered by the entity type, the pipeline
 * and the reader, so the rows of one list are cut by one read; a proxy of the transport outlives a call
 * inside a batch and takes a fresh instance for the next one, so a setting saved in between (API-06) is
 * never answered from here with its old value. The pipeline is always a part of the key: two calls of one
 * batch for two pipelines get two sets.
 *
 * Nothing is thrown. With the switch of the availability off nothing is hidden and the storage is not
 * asked; administrators are released by the service of the availability itself.
 *
 * @internal
 */
final class Rest20FieldGuard
{
	private readonly SurfaceAvailability $availability;

	/** @var array<string, array<string, true>> entityTypeId|categories|reader => closed names in upper case */
	private array $closedNames = [];

	public function __construct(?SurfaceAvailability $availability = null)
	{
		$this->availability = $availability ?? ServiceLocator::getInstance()->get(SurfaceAvailability::class);
	}

	/**
	 * Whether anything at all may be closed to the reader in some pipeline of the entity type - the cheap
	 * question a method asks before it changes its query for the cut. False with the switch off and for an
	 * entity type without a single setting.
	 */
	public function mayCloseAnything(EntityType $entityType, int $readerId): bool
	{
		return $this->closedNames($entityType, null, $readerId) !== [];
	}

	/**
	 * The descriptions of the fields for `crm.<entity>.fields` without the closed ones. A method describing
	 * the fields knows no pipeline, and null asks for the union over every pipeline of the entity type.
	 *
	 * @param array<string, array<string, mixed>> $fieldsInfo
	 * @return array<string, array<string, mixed>>
	 */
	public function filterReadableFields(
		array $fieldsInfo,
		EntityType $entityType,
		?int $categoryId,
		int $readerId,
	): array
	{
		$closed = $this->closedNames($entityType, self::scope($categoryId), $readerId);

		return self::withoutClosedKeys($fieldsInfo, $closed);
	}

	/**
	 * The values of one record without the keys of the closed fields and of their derived views. Only the
	 * keys the descriptions publish are looked at: the rest is dropped by the transport anyway.
	 *
	 * @param array<string, mixed> $fields
	 * @param array<string, array<string, mixed>> $fieldsInfo
	 * @return array<string, mixed>
	 */
	public function filterOutgoingValues(
		array $fields,
		array $fieldsInfo,
		EntityType $entityType,
		?int $categoryId,
		int $readerId,
	): array
	{
		$closed = $this->closedNames($entityType, self::scope($categoryId), $readerId);
		if ($closed === [])
		{
			return $fields;
		}

		$publishedClosed = array_intersect_key(
			$closed,
			array_change_key_case(array_fill_keys(array_keys($fieldsInfo), true), CASE_UPPER),
		);

		return self::withoutClosedKeys($fields, $publishedClosed);
	}

	/**
	 * The pair "filter, order" without the conditions and the keys of the closed fields. Silent: the
	 * request goes on without them, as it goes on without an unknown field.
	 *
	 * @param int[]|null $categoryIds the pipelines of the selection; null - every pipeline of the entity type
	 * @return array{0: array, 1: array} the filter and the order
	 */
	public function dropFilterAndOrder(
		array $filter,
		array $order,
		EntityType $entityType,
		?array $categoryIds,
		int $readerId,
	): array
	{
		if ($filter === [] && $order === [])
		{
			return [$filter, $order];
		}

		$closed = $this->closedNames($entityType, $categoryIds, $readerId);
		if ($closed === [])
		{
			return [$filter, $order];
		}

		foreach (array_keys($filter) as $key)
		{
			if (is_string($key) && isset($closed[mb_strtoupper(self::fieldOfCondition($key))]))
			{
				unset($filter[$key]);
			}
		}

		foreach (array_keys($order) as $key)
		{
			if (is_string($key) && isset($closed[mb_strtoupper($key)]))
			{
				unset($order[$key]);
			}
		}

		return [$filter, $order];
	}

	/**
	 * The pair "filter, order" without the keys of the fields of a client closed to the reader. The query of a
	 * list joins the contact and the company of a record and sorts by their fields ({@see \CCrmDeal::GetFields()}:
	 * `CONTACT_SOURCE_ID`, `COMPANY_TYPE`; the name of the contact of a lead), so such a key orders the records by
	 * a value the reader does not see, and it goes the way a closed field of the record goes. The source is the
	 * one of the columns and the filter of the lists ({@see ClientDataProvider::closedClientFieldsOf()}): a closed
	 * field of the client over every category of the client, the whole client once the binding to it is closed.
	 *
	 * Only a key the descriptions of the record do not publish is looked at, and only a field the query joins
	 * from the client by the binding of the record is cut: a name with the prefix of a client may be a field of
	 * the record itself (`COMPANY_TITLE` of a lead).
	 *
	 * @param array<string, mixed> $ownFieldsInfo the descriptions of the fields of the record
	 * @param \Closure(): array<string, array> $sqlFieldsOfList the fields the query of the list knows by name
	 * @return array{0: array, 1: array} the filter and the order
	 */
	public function dropClientFilterAndOrder(
		array $filter,
		array $order,
		EntityType $entityType,
		array $ownFieldsInfo,
		\Closure $sqlFieldsOfList,
		int $readerId,
	): array
	{
		$ownNames = array_change_key_case($ownFieldsInfo, CASE_UPPER);
		$foreignNames = [];
		foreach ([...self::namesOfFilter($filter), ...self::namesOfOrder($order)] as $name)
		{
			if (!isset($ownNames[$name]))
			{
				$foreignNames[$name] = true;
			}
		}
		if ($foreignNames === [])
		{
			return [$filter, $order];
		}

		$sqlFields = array_change_key_case($sqlFieldsOfList(), CASE_UPPER);
		$clientFields = [];
		foreach (array_keys($foreignNames) as $name)
		{
			$clientField = is_array($sqlFields[$name] ?? null) ? self::clientFieldOf($sqlFields[$name]) : null;
			if ($clientField !== null)
			{
				$clientFields[$name] = $clientField;
			}
		}

		$closed = $this->closedClientFields($clientFields, $entityType, $readerId);
		if ($closed === [])
		{
			return [$filter, $order];
		}

		foreach (array_keys($filter) as $key)
		{
			if (is_string($key) && isset($closed[mb_strtoupper(self::fieldOfCondition($key))]))
			{
				unset($filter[$key]);
			}
		}

		foreach (array_keys($order) as $key)
		{
			if (is_string($key) && isset($closed[mb_strtoupper($key)]))
			{
				unset($order[$key]);
			}
		}

		return [$filter, $order];
	}

	/**
	 * @return list<string> names in upper case
	 */
	private static function namesOfFilter(array $filter): array
	{
		$names = [];
		foreach (array_keys($filter) as $key)
		{
			if (is_string($key))
			{
				$names[] = mb_strtoupper(self::fieldOfCondition($key));
			}
		}

		return $names;
	}

	/**
	 * @return list<string> names in upper case
	 */
	private static function namesOfOrder(array $order): array
	{
		return array_map('mb_strtoupper', array_filter(array_keys($order), 'is_string'));
	}

	/**
	 * The client a field of the query of a list is read from, and the column of the client it reads: a join of
	 * the table of contacts by `CONTACT_ID` of the record, of companies by `COMPANY_ID` (not `MYCOMPANY_ID`).
	 *
	 * @param array<string, mixed> $sqlField
	 * @return array{0: int, 1: string|null}|null the type of the client and the column; null - a field of no client
	 */
	private static function clientFieldOf(array $sqlField): ?array
	{
		$pattern = '/JOIN\s+b_crm_(contact|company)\s+(\w+)\s+ON\s+\w+\.(CONTACT|COMPANY)_ID\s*=\s*\2\.ID\b/i';
		if (
			!preg_match($pattern, (string)($sqlField['FROM'] ?? ''), $join)
			|| strcasecmp($join[1], $join[3]) !== 0
		)
		{
			return null;
		}

		$clientEntityTypeId = strcasecmp($join[1], 'contact') === 0 ? \CCrmOwnerType::Contact : \CCrmOwnerType::Company;
		$columnPattern = '/^' . preg_quote($join[2], '/') . '\.(\w+)$/';
		$column = preg_match($columnPattern, (string)($sqlField['FIELD'] ?? ''), $match)
			? mb_strtoupper($match[1])
			: null
		;

		return [$clientEntityTypeId, $column];
	}

	/**
	 * @param array<string, array{0: int, 1: string|null}> $clientFields the name of a key => the client and the column
	 * @return array<string, true> the names of the keys to drop
	 */
	private function closedClientFields(array $clientFields, EntityType $entityType, int $readerId): array
	{
		if ($clientFields === [])
		{
			return [];
		}

		$closedOwnerNames = array_fill_keys(
			$this->availability->unavailableNames($entityType, null, $readerId, NameDictionary::Legacy),
			true,
		);
		[$closedIds, $closedPrefixes] = ClientDataProvider::closedClientFieldsOf($closedOwnerNames, $readerId);
		if ($closedIds === [] && $closedPrefixes === [])
		{
			return [];
		}

		$closed = [];
		foreach ($clientFields as $name => [$clientEntityTypeId, $column])
		{
			$fieldHelper = new ClientFieldHelper($clientEntityTypeId);
			if (
				in_array($fieldHelper->getFieldPrefix(), $closedPrefixes, true)
				|| isset($closedIds[$name])
				|| ($column !== null && isset($closedIds[$fieldHelper->addPrefixToFieldId($column)]))
			)
			{
				$closed[$name] = true;
			}
		}

		return $closed;
	}

	/**
	 * @param int[]|null $categoryIds
	 * @return array<string, true>
	 */
	private function closedNames(EntityType $entityType, ?array $categoryIds, int $readerId): array
	{
		$categories = $categoryIds === null ? 'null' : implode(',', $categoryIds);
		$key = "{$entityType->getId()}|{$categories}|{$readerId}";

		if (!isset($this->closedNames[$key]))
		{
			$names = $this->availability->unavailableNames(
				$entityType,
				$categoryIds,
				$readerId,
				NameDictionary::Rest20,
			);
			$this->closedNames[$key] = array_fill_keys(array_map('mb_strtoupper', $names), true);
		}

		return $this->closedNames[$key];
	}

	private static function fieldOfCondition(string $key): string
	{
		return (string)(\CSqlUtil::GetFilterOperation($key)['FIELD'] ?? $key);
	}

	/**
	 * @param array<string, mixed> $items
	 * @param array<string, true> $closed names in upper case
	 * @return array<string, mixed>
	 */
	private static function withoutClosedKeys(array $items, array $closed): array
	{
		if ($closed === [])
		{
			return $items;
		}

		foreach (array_keys($items) as $key)
		{
			if (isset($closed[mb_strtoupper((string)$key)]))
			{
				unset($items[$key]);
			}
		}

		return $items;
	}

	/**
	 * @return int[]|null
	 */
	private static function scope(?int $categoryId): ?array
	{
		return $categoryId === null ? null : [$categoryId];
	}
}
