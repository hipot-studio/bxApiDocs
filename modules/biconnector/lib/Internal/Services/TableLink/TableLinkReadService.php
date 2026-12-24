<?php

namespace Bitrix\BIConnector\Internal\Services\TableLink;

use Bitrix\BIConnector\Access\Permission\PermissionDictionary;
use Bitrix\BIConnector\Access\TableGroup\TableGroupBindingTable;
use Bitrix\BIConnector\DataSource\FieldKind;
use Bitrix\BIConnector\DataSourceConnector\Rls\RlsFieldSupport;
use Bitrix\BIConnector\ExternalSource\Type;
use Bitrix\BIConnector\Internal\Entity\TableLink;
use Bitrix\BIConnector\Internal\Repository\TableLinkRepository;
use Bitrix\BIConnector\Internal\Services\RowRule\ExternalTableTypeReader;
use Bitrix\BIConnector\Internal\Services\RowRule\FieldDescriptorReader;
use Bitrix\BIConnector\Internal\Services\RowRule\TableDescriptionLoaderInterface;
use Bitrix\Main\Error;
use Bitrix\Main\Result;

/**
 * Reads the links between table rows for the window of a link and for the marks of the rights slider.
 *
 * A saved link is shown as it is: the writes check it, and what it stands on does not change after them - the tables
 * of the product are fixed, the type of a field of a dataset cannot be changed and a parent cannot be deleted. The
 * descriptions and the source types are read once for the life of the instance, the descriptions of a call in one
 * batch; the saved links are read once per call.
 */
class TableLinkReadService
{
	public const SOURCE_SYSTEM = 'system';

	private const DEFAULT_KEY = 'ID';
	private const PRIMARY_MARK = 'Y';
	private const CODES_CHUNK_SIZE = 500;

	private readonly TableLinkRepository $repository;
	private readonly MemoTableDescriptionLoader|BatchTableDescriptionLoader $loader;
	private readonly MemoExternalTableTypeReader $types;
	private readonly TableLinkErrorPresenter $presenter;
	private readonly WidenRoleReader $widenRoles;
	private readonly TableTitleReader $titleReader;

	/** @var array<string, string>|null */
	private ?array $titles = null;

	private ?FieldDescriptorReader $descriptors = null;

	public function __construct(
		?TableLinkRepository $repository = null,
		?TableDescriptionLoaderInterface $loader = null,
		?ExternalTableTypeReader $types = null,
		?TableLinkErrorPresenter $presenter = null,
		?TableTitleReader $titleReader = null,
		?WidenRoleReader $widenRoles = null,
	)
	{
		$this->repository = $repository ?? new TableLinkRepository();
		$this->loader = match (true)
		{
			$loader === null => new BatchTableDescriptionLoader(),
			$loader instanceof MemoTableDescriptionLoader, $loader instanceof BatchTableDescriptionLoader => $loader,
			default => new MemoTableDescriptionLoader($loader),
		};
		$this->types = $types instanceof MemoExternalTableTypeReader
			? $types
			: new MemoExternalTableTypeReader($types)
		;
		$this->presenter = $presenter ?? new TableLinkErrorPresenter();
		$this->titleReader = $titleReader ?? new TableTitleReader();
		$this->widenRoles = $widenRoles ?? new WidenRoleReader();
	}

	/**
	 * @param string[] $tableCodes
	 *
	 * @return array{links: array<string, array>, tables: array<string, array>} Links of the linked tables among them
	 *     and the availability of every one of them, by table code.
	 */
	public function getLinks(array $tableCodes): array
	{
		return $this->buildLinks(self::normalizeCodes($tableCodes));
	}

	/**
	 * Saved links and the availability of every table of the catalog, read at once for the popup of a group: the
	 * catalog is not a list the client sends, so no limit of getLinks() applies; the types, the descriptions and the
	 * groups are read in batches.
	 *
	 * @return array{links: array<string, array>, tables: array<string, array>} The answer of getLinks() for the
	 *     whole catalog.
	 */
	public function getCatalogLinks(): array
	{
		return $this->buildLinks(array_map('strval', array_keys($this->getTitles())));
	}

	/**
	 * The parents the table can get: the tables of the catalog with a key that keep the chain within the depth, by
	 * name, with their groups. None when the table cannot be linked.
	 *
	 * @return list<array{code: string, name: string, source: string, groups: list<array{id: string, name: string}>}>
	 */
	public function getLinkParents(string $tableCode): array
	{
		$snapshot = $this->createSnapshot();
		$codes = array_values(array_unique([$tableCode, ...array_map('strval', array_keys($this->getTitles()))]));
		foreach (array_chunk($codes, self::CODES_CHUNK_SIZE) as $chunk)
		{
			$this->types->preload($chunk);
		}
		if ($this->findUnavailability($tableCode, $snapshot) !== null)
		{
			return [];
		}

		$parents = $this->getParents($tableCode, $snapshot);
		$this->preloadDescriptions(array_column($parents, 'code'));
		// What cannot be picked is not offered: a parent without a key would end in an empty list of keys.
		$parents = array_values(array_filter(
			$parents,
			fn(array $parent): bool => $this->hasKey($parent['code']),
		));
		$groups = $this->getGroups(array_column($parents, 'code'));

		return array_map(
			static fn(array $parent): array => [...$parent, 'groups' => $groups[$parent['code']] ?? []],
			$parents,
		);
	}

	/**
	 * The fields of the table a link can stand on, in the order of the description. None when the table cannot be
	 * linked.
	 *
	 * @return list<array> The fields of getFields() that are compatible.
	 */
	public function getLinkFields(string $tableCode): array
	{
		$snapshot = $this->createSnapshot();
		$this->types->preload([$tableCode]);
		if ($this->findUnavailability($tableCode, $snapshot) !== null)
		{
			return [];
		}

		$this->preloadDescriptions([$tableCode]);

		return array_values(array_filter(
			$this->getFields($tableCode),
			static fn(array $field): bool => $field['compatible'],
		));
	}

	/**
	 * @return Result Data: {parentTableCode, keys, defaultKey}. A parent the table cannot get gives the error
	 *     of the link service about it: PARENT_NOT_FOUND, SAME_TABLE, SOURCE_NOT_SUPPORTED, CYCLE or TOO_DEEP.
	 */
	public function getParentKeys(string $parentTableCode, string $tableCode): Result
	{
		$snapshot = $this->createSnapshot();
		$this->types->preload([$parentTableCode, $tableCode]);
		$this->preloadDescriptions([$parentTableCode, $tableCode]);

		return $this->buildParentKeys($parentTableCode, $tableCode, $snapshot);
	}

	/**
	 * Whom removing or changing the saved link of the table would give the rows the parent hides now, by the saved
	 * rights. The save counts the roles again: the rights may change before it.
	 *
	 * @return array{tableCode: string, tableName: string, parentTableCode: string, parentName: string,
	 *     roles: list<array{id: int, name: string, parentAccess: string, ruleCount: int,
	 *     dependentTableCodes: list<string>, dependentTables: list<string>}>}|null Null - the table has no link.
	 *     dependentTables - the names of the descendants that open for the role too, as dependentTableCodes.
	 */
	public function getWidenRoles(string $tableCode): ?array
	{
		$link = $this->repository->findByTableCode($tableCode);
		if ($link === null)
		{
			return null;
		}

		$parentTableCode = $link->getParentTableCode();

		return [
			'tableCode' => $tableCode,
			'tableName' => $this->getTitle($tableCode),
			'parentTableCode' => $parentTableCode,
			'parentName' => $this->getTitle($parentTableCode),
			'roles' => array_map(
				fn(array $role): array => [
					...$role,
					'dependentTables' => array_map($this->getTitle(...), $role['dependentTableCodes']),
				],
				$this->widenRoles->read($tableCode, $parentTableCode),
			),
		];
	}

	/**
	 * The links of the whole catalog for the rights slider: the marks of its rows and the popup of a group opened
	 * from it are drawn from them, so the popup reads nothing more.
	 *
	 * @return array{links: list<array>, tables: array<string, array>} The links as getLinks() gives them, in the
	 *     order of the code of the child table; the availability of every table of the catalog.
	 */
	public function getSliderLinks(): array
	{
		$catalog = $this->getCatalogLinks();
		ksort($catalog['links'], SORT_STRING);

		return [
			'links' => array_values($catalog['links']),
			'tables' => $catalog['tables'],
		];
	}

	/**
	 * @param string[] $tableCodes Normalized.
	 *
	 * @return array{links: array<string, array>, tables: array<string, array>}
	 */
	private function buildLinks(array $tableCodes): array
	{
		$snapshot = $this->createSnapshot();
		$links = $snapshot->findByTableCodes($tableCodes);

		foreach (array_chunk($tableCodes, self::CODES_CHUNK_SIZE) as $chunk)
		{
			$this->types->preload($chunk);
		}
		$this->preloadDescriptions([...array_keys($links), ...$this->getParentCodes($links)]);
		$groups = $this->getGroups($this->getParentCodes($links));

		$result = ['links' => [], 'tables' => []];
		foreach ($tableCodes as $tableCode)
		{
			if (isset($links[$tableCode]))
			{
				$result['links'][$tableCode] = $this->buildLink($links[$tableCode], $groups);
			}
			$result['tables'][$tableCode] = $this->buildAvailability($this->findUnavailability($tableCode, $snapshot));
		}

		return $result;
	}

	/**
	 * @param array<string, list<array{id: string, name: string}>> $groups Groups by table code.
	 */
	private function buildLink(TableLink $link, array $groups): array
	{
		$tableCode = $link->getTableCode();
		$parentTableCode = $link->getParentTableCode();

		return [
			'tableCode' => $tableCode,
			'fieldCode' => $link->getFieldCode(),
			'fieldName' => $this->getFieldName($tableCode, $link->getFieldCode()),
			'parentTableCode' => $parentTableCode,
			'parentName' => $this->getTitle($parentTableCode),
			'parentFieldCode' => $link->getParentFieldCode(),
			'parentFieldName' => $this->getFieldName($parentTableCode, $link->getParentFieldCode()),
			'ownerTypeField' => $this->getOwnerTypeField($tableCode, $link->getFieldCode()),
			'isSystem' => self::isSystem($link),
			'parentGroups' => $groups[$parentTableCode] ?? [],
		];
	}

	/**
	 * A seeded link stays a system one after a person changes it: the link service keeps its author.
	 */
	private static function isSystem(TableLink $link): bool
	{
		return $link->getCreatedById() === 0;
	}

	/**
	 * Why the table cannot be linked to a parent; null - it can.
	 */
	private function findUnavailability(string $tableCode, TableLinkRepository $snapshot): ?Error
	{
		if (!isset($this->getTitles()[$tableCode]))
		{
			return TableLinkError::create(TableLinkError::TABLE_NOT_FOUND, ['tableCode' => $tableCode]);
		}

		if (!$this->isSourceAllowed($tableCode, TableLinkValidator::CHILD_ALLOWED_SOURCES))
		{
			return TableLinkError::create(
				TableLinkError::SOURCE_NOT_SUPPORTED,
				['tableCode' => $tableCode, 'source' => $this->getSource($tableCode)],
			);
		}

		if ((new TableLinkGraph($snapshot))->getDepthBelow($tableCode) >= TableLinkGraph::MAX_DEPTH)
		{
			return TableLinkError::create(
				TableLinkError::TOO_DEEP,
				['tableCode' => $tableCode, 'limit' => TableLinkGraph::MAX_DEPTH],
			);
		}

		return null;
	}

	private function buildAvailability(?Error $unavailability): array
	{
		return [
			'available' => $unavailability === null,
			'reason' => $unavailability === null ? null : $this->presenter->reason($unavailability),
		];
	}

	/**
	 * The tables of the catalog the table can be linked to, by name: a parent with a link of its own is offered while
	 * the chain stays within the depth; the descendants of the table are not, they would close a cycle.
	 *
	 * @return list<array{code: string, name: string, source: string}>
	 */
	private function getParents(string $tableCode, TableLinkRepository $snapshot): array
	{
		$graph = new TableLinkGraph($snapshot);
		$depthBelow = $graph->getDepthBelow($tableCode);

		$parents = [];
		foreach ($this->getTitles() as $code => $name)
		{
			$code = (string)$code;
			if (
				$code === $tableCode
				|| !$this->isSourceAllowed($code, TableLinkValidator::PARENT_ALLOWED_SOURCES)
				|| $graph->check($tableCode, $code, $depthBelow) !== null
			)
			{
				continue;
			}

			$parents[] = ['code' => $code, 'name' => $name, 'source' => $this->getSource($code)];
		}

		usort(
			$parents,
			static fn(array $left, array $right): int
				=> [$left['name'], $left['code']] <=> [$right['name'], $right['code']],
		);

		return $parents;
	}

	private function buildParentKeys(
		string $parentTableCode,
		string $tableCode,
		TableLinkRepository $snapshot,
	): Result
	{
		$result = new Result();
		$error = $this->findParentError($parentTableCode, $tableCode, $snapshot);
		if ($error !== null)
		{
			return $result->addError($error);
		}

		$keys = $this->getFields($parentTableCode);
		$link = $snapshot->findByTableCode($tableCode);
		$savedKey = $link !== null && $link->getParentTableCode() === $parentTableCode
			? $link->getParentFieldCode()
			: null
		;

		return $result->setData([
			'parentTableCode' => $parentTableCode,
			'keys' => $keys,
			'defaultKey' => self::findDefaultKey($keys, $savedKey),
		]);
	}

	private function findParentError(
		string $parentTableCode,
		string $tableCode,
		TableLinkRepository $snapshot,
	): ?Error
	{
		$customData = ['tableCode' => $parentTableCode];
		if (!isset($this->getTitles()[$parentTableCode]))
		{
			return TableLinkError::create(TableLinkError::PARENT_NOT_FOUND, $customData);
		}

		if ($parentTableCode === $tableCode)
		{
			return TableLinkError::create(TableLinkError::SAME_TABLE, $customData);
		}

		if (!$this->isSourceAllowed($parentTableCode, TableLinkValidator::PARENT_ALLOWED_SOURCES))
		{
			return TableLinkError::create(
				TableLinkError::SOURCE_NOT_SUPPORTED,
				[...$customData, 'source' => $this->getSource($parentTableCode)],
			);
		}

		$error = (new TableLinkGraph($snapshot))->check($tableCode, $parentTableCode);
		if ($error?->getCode() === TableLinkError::TOO_DEEP)
		{
			// The chain is too long through this parent: the error is about it, as the other errors of the parent.
			return TableLinkError::create(
				TableLinkError::TOO_DEEP,
				[...$customData, 'limit' => TableLinkGraph::MAX_DEPTH],
			);
		}

		return $error;
	}

	/**
	 * The saved key of the same parent, then the first compatible primary field, then ID when it is compatible.
	 *
	 * @param list<array{code: string, compatible: bool, isUnique: bool}> $keys
	 */
	private static function findDefaultKey(array $keys, ?string $savedKey): ?string
	{
		$compatible = array_filter($keys, static fn(array $key): bool => $key['compatible']);
		$codes = array_column($compatible, 'code');

		if ($savedKey !== null && in_array($savedKey, $codes, true))
		{
			return $savedKey;
		}

		foreach ($compatible as $key)
		{
			if ($key['isUnique'])
			{
				return $key['code'];
			}
		}

		return in_array(self::DEFAULT_KEY, $codes, true) ? self::DEFAULT_KEY : null;
	}

	/**
	 * Every field of the description, in its order, with whether a link can stand on it.
	 *
	 * @return list<array{code: string, name: string, type: string, typeName: string, compatible: bool,
	 *     isUnique: bool, reason: array|null, ownerTypeField: string|null, ownerTypeFieldName: string|null,
	 *     isPerson: bool}> isPerson - the field holds the id of an employee, as the selector of the row rules tells.
	 */
	private function getFields(string $tableCode): array
	{
		$table = $this->loader->load($tableCode) ?? [];
		$fields = is_array($table['FIELDS'] ?? null) ? $table['FIELDS'] : [];
		$groupKeys = is_array($table['GROUP'] ?? null) ? $table['GROUP'] : [];
		$fieldCodes = array_map('strval', array_keys($fields));

		$result = [];
		foreach ($fields as $code => $field)
		{
			if (!is_array($field))
			{
				continue;
			}

			$code = (string)$code;
			$type = RlsFieldSupport::getType($field);
			$reason = null;
			if ($type !== TableLinkValidator::KEY_TYPE)
			{
				$reason = TableLinkError::create(
					TableLinkError::FIELD_TYPE,
					['tableCode' => $tableCode, 'fieldCode' => $code, 'type' => $type],
				);
			}
			elseif (!RlsFieldSupport::isApplicable($field, $groupKeys))
			{
				$reason = TableLinkError::create(
					TableLinkError::FIELD_NOT_SUPPORTED,
					['tableCode' => $tableCode, 'fieldCode' => $code],
				);
			}

			$ownerTypeField = OwnerTypeFieldResolver::resolve($tableCode, $code, $fieldCodes);
			$result[] = [
				'code' => $code,
				'name' => self::getDescribedName($field, $code),
				'type' => $type,
				'typeName' => $this->presenter->typeName($type),
				'compatible' => $reason === null,
				'isUnique' => ($field['IS_PRIMARY'] ?? null) === self::PRIMARY_MARK,
				'reason' => $reason === null ? null : $this->presenter->reason($reason),
				'ownerTypeField' => $ownerTypeField,
				'ownerTypeFieldName' => $ownerTypeField === null
					? null
					: self::getDescribedName((array)($fields[$ownerTypeField] ?? []), $ownerTypeField),
				'isPerson' => $this->isPerson($tableCode, $code),
			];
		}

		return $result;
	}

	/**
	 * Whether the table has a field a link can stand on: the same rules getFields() marks a field compatible by.
	 */
	private function hasKey(string $tableCode): bool
	{
		$table = $this->loader->load($tableCode) ?? [];
		$fields = is_array($table['FIELDS'] ?? null) ? $table['FIELDS'] : [];
		$groupKeys = is_array($table['GROUP'] ?? null) ? $table['GROUP'] : [];
		foreach ($fields as $field)
		{
			if (is_array($field) && TableLinkValidator::isKeyField($field, $groupKeys))
			{
				return true;
			}
		}

		return false;
	}

	private function isPerson(string $tableCode, string $fieldCode): bool
	{
		$this->descriptors ??= new FieldDescriptorReader($this->loader);

		return $this->descriptors->getField($tableCode, $fieldCode)?->kind === FieldKind::EMPLOYEE;
	}

	private function getOwnerTypeField(string $tableCode, string $fieldCode): ?string
	{
		$fields = $this->loader->load($tableCode)['FIELDS'] ?? null;

		return is_array($fields)
			? OwnerTypeFieldResolver::resolve($tableCode, $fieldCode, array_map('strval', array_keys($fields)))
			: null
		;
	}

	private function getFieldName(string $tableCode, string $fieldCode): string
	{
		$field = $this->loader->load($tableCode)['FIELDS'][$fieldCode] ?? null;

		return is_array($field) ? self::getDescribedName($field, $fieldCode) : $fieldCode;
	}

	private static function getDescribedName(array $field, string $code): string
	{
		$name = $field['FIELD_DESCRIPTION'] ?? null;

		return is_string($name) && $name !== '' ? $name : $code;
	}

	/**
	 * @param Type[] $allowedSources
	 */
	private function isSourceAllowed(string $tableCode, array $allowedSources): bool
	{
		$rawType = $this->types->getRawTypes([$tableCode])[$tableCode] ?? null;
		if ($rawType === null)
		{
			return true;
		}

		$type = Type::tryFrom($rawType);

		return $type !== null && in_array($type, $allowedSources, true);
	}

	/**
	 * The source of an external dataset, or "system" for a table of the product.
	 */
	private function getSource(string $tableCode): string
	{
		return $this->types->getRawTypes([$tableCode])[$tableCode] ?? self::SOURCE_SYSTEM;
	}

	/**
	 * @param string[] $tableCodes
	 *
	 * @return array<string, list<array{id: string, name: string}>> The groups of the tables, by table code,
	 *     in the order of the groups.
	 */
	private function getGroups(array $tableCodes): array
	{
		$groups = [];
		foreach (array_chunk(self::normalizeCodes($tableCodes), self::CODES_CHUNK_SIZE) as $chunk)
		{
			$bindings = TableGroupBindingTable::getList([
				'select' => ['TABLE_CODE', 'GROUP_ID', 'GROUP_NAME' => 'GROUP.NAME'],
				'filter' => ['@TABLE_CODE' => $chunk],
				'order' => ['GROUP.SORT' => 'ASC', 'GROUP_ID' => 'ASC'],
			]);
			while ($binding = $bindings->fetch())
			{
				if ($binding['GROUP_NAME'] === null)
				{
					continue;
				}

				$groups[(string)$binding['TABLE_CODE']][] = [
					'id' => PermissionDictionary::getTableGroupPermissionId((int)$binding['GROUP_ID']),
					'name' => (string)$binding['GROUP_NAME'],
				];
			}
		}

		return $groups;
	}

	/**
	 * The descriptions the call is going to ask for, loaded in one batch when the loader can do it.
	 *
	 * @param string[] $tableCodes
	 */
	private function preloadDescriptions(array $tableCodes): void
	{
		if (!$this->loader instanceof BatchTableDescriptionLoader)
		{
			return;
		}

		$this->loader->preload(self::normalizeCodes($tableCodes));
	}

	/**
	 * @param TableLink[] $links
	 *
	 * @return string[]
	 */
	private function getParentCodes(array $links): array
	{
		return array_values(array_map(static fn(TableLink $link): string => $link->getParentTableCode(), $links));
	}

	private function getTitle(string $tableCode): string
	{
		return $this->getTitles()[$tableCode] ?? $tableCode;
	}

	/**
	 * @return array<string, string>
	 */
	private function getTitles(): array
	{
		$this->titles ??= $this->titleReader->getTitles();

		return $this->titles;
	}

	/**
	 * Every saved link read by one query, for the checks of a call to walk in memory.
	 */
	private function createSnapshot(): TableLinkSnapshot
	{
		return new TableLinkSnapshot($this->repository->findAll());
	}

	/**
	 * @return string[]
	 */
	private static function normalizeCodes(array $codes): array
	{
		$codes = array_map(static fn(mixed $code): string => is_scalar($code) ? (string)$code : '', $codes);

		return array_values(array_unique(array_filter($codes, static fn(string $code): bool => $code !== '')));
	}
}
