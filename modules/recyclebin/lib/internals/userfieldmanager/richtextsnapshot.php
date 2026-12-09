<?php

declare(strict_types=1);

namespace Bitrix\Recyclebin\Internals\UserFieldManager;

use Closure;
use Throwable;

final readonly class RichTextSnapshot
{
	public const VERSION = 1;

	private function __construct(
		private array $data,
	)
	{
	}

	public static function fromArray(mixed $data, Closure $resolveFileIds): ?self
	{
		if (!is_array($data) || !self::hasExactKeys($data, ['version', 'field', 'values']))
		{
			return null;
		}
		$field = $data['field'];
		if (
			$data['version'] !== self::VERSION
			|| !is_array($field)
			|| !self::hasExactKeys($field, ['id', 'entityId', 'fieldName', 'multiple'])
			|| !is_int($field['id'])
			|| $field['id'] < 1
			|| !is_string($field['entityId'])
			|| $field['entityId'] === ''
			|| !is_string($field['fieldName'])
			|| $field['fieldName'] === ''
			|| !is_bool($field['multiple'])
			|| !is_array($data['values'])
			|| !array_is_list($data['values'])
			|| (!$field['multiple'] && count($data['values']) !== 1)
		)
		{
			return null;
		}
		$seenFileIds = [];
		foreach ($data['values'] as $index => $value)
		{
			if (
				!is_array($value)
				|| !self::hasExactKeys($value, ['valueIndex', 'bbcode', 'fileIds'])
				|| $value['valueIndex'] !== $index
				|| !is_string($value['bbcode'])
				|| !self::isValidFileIds($value['fileIds'])
			)
			{
				return null;
			}
			try
			{
				$resolvedFileIds = $resolveFileIds($field, $index, $value['bbcode']);
			}
			catch (Throwable)
			{
				return null;
			}
			if ($resolvedFileIds !== $value['fileIds'])
			{
				return null;
			}

			foreach ($value['fileIds'] as $fileId)
			{
				if (isset($seenFileIds[$fileId]))
				{
					return null;
				}
				$seenFileIds[$fileId] = true;
			}
		}

		return new self($data);
	}

	public function toArray(): array
	{
		return $this->data;
	}

	public function getValue(): string|array
	{
		$values = array_column($this->data['values'], 'bbcode');

		return $this->data['field']['multiple'] ? $values : $values[0];
	}

	private static function hasExactKeys(array $value, array $keys): bool
	{
		return count($value) === count($keys) && array_diff_key($value, array_flip($keys)) === [];
	}

	private static function isValidFileIds(mixed $fileIds): bool
	{
		if (!is_array($fileIds) || !array_is_list($fileIds))
		{
			return false;
		}
		$seen = [];
		foreach ($fileIds as $fileId)
		{
			if (!is_int($fileId) || $fileId < 1 || isset($seen[$fileId]))
			{
				return false;
			}
			$seen[$fileId] = true;
		}

		return true;
	}
}
