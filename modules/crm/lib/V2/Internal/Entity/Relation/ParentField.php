<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Internal\Entity\Relation;

use Bitrix\Crm\Service\Display\Field;

final readonly class ParentField
{
	private const COLUMN_ID_PREFIX = 'PARENT_FIELD_';

	public string $columnId;

	/**
	 * @param array $fieldInfo the user field description for a user field, Crm\Field::toArray() otherwise
	 */
	public function __construct(
		public int $parentEntityTypeId,
		public string $fieldName,
		public string $shortTitle,
		public string $fullTitle,
		public bool $isUserField,
		private array $fieldInfo,
	)
	{
		$this->columnId = self::makeColumnId($parentEntityTypeId, $fieldName);
	}

	public static function makeColumnId(int $parentEntityTypeId, string $fieldName): string
	{
		return self::COLUMN_ID_PREFIX . $parentEntityTypeId . '_' . $fieldName;
	}

	/**
	 * @return array{parentEntityTypeId: int, fieldName: string}|null
	 */
	public static function parseColumnId(string $columnId): ?array
	{
		if (!preg_match('/^' . self::COLUMN_ID_PREFIX . '([1-9]\d*)_(\S+)$/', $columnId, $matches))
		{
			return null;
		}

		return [
			'parentEntityTypeId' => (int)$matches[1],
			'fieldName' => $matches[2],
		];
	}

	public function createDisplayField(): Field
	{
		if ($this->isUserField)
		{
			return Field::createFromUserField($this->fieldName, $this->fieldInfo);
		}

		// the multiplicity of a base field is not taken from its description by Display
		$isMultiple = in_array(\CCrmFieldInfoAttr::Multiple, (array)($this->fieldInfo['ATTRIBUTES'] ?? []), true);

		return Field::createFromBaseField($this->fieldName, $this->fieldInfo)->setIsMultiple($isMultiple);
	}
}
