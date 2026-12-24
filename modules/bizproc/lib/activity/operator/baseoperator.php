<?php

namespace Bitrix\Bizproc\Activity\Operator;

use Bitrix\Bizproc\BaseType;
use Bitrix\Bizproc\FieldType;

class BaseOperator
{
	protected $toCheck;
	protected $value;
	protected FieldType $fieldType;

	public static function getCode(): string
	{
		return 'BASE';
	}

	public static function getTitle(): string
	{
		return '';
	}

	public function __construct($toCheck, $value, FieldType $fieldType)
	{
		$this->fieldType = $fieldType;
		$this->toCheck = $toCheck;
		$this->value = $value;

		$this->fromUserIterator();
		$this->toBaseType();
	}

	/**
	 * A chain of employees is compared as the users of all its steps: the chain is expanded without keeping
	 * any step, and every operator goes on as with a field of users.
	 */
	private function fromUserIterator(): void
	{
		$typeClass = $this->fieldType->getTypeClass();
		if (!is_string($typeClass) || !is_a($typeClass, BaseType\UserIterator::class, true))
		{
			return;
		}

		$this->fieldType = clone $this->fieldType;
		$this->fieldType->setTypeClass(BaseType\User::class);
		$this->toCheck = self::expandUserIterator($this->toCheck);
	}

	private static function expandUserIterator(mixed $value): mixed
	{
		if ($value instanceof BaseType\Value\UserIterator)
		{
			return array_map(static fn(int $userId): string => 'user_' . $userId, $value->allUserIds());
		}

		if (!is_array($value))
		{
			return $value;
		}

		$expanded = [];
		foreach ($value as $item)
		{
			$item = self::expandUserIterator($item);
			array_push($expanded, ...(is_array($item) ? array_values($item) : [$item]));
		}

		return $expanded;
	}

	protected function toBaseType(): void
	{
		$baseType = $this->fieldType->getBaseType();
		$documentId = $this->fieldType->getDocumentId();
		if ($baseType === 'user')
		{
			$this->toCheck = \CBPHelper::extractUsers($this->toCheck, $documentId);
			$this->value = \CBPHelper::extractUsers($this->value, $documentId);
		}
		elseif ($baseType === 'select')
		{
			if (is_array($this->toCheck) && \CBPHelper::isAssociativeArray($this->toCheck))
			{
				$this->toCheck = array_keys($this->toCheck);
			}
		}
	}

	public function check(): bool
	{
		$toCheck = $this->valueToArray($this->toCheck);
		$value = $this->valueToArray($this->value);

		$result = false;

		$fieldCount = count($toCheck);
		$valueCount = count($value);
		for ($i = 0; $i < max($fieldCount, $valueCount); $i++)
		{
			$fieldI = ($fieldCount > $i) ? $toCheck[$i] : $toCheck[$fieldCount -1];
			$valueI = ($valueCount > $i) ? $value[$i] : $value[$valueCount - 1];

			[$valueI, $fieldI] = $this->normalizeZeroComparing($valueI, $fieldI);

			$result = $this->compare($fieldI, $valueI);

			if (!$result)
			{
				break;
			}
		}

		return $result;
	}

	protected function compare($toCheck, $value): bool
	{
		return $toCheck === $value;
	}

	protected function valueToArray($value): array
	{
		$value = is_array($value) ? $value : [$value];
		$value = \CBPHelper::isAssociativeArray($value) ? array_keys($value) : $value;
		if (empty($value))
		{
			$value = [null];
		}

		return $value;
	}

	protected function normalizeZeroComparing($value, $field): array
	{
		if ($value === '' && ($field === '0' || $field === 0.0))
		{
			return [null, null];
		}

		if (($value === '0' || $value === 0.0) && $field === '')
		{
			return [null, null];
		}

		return [$value, $field];
	}
}