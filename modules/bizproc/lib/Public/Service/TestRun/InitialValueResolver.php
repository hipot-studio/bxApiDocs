<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Public\Service\TestRun;

use Bitrix\Bizproc\FieldType;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\Type\Date;
use Bitrix\Main\Type\DateTime;

final class InitialValueResolver
{
	public const SOURCE_SAVED = 'saved';
	public const SOURCE_DEFAULT = 'default';
	public const SOURCE_SAMPLE = 'sample';
	public const SOURCE_EMPTY = 'empty';

	public function __construct(
		private readonly int $userId,
	)
	{
	}

	/**
	 * @param array $property Normalized property, `FieldType::normalizeProperty`.
	 * @param mixed $saved Value of the saved run, already checked by the caller.
	 * @return array{value: mixed, source: string}
	 */
	public function resolve(array $property, bool $hasSaved, mixed $saved): array
	{
		if ($hasSaved)
		{
			return $this->initial($saved, self::SOURCE_SAVED);
		}

		$default = $property['Default'] ?? null;
		if (!\CBPHelper::isEmptyValue($default))
		{
			return $this->initial($default, self::SOURCE_DEFAULT);
		}

		$sample = !empty($property['Required']) ? $this->sample($property) : null;
		if ($sample === null)
		{
			return $this->initial(null, self::SOURCE_EMPTY);
		}

		return $this->initial(!empty($property['Multiple']) ? [$sample] : $sample, self::SOURCE_SAMPLE);
	}

	private function sample(array $property): mixed
	{
		return match ($property['Type'] ?? null)
		{
			FieldType::USER => 'user_' . $this->userId,
			FieldType::DATE => (string)new Date(),
			FieldType::DATETIME => (string)new DateTime(),
			FieldType::SELECT => is_array($property['Options'] ?? null) ? array_key_first($property['Options']) : null,
			FieldType::INT, FieldType::DOUBLE => 1,
			FieldType::BOOL => 'Y',
			FieldType::STRING, FieldType::TEXT => Loc::getMessage('BIZPROC_TEST_RUN_SAMPLE_STRING') ?? '',
			default => null,
		};
	}

	private function initial(mixed $value, string $source): array
	{
		return ['value' => $value, 'source' => $source];
	}
}
