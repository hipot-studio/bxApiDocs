<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Public\Service\File;

use Bitrix\Bizproc\FieldType;

/**
 * Splits the raw value of a «File» attachment of an activity into ids of Disk objects and the other values.
 *
 * A value is an id of a Disk object when the property it comes from is of the type S:DiskFile and the document
 * of the workflow knows no such type: the engine then leaves the id as it is, and the number would otherwise be
 * taken for an id of b_file. The type of the source is what tells, never the value: numbers of b_file and of
 * Disk objects overlap. Where the document knows the type (a workflow of a list), its own conversion is left
 * as it was. Rights are not checked here: every consumer applies the policy of its «Disk» mode.
 */
final class FileAttachmentValueClassifier
{
	private const DISK_FILE_TYPE = 'S:DiskFile';

	public function classify(\CBPActivity $activity, mixed $rawValue): FileAttachmentValues
	{
		$isDiskFileSource = $this->createDiskFileSourceDetector($activity);
		$rawValue = $this->dropFormulasReferringToDiskFiles($activity, $rawValue, $isDiskFileSource);

		$diskValues = [];
		$parsed = $activity->parseValue(
			$rawValue,
			FieldType::FILE,
			static function ($objectName, $fieldName, $property, $result) use ($isDiskFileSource, &$diskValues) {
				if (!$isDiskFileSource($property))
				{
					return $result;
				}

				$diskValues[] = $result;

				// a whole expression vanishes, an expression inside a text leaves an empty string
				return null;
			},
		);

		return new FileAttachmentValues(
			$this->normalizeDiskObjectIds($diskValues),
			\CBPHelper::makeArrayFlat($this->removeNulls((array)$parsed)),
		);
	}

	private function createDiskFileSourceDetector(\CBPActivity $activity): \Closure
	{
		$documentType = $activity->getDocumentType();
		$documentService = $activity->workflow?->getService('DocumentService');
		if (!$documentService instanceof \CBPDocumentService)
		{
			$documentService = \CBPRuntime::getRuntime()->getDocumentService();
		}

		$known = null;

		return static function ($property) use ($documentType, $documentService, &$known): bool {
			if (!is_array($property) || ($property['Type'] ?? null) !== self::DISK_FILE_TYPE)
			{
				return false;
			}

			$known ??= is_array($documentType) && $documentType
				&& $documentService->getFieldTypeObject($documentType, $property) !== null;

			return !$known;
		};
	}

	/**
	 * The calculator resolves its variables without the decorator, so a formula referring to a Disk source would
	 * hand the id on as a number. Such a formula is replaced by an empty string as a whole.
	 */
	private function dropFormulasReferringToDiskFiles(
		\CBPActivity $activity,
		mixed $value,
		\Closure $isDiskFileSource,
	): mixed
	{
		if (is_array($value))
		{
			foreach ($value as $key => $item)
			{
				$value[$key] = $this->dropFormulasReferringToDiskFiles($activity, $item, $isDiskFileSource);
			}

			return $value;
		}

		if (!is_string($value))
		{
			return $value;
		}

		// dropping an inner formula may glue the text around it into a new one, so it is repeated until nothing
		// changes; every step makes the string shorter
		do
		{
			if (preg_match(\CBPActivity::CalcPattern, $value))
			{
				return $this->refersToDiskFile($activity, $value, $isDiskFileSource) ? '' : $value;
			}

			$previous = $value;
			$value = (string)preg_replace_callback(
				\CBPActivity::CalcInlinePattern,
				fn(array $matches): string => $this->refersToDiskFile($activity, $matches[1], $isDiskFileSource)
					? $matches[2]
					: $matches[0],
				$value,
			);
		}
		while ($value !== $previous);

		return $value;
	}

	private function refersToDiskFile(\CBPActivity $activity, string $formula, \Closure $isDiskFileSource): bool
	{
		if (!preg_match_all(\CBPActivity::ValueInlinePattern, $formula, $references, PREG_SET_ORDER))
		{
			return false;
		}

		$found = false;
		$probe = static function ($objectName, $fieldName, $property, $result) use ($isDiskFileSource, &$found) {
			$found = $found || $isDiskFileSource($property);

			return $result;
		};

		foreach ($references as $reference)
		{
			$activity->parseValue('{=' . $reference['object'] . ':' . $reference['field'] . '}', null, $probe);
			if ($found)
			{
				return true;
			}
		}

		return false;
	}

	/** @return list<int> */
	private function normalizeDiskObjectIds(array $values): array
	{
		$ids = [];
		array_walk_recursive(
			$values,
			static function ($value, $key) use (&$ids): void {
				// a single value of S:DiskFile may come as ['VALUE' => id], the way its type converts it
				if (is_string($key) && $key !== 'VALUE')
				{
					return;
				}

				if (is_int($value))
				{
					$id = $value;
				}
				elseif (is_string($value) && preg_match('/^\s*\d+\s*$/', $value))
				{
					$id = (int)$value;
				}
				else
				{
					return;
				}

				if ($id > 0)
				{
					$ids[$id] = $id;
				}
			},
		);

		return array_values($ids);
	}

	private function removeNulls(array $values): array
	{
		$result = [];
		foreach ($values as $key => $value)
		{
			if ($value === null)
			{
				continue;
			}

			$result[$key] = is_array($value) ? $this->removeNulls($value) : $value;
		}

		return $result;
	}
}
