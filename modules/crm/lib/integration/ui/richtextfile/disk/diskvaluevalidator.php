<?php

declare(strict_types=1);

namespace Bitrix\Crm\Integration\UI\RichTextFile\Disk;

use Closure;

final class DiskValueValidator
{
	public const MAX_OCCURRENCES = 50;

	/**
	 * Both callbacks return maps of permitted IDs and must check the current user, CRM field and scope.
	 * The saved callback additionally checks that each ID occurs in the old value of this UF.
	 */
	public function __construct(
		private readonly Closure $authorizeSaved,
		private readonly Closure $authorizeNew,
		private readonly DiskValueParser $parser = new DiskValueParser(),
	)
	{
	}

	/** @param list<string> $values */
	public function validate(array $values, mixed $oldValues): DiskValueValidationResult
	{
		$oldIds = $this->collectOldIds($oldValues);
		$parsedValues = [];
		$savedIds = [];
		$newIds = [];
		foreach ($values as $value)
		{
			if (!is_string($value))
			{
				return DiskValueValidationResult::invalid('invalid-value');
			}
			$parsed = $this->parser->parse($value);
			if ($parsed->invalidFragments !== [] || $parsed->occurrenceCount > self::MAX_OCCURRENCES)
			{
				return DiskValueValidationResult::invalid('invalid-syntax-or-limit');
			}
			$parsedValues[] = $parsed;
			foreach ($parsed->uniqueFileIds as $id)
			{
				if (str_starts_with($id, 'n'))
				{
					$newIds[$id] = true;
				}
				else
				{
					$savedIds[$id] = true;
				}
			}
		}

		$oldIds = array_intersect_key($savedIds, $oldIds);
		$authorizedSaved = $oldIds === [] ? [] : ($this->authorizeSaved)(array_map('strval', array_keys($oldIds)));
		$authorizedNew = $newIds === [] ? [] : ($this->authorizeNew)(array_keys($newIds));
		if (!is_array($authorizedSaved) || !is_array($authorizedNew))
		{
			return DiskValueValidationResult::invalid('invalid-authorization');
		}

		$allowed = [];
		$newOrigins = [];
		foreach ($oldIds as $id => $_)
		{
			if (($authorizedSaved[$id] ?? false) === true)
			{
				$allowed[$id] = true;
			}
		}
		foreach ($newIds as $id => $_)
		{
			$authorization = $authorizedNew[$id] ?? false;
			if ($authorization === true || in_array($authorization, ['upload', 'selected'], true))
			{
				$allowed[$id] = true;
				if (is_string($authorization))
				{
					$newOrigins[$id] = $authorization;
				}
			}
		}

		$filteredValues = [];
		$removedIds = [];
		$activeIds = [];
		foreach ($parsedValues as $parsed)
		{
			$filteredValues[] = $this->filterValue($parsed, $allowed, $removedIds, $activeIds);
		}

		return DiskValueValidationResult::accepted(
			$filteredValues,
			array_map('strval', array_keys($removedIds)),
			array_map('strval', array_keys($activeIds)),
			array_intersect_key($newOrigins, $activeIds),
		);
	}

	private function collectOldIds(mixed $oldValues): array
	{
		$ids = [];
		foreach ((is_array($oldValues) ? $oldValues : [$oldValues]) as $value)
		{
			if (!is_string($value))
			{
				continue;
			}
			foreach ($this->parser->parse($value)->uniqueFileIds as $id)
			{
				if (!str_starts_with($id, 'n'))
				{
					$ids[$id] = true;
				}
			}
		}

		return $ids;
	}

	private function filterValue(
		DiskValueParseResult $parsed,
		array $allowed,
		array &$removedIds,
		array &$activeIds,
	): string
	{
		$result = '';
		$offset = 0;
		$removed = false;
		foreach ($parsed->nodes as $node)
		{
			$part = substr($parsed->value, $offset, $node->offset - $offset);
			$result = $this->appendPart($result, $part, $removed);
			$removed = false;
			if (isset($allowed[$node->fileId]))
			{
				$result .= substr($parsed->value, $node->offset, $node->length);
				$activeIds[$node->fileId] = true;
			}
			else
			{
				$removedIds[$node->fileId] = true;
				$removed = true;
			}
			$offset = $node->offset + $node->length;
		}

		return $this->appendPart($result, substr($parsed->value, $offset), $removed);
	}

	private function appendPart(string $result, string $part, bool $removed): string
	{
		if (
			$removed
			&& preg_match('/[\p{L}\p{N}]$/u', $result) === 1
			&& preg_match('/^[\p{L}\p{N}]/u', $part) === 1
		)
		{
			$result .= ' ';
		}

		return $result . $part;
	}
}
