<?php

namespace Bitrix\UI\DataGrid;

/**
 * What a group action asks for before it runs: an option of a list, a user or a date.
 * The value comes to the data source already checked against the control.
 */
final class GroupActionControl
{
	public const TYPE_ENUM = 'enum';
	public const TYPE_USER = 'user';
	public const TYPE_DATE = 'date';

	/**
	 * @param EnumOption[] $options
	 */
	private function __construct(
		public readonly string $type,
		public readonly array $options = [],
		public readonly bool $withTime = false,
	)
	{
	}

	/**
	 * @param EnumOption[] $options
	 */
	public static function enum(array $options): self
	{
		return new self(self::TYPE_ENUM, array_values($options));
	}

	/**
	 * A user of the portal, the value is the user id.
	 */
	public static function user(): self
	{
		return new self(self::TYPE_USER);
	}

	/**
	 * A date, or a date and time; the value is a Unix timestamp, the way a date cell takes it.
	 */
	public static function date(bool $withTime = false): self
	{
		return new self(self::TYPE_DATE, withTime: $withTime);
	}

	/**
	 * @throws InvalidValueException
	 */
	public function normalize(mixed $value): string|int
	{
		return match ($this->type)
		{
			self::TYPE_ENUM => $this->option($value),
			self::TYPE_USER => $this->positiveInt($value, 'UI_DATA_GRID_VALUE_USER'),
			self::TYPE_DATE => ValueNormalizer::parseTimestamp($value)
				?? throw new InvalidValueException(ValueNormalizer::message('UI_DATA_GRID_VALUE_DATE')),
		};
	}

	private function option(mixed $value): string
	{
		$id = is_scalar($value) ? (string)$value : '';
		foreach ($this->options as $option)
		{
			if ($option->id === $id)
			{
				return $id;
			}
		}

		throw new InvalidValueException(ValueNormalizer::message('UI_DATA_GRID_VALUE_OPTION'));
	}

	private function positiveInt(mixed $value, string $messageCode): int
	{
		$number = match (true)
		{
			is_int($value) => $value,
			is_string($value) && preg_match('/^[0-9]+$/D', trim($value)) === 1 => (int)trim($value),
			default => 0,
		};

		if ($number <= 0)
		{
			throw new InvalidValueException(ValueNormalizer::message($messageCode));
		}

		return $number;
	}

	public function toArray(): array
	{
		$result = ['type' => $this->type];

		if ($this->type === self::TYPE_ENUM)
		{
			$result['options'] = array_map(
				static fn(EnumOption $option) => ['id' => $option->id, 'text' => $option->text],
				$this->options,
			);
		}

		if ($this->withTime)
		{
			$result['withTime'] = true;
		}

		return $result;
	}
}
