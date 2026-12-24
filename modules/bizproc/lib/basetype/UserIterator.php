<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\BaseType;

use Bitrix\Bizproc\FieldType;
use Bitrix\Bizproc\Internal\Service\User\Iterator\StructureUserIteratorStepSource;
use Bitrix\Bizproc\Internal\Service\User\Iterator\UserIteratorSourceRegistry;
use Bitrix\Bizproc\Internal\Service\User\UserProvider;
use Bitrix\Main\Localization\Loc;

/**
 * The chain of employees: a value computed step by step ({@see Value\UserIterator}). The type is single
 * everywhere and is not a type of a variable, a constant or a global field. A read as users expands the
 * whole chain and keeps nothing; a print shows the rules and the steps given out, and computes nothing.
 */
class UserIterator extends Base
{
	private const PRINTABLE_SEPARATOR = '; ';

	public static function getType(): string
	{
		return FieldType::USER_ITERATOR;
	}

	/**
	 * A value is a chain computed in a running workflow.
	 * @return bool
	 */
	public static function isContextFree(): bool
	{
		return false;
	}

	public static function getName(): string
	{
		return Loc::getMessage('BIZPROC_BASE_TYPE_USER_ITERATOR_NAME') ?? '';
	}

	public static function getAiSettingType(): string
	{
		return FieldType::STRING;
	}

	public static function canRenderControl($renderMode)
	{
		return false;
	}

	/**
	 * A pinned value is a list: every element is a step, a string of codes separated by commas or an array
	 * of codes.
	 */
	public static function internalizeValue(FieldType $fieldType, $context, $value)
	{
		return static::toIterator($value);
	}

	public static function internalizeValueMultiple(FieldType $fieldType, $context, $value)
	{
		return static::internalizeValue($fieldType, $context, $value);
	}

	/**
	 * @return list<string> the steps given out, one string of `user_N` codes per step
	 */
	public static function externalizeValue(FieldType $fieldType, $context, $value)
	{
		$iterator = static::toIterator($value);

		return $iterator === null ? [] : $iterator->jsonSerialize();
	}

	public static function externalizeValueMultiple(FieldType $fieldType, $context, $value)
	{
		return static::externalizeValue($fieldType, $context, $value);
	}

	public static function formatValueMultiple(FieldType $fieldType, $value, $format = 'printable')
	{
		return static::formatValueSingle($fieldType, $value, $format);
	}

	public static function convertValueMultiple(FieldType $fieldType, $value, $toTypeClass)
	{
		$result = static::convertValueSingle($fieldType, $value, $toTypeClass);

		return is_array($result) ? $result : [$result];
	}

	protected static function formatValuePrintable(FieldType $fieldType, $value)
	{
		$iterator = static::toIterator($value);

		return $iterator === null ? '' : static::printIterator($fieldType, $iterator);
	}

	/**
	 * @return list<string>|string|null
	 */
	public static function convertTo(FieldType $fieldType, $value, $toTypeClass)
	{
		/** @var Base $toTypeClass */
		$type = $toTypeClass::getType();
		$iterator = static::toIterator($value);

		return match ($type)
		{
			FieldType::USER => array_map(
				static fn(int $userId): string => 'user_' . $userId,
				$iterator?->allUserIds() ?? [],
			),
			FieldType::STRING, FieldType::TEXT => $iterator === null
				? ''
				: static::printIterator($fieldType, $iterator)
			,
			default => null,
		};
	}

	public static function getConversionMap()
	{
		return [
			[
				FieldType::USER,
				FieldType::STRING,
				FieldType::TEXT,
			],
		];
	}

	private static function toIterator(mixed $value): ?Value\UserIterator
	{
		if ($value instanceof Value\UserIterator)
		{
			return $value;
		}

		if (is_string($value))
		{
			$value = trim($value) === '' ? [] : [$value];
		}

		if (!is_array($value) || $value === [])
		{
			return null;
		}

		$steps = [];
		foreach ($value as $step)
		{
			$codes = is_array($step) ? $step : explode(',', (string)$step);
			$steps[] = array_filter(array_map(static::toUserId(...), $codes));
		}

		return Value\UserIterator::fromSteps($steps);
	}

	private static function toUserId(mixed $code): int
	{
		if (is_int($code))
		{
			return $code;
		}

		if (!is_string($code))
		{
			return 0;
		}

		$code = trim($code);
		if (str_starts_with($code, 'user_'))
		{
			$code = mb_substr($code, mb_strlen('user_'));
		}

		return preg_match('/^\d+$/', $code) === 1 ? (int)$code : 0;
	}

	private static function printIterator(FieldType $fieldType, Value\UserIterator $iterator): string
	{
		return implode(self::PRINTABLE_SEPARATOR, static::printLines($iterator, $fieldType->getDocumentType()));
	}

	/**
	 * The print of the chain line by line: the rules of a chain of the structure first, then a line per step
	 * given out (a pinned chain prints the steps it was given). Nothing is computed.
	 *
	 * @param array|null $documentType without it the names are printed in the format of the journal
	 * @return list<string>
	 */
	public static function printLines(Value\UserIterator $iterator, ?array $documentType = null): array
	{
		$lines = [];
		$steps = $iterator->issuedSteps();

		$isStructure = $iterator->kind() === UserIteratorSourceRegistry::KIND_STRUCTURE;
		if ($iterator->kind() === UserIteratorSourceRegistry::KIND_STATIC)
		{
			$rules = $iterator->rules();
			$steps = is_array($rules['steps'] ?? null) ? $rules['steps'] : [];
		}

		// the names of the whole print are read in one query and not one per employee
		$userIds = $isStructure ? [(int)($iterator->rules()['userId'] ?? 0)] : [];
		foreach ($steps as $step)
		{
			array_push($userIds, ...array_map(self::toUserId(...), array_values((array)$step)));
		}
		UserProvider::prefetch($userIds);

		if ($isStructure)
		{
			$lines[] = static::printStructureHead($documentType, $iterator->rules());
		}

		if ($steps === [])
		{
			$lines[] = (string)Loc::getMessage('BIZPROC_BASE_TYPE_USER_ITERATOR_PRINTABLE_NOTHING_ISSUED');
		}

		foreach (array_values($steps) as $index => $step)
		{
			$lines[] = (string)Loc::getMessage('BIZPROC_BASE_TYPE_USER_ITERATOR_PRINTABLE_STEP', [
				'#STEP#' => (string)($index + 1),
				'#USERS#' => static::printUsers($documentType, (array)$step),
			]);
		}

		return $lines;
	}

	private static function printStructureHead(?array $documentType, array $rules): string
	{
		$branches = array_map(
			static fn(string $branch): string => $branch === StructureUserIteratorStepSource::BRANCH_TEAM
				? (string)Loc::getMessage('BIZPROC_BASE_TYPE_USER_ITERATOR_BRANCH_TEAM')
				: (string)Loc::getMessage('BIZPROC_BASE_TYPE_USER_ITERATOR_BRANCH_DEPARTMENT'),
			StructureUserIteratorStepSource::branches($rules),
		);

		return (string)Loc::getMessage('BIZPROC_BASE_TYPE_USER_ITERATOR_PRINTABLE_HEAD', [
			'#USER#' => static::printUsers($documentType, [(int)($rules['userId'] ?? 0)]),
			'#BRANCHES#' => implode(', ', $branches),
			'#LIMIT#' => (string)(int)($rules['maxSteps'] ?? 0),
		]);
	}

	/**
	 * @param int[] $userIds
	 */
	private static function printUsers(?array $documentType, array $userIds): string
	{
		$codes = [];
		foreach ($userIds as $userId)
		{
			if ((int)$userId > 0)
			{
				$codes[] = 'user_' . (int)$userId;
			}
		}

		if ($codes === [])
		{
			return '';
		}

		if ($documentType !== null)
		{
			return (string)\CBPHelper::usersArrayToString($codes, null, $documentType);
		}

		// the format of \CBPHelper::convertUserToPrintableForm(), with the user read through the prefetched provider
		$nameTemplate = \COption::GetOptionString('bizproc', 'name_template', \CSite::GetNameFormat(false), SITE_ID);
		$names = [];
		foreach ($codes as $code)
		{
			$user = UserProvider::get((int)substr($code, strlen('user_')));
			$name = '';
			if ($user)
			{
				$name = \CUser::FormatName($nameTemplate, $user, true, false) . ' [' . $user['ID'] . ']';
				$name = str_replace(',', ' ', $name);
			}
			$names[] = $name;
		}

		return implode(', ', $names);
	}
}
