<?php

namespace Bitrix\BIConnector\Internal\Services\TableLink;

use Bitrix\BIConnector\DataSourceConnector\Rls\RlsFieldSupport;
use Bitrix\BIConnector\ExternalSource\Type;
use Bitrix\BIConnector\Internal\Entity\TableLink;
use Bitrix\BIConnector\Internal\Services\RowRule\CatalogTableDescriptionLoader;
use Bitrix\BIConnector\Internal\Services\RowRule\ExternalTableTypeReader;
use Bitrix\BIConnector\Internal\Services\RowRule\TableDescriptionLoaderInterface;
use Bitrix\Main\Error;
use Bitrix\Main\Result;

/**
 * Checks a link against the live descriptions of its tables; the saved links are checked by TableLinkGraph.
 */
class TableLinkValidator
{
	public const MAX_LENGTH = 250;

	/** The type of a field a link stands on; the window of a link offers the fields by it as well. */
	public const KEY_TYPE = 'int';
	/** Of the external datasets only the rows of these sources can be filtered by the keys of a parent. */
	public const CHILD_ALLOWED_SOURCES = [
		Type::System,
		Type::Csv,
		Type::Mysql,
		Type::Pgsql,
		Type::Clickhouse,
		Type::Rest,
		Type::Source1C,
	];
	/** Of the external datasets only these keep their rows in the database of the portal. */
	public const PARENT_ALLOWED_SOURCES = [Type::System, Type::Csv];
	/**
	 * The most keys of the parent rows a child outside the database of the portal is filtered by: they travel
	 * to its source as a list.
	 */
	public const EXTERNAL_KEY_LIMIT = 10000;

	private readonly TableDescriptionLoaderInterface $loader;
	private readonly ExternalTableTypeReader $types;

	public function __construct(
		?TableDescriptionLoaderInterface $loader = null,
		?ExternalTableTypeReader $types = null,
	)
	{
		$this->loader = $loader ?? new CatalogTableDescriptionLoader();
		$this->types = $types ?? new ExternalTableTypeReader();
	}

	/**
	 * @return Result With the first error found, see TableLinkError.
	 */
	public function validate(TableLink $link): Result
	{
		$result = new Result();
		$error = $this->findError($link);
		if ($error !== null)
		{
			$result->addError($error);
		}

		return $result;
	}

	private function findError(TableLink $link): ?Error
	{
		$tableCode = $link->getTableCode();
		$parentTableCode = $link->getParentTableCode();

		foreach ([$tableCode, $link->getFieldCode(), $parentTableCode, $link->getParentFieldCode()] as $value)
		{
			if ($value === '')
			{
				return TableLinkError::create(TableLinkError::REQUIRED);
			}
		}

		$table = $this->loader->load($tableCode);
		if ($table === null)
		{
			return TableLinkError::create(TableLinkError::TABLE_NOT_FOUND, ['tableCode' => $tableCode]);
		}

		$parentTable = $this->loader->load($parentTableCode);
		if ($parentTable === null)
		{
			return TableLinkError::create(TableLinkError::PARENT_NOT_FOUND, ['tableCode' => $parentTableCode]);
		}

		if ($tableCode === $parentTableCode)
		{
			return TableLinkError::create(TableLinkError::SAME_TABLE);
		}

		$sourceError = $this->checkSources($tableCode, $parentTableCode);
		if ($sourceError !== null)
		{
			return $sourceError;
		}

		return $this->checkKeyField($table, $tableCode, $link->getFieldCode())
			?? $this->checkKeyField($parentTable, $parentTableCode, $link->getParentFieldCode())
		;
	}

	private function checkSources(string $tableCode, string $parentTableCode): ?Error
	{
		$types = $this->types->getRawTypes([$tableCode, $parentTableCode]);

		return $this->checkSource($tableCode, $types, self::CHILD_ALLOWED_SOURCES)
			?? $this->checkSource($parentTableCode, $types, self::PARENT_ALLOWED_SOURCES)
		;
	}

	/**
	 * @param array<string, string> $types Raw source type of the external datasets, by table code.
	 * @param Type[] $allowedSources
	 */
	private function checkSource(string $tableCode, array $types, array $allowedSources): ?Error
	{
		if (!isset($types[$tableCode]))
		{
			return null;
		}

		$type = Type::tryFrom($types[$tableCode]);
		if ($type !== null && in_array($type, $allowedSources, true))
		{
			return null;
		}

		return TableLinkError::create(
			TableLinkError::SOURCE_NOT_SUPPORTED,
			['tableCode' => $tableCode, 'source' => $types[$tableCode]],
		);
	}

	/**
	 * Whether a link may stand on the field: the window of a link offers the fields by the same rule.
	 *
	 * @param array $field The field of the description of a table.
	 * @param array $groupKeys The GROUP of the description.
	 */
	public static function isKeyField(array $field, array $groupKeys): bool
	{
		return RlsFieldSupport::getType($field) === self::KEY_TYPE
			&& RlsFieldSupport::isApplicable($field, $groupKeys)
		;
	}

	private function checkKeyField(array $table, string $tableCode, string $fieldCode): ?Error
	{
		$fields = is_array($table['FIELDS'] ?? null) ? $table['FIELDS'] : [];
		$field = $fields[$fieldCode] ?? null;
		if (!is_array($field))
		{
			return TableLinkError::create(
				TableLinkError::FIELD_NOT_FOUND,
				['tableCode' => $tableCode, 'fieldCode' => $fieldCode],
			);
		}

		$groupKeys = is_array($table['GROUP'] ?? null) ? $table['GROUP'] : [];
		if (!self::isKeyField($field, $groupKeys))
		{
			return TableLinkError::create(
				TableLinkError::FIELD_NOT_SUPPORTED,
				['tableCode' => $tableCode, 'fieldCode' => $fieldCode],
			);
		}

		return null;
	}
}
