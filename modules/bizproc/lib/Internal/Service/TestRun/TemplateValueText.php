<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\TestRun;

use Bitrix\Bizproc\FieldType;
use Bitrix\Bizproc\Internal\Service\User\UserValuePrinter;
use Bitrix\Main\Application;
use Bitrix\Main\FileTable;

/**
 * The value of a field in the template as the settings of the node show it: a user by the name, an option by
 * its caption, a flag as yes or no, a file by its name. Display-only.
 */
final class TemplateValueText
{
	private const SEPARATOR = ', ';

	/**
	 * @param \Closure(string): ?string|null $readExpression the readable form of an expression, null where it has
	 *        none: such an expression is shown as it is
	 */
	public function __construct(
		private readonly ?\Closure $readExpression = null,
		private readonly UserValuePrinter $printer = new UserValuePrinter(),
	)
	{
	}

	/**
	 * @return string|null null where the template leaves the field empty
	 */
	public function textOf(array $documentType, array $property, mixed $value): ?string
	{
		return $this->textsOf($documentType, [['property' => $property, 'value' => $value]])[0];
	}

	/**
	 * The texts of several fields, {@see self::textOf()}, with the users and the files of all of them loaded at once.
	 *
	 * @param array<array-key, array{property: array, value: mixed}> $fields
	 * @return array<array-key, string|null> by the keys of $fields
	 */
	public function textsOf(array $documentType, array $fields): array
	{
		$parts = [];
		$users = [];
		$userSlots = [];
		$fileSlots = [];
		foreach ($fields as $key => $field)
		{
			$parts[$key] = $this->partsOf($documentType, $field['property'], $field['value']);
			foreach ($parts[$key]['users'] ?? [] as $index => $user)
			{
				$users[] = $user;
				$userSlots[] = [$key, $index];
			}
			foreach ($parts[$key]['files'] ?? [] as $index => $file)
			{
				$fileSlots[] = [$key, $index, $file];
			}
		}

		$userTexts = $users === [] ? [] : $this->printer->printValues($users, $documentType);
		foreach ($userSlots as $slot => [$key, $index])
		{
			$parts[$key]['texts'][$index] = $userTexts[$slot] ?? null;
		}

		$fileNames = $fileSlots === [] ? [] : $this->fileNamesOf(array_column($fileSlots, 2));
		foreach ($fileSlots as [$key, $index, $file])
		{
			$parts[$key]['texts'][$index] = $fileNames === null ? null : ($fileNames[(int)$file] ?? (string)$file);
		}

		return array_map(
			static function (?array $part): ?string {
				if ($part === null || in_array(null, $part['texts'], true))
				{
					return null;
				}
				ksort($part['texts']);

				return implode(self::SEPARATOR, $part['texts']);
			},
			$parts,
		);
	}

	/**
	 * @return array{texts: array<int, string|null>, users: array<int, mixed>, files: array<int, mixed>}|null
	 *         by the items of the value: the texts known at once, null for an item that cannot be shown, and the
	 *         users and the files to be named; null where the template leaves the field empty or the value cannot
	 *         be shown
	 */
	private function partsOf(array $documentType, array $property, mixed $value): ?array
	{
		if (\CBPHelper::isEmptyValue($value))
		{
			return null;
		}

		try
		{
			return $this->itemPartsOf($documentType, $property, is_array($value) ? array_values($value) : [$value]);
		}
		catch (\Throwable $exception)
		{
			Application::getInstance()->getExceptionHandler()->writeToLog($exception);

			return null;
		}
	}

	/** @return array{texts: array<int, string|null>, users: array<int, mixed>, files: array<int, mixed>} */
	private function itemPartsOf(array $documentType, array $property, array $items): array
	{
		$items = array_filter($items, static fn(mixed $item): bool => !\CBPHelper::isEmptyValue($item));
		$texts = [];
		$literals = [];
		foreach ($items as $key => $item)
		{
			if (!is_scalar($item))
			{
				$texts[$key] = null;
			}
			elseif (self::hasExpression($item))
			{
				$texts[$key] = $this->readExpression?->__invoke((string)$item) ?? (string)$item;
			}
			else
			{
				$literals[$key] = $item;
			}
		}

		if (($property['Type'] ?? null) === FieldType::USER)
		{
			return ['texts' => $texts, 'users' => $literals, 'files' => []];
		}

		$fieldType = $literals === []
			? null
			: \CBPRuntime::getRuntime()
				->getDocumentService()
				->getFieldTypeObject($documentType, ['Multiple' => false] + $property)
		;
		if ($fieldType?->getBaseType() === FieldType::FILE)
		{
			return ['texts' => $texts, 'users' => [], 'files' => $literals];
		}

		foreach ($literals as $key => $literal)
		{
			$text = $fieldType?->formatValue($literal, 'printable');
			$texts[$key] = is_scalar($text) && (string)$text !== '' ? (string)$text : (string)$literal;
		}

		return ['texts' => $texts, 'users' => [], 'files' => []];
	}

	/**
	 * As the name format of a file field shows them, {@see \Bitrix\Bizproc\BaseType\File::formatValueName()}.
	 *
	 * @return array<int, string>|null by the ids of the files that have a name, null where the files cannot be read
	 */
	private function fileNamesOf(array $files): ?array
	{
		$ids = array_values(array_unique(array_filter(
			array_map('intval', $files),
			static fn(int $id): bool => $id > 0,
		)));
		if ($ids === [])
		{
			return [];
		}

		try
		{
			$rows = FileTable::getList([
				'select' => ['ID', 'ORIGINAL_NAME', 'FILE_NAME'],
				'filter' => ['@ID' => $ids],
			]);
		}
		catch (\Throwable $exception)
		{
			Application::getInstance()->getExceptionHandler()->writeToLog($exception);

			return null;
		}

		$names = [];
		foreach ($rows as $row)
		{
			$name = (string)($row['ORIGINAL_NAME'] ?: $row['FILE_NAME']);
			if ($name !== '')
			{
				$names[(int)$row['ID']] = $name;
			}
		}

		return $names;
	}

	private static function hasExpression(mixed $item): bool
	{
		return is_string($item)
			&& (\CBPActivity::isExpression($item) || preg_match(\CBPActivity::ValueInlinePattern, $item) === 1)
		;
	}
}
