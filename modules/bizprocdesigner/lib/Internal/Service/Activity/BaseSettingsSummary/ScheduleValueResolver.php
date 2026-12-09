<?php

declare(strict_types=1);

namespace Bitrix\BizprocDesigner\Internal\Service\Activity\BaseSettingsSummary;

use Bitrix\Bizproc\BaseType\Value\DateTime as BizprocDateTime;
use Bitrix\Main\Type\DateTime;

/**
 * Item of the schedule of `scheduledtrigger`: the type of the schedule as the caption and, as the value, the
 * parameters the form shows for that type ({@see self::PARAMETERS}, visibility by `Visibility.When` of the map).
 *
 * A single start (`once`, also the empty type the form defaults to) is not among the options of the type and has
 * a caption of its own; its start is a date and a time, the start of a periodic schedule is a time only. Both are
 * shown the way the form shows a DATETIME value ({@see self::formatRunAt()}).
 */
final class ScheduleValueResolver implements ValueResolver
{
	private const SCHEDULE_TYPE = 'ScheduleType';
	private const TYPE_ONCE = 'once';

	private const INTERVAL = 'Interval';
	private const WEEK_DAYS = 'WeekDays';
	private const YEAR_MONTH = 'YearMonth';
	private const MONTH_DAY = 'MonthDay';
	private const RUN_AT = 'RunAt';

	/** Parameters of the schedule in the order of output. */
	private const PARAMETERS = [self::INTERVAL, self::WEEK_DAYS, self::YEAR_MONTH, self::MONTH_DAY, self::RUN_AT];

	private const VALUE_SEPARATOR = ', ';
	private const PERIODIC_TIME_FORMAT = 'H:i';

	public function __construct(
		private readonly SummaryCatalog $catalog = new SummaryCatalog(),
	) {}

	public function resolve(array $property, array $values, array $documentType, array $map = []): ?SummaryItem
	{
		$type = $values[self::SCHEDULE_TYPE] ?? '';
		if (!is_scalar($type) && $type !== null)
		{
			return new SummaryItem((string)($property['Name'] ?? ''), '', SummaryItemState::Unresolved);
		}

		$type = trim((string)$type);
		if ($type === '')
		{
			$type = self::TYPE_ONCE;
		}

		if (\CBPActivity::isExpression($type))
		{
			return new SummaryItem((string)($property['Name'] ?? ''), '', SummaryItemState::Runtime);
		}

		$isOnce = $type === self::TYPE_ONCE;
		$label = $isOnce
			? ($this->catalog->getLabel('SCHEDULE_ONCE') ?? (string)($property['Name'] ?? ''))
			: $this->findOptionLabel($property, $type);

		if ($label === null)
		{
			return new SummaryItem((string)($property['Name'] ?? ''), '', SummaryItemState::Unresolved);
		}

		$captions = [];
		$state = SummaryItemState::Value;
		foreach (self::PARAMETERS as $parameter)
		{
			$parameterProperty = $map[$parameter] ?? null;
			if (!is_array($parameterProperty) || !$this->isVisible($parameterProperty, $type))
			{
				continue;
			}

			foreach ($this->normalizeValues($values[$parameter] ?? null) as $value)
			{
				[$caption, $valueState] = $this->resolveParameter($parameter, $parameterProperty, $value, $isOnce);
				$state = $state->worst($valueState);
				if ($caption !== null)
				{
					$captions[] = $caption;
				}
			}
		}

		return new SummaryItem($label, implode(self::VALUE_SEPARATOR, $captions), $state);
	}

	/** A parameter without `Visibility` is shown for every type, as in the form. */
	private function isVisible(array $property, string $type): bool
	{
		$when = $property['Visibility']['When'] ?? null;
		if (!is_array($when))
		{
			return true;
		}

		if (($when['Property'] ?? self::SCHEDULE_TYPE) !== self::SCHEDULE_TYPE)
		{
			return true;
		}

		return match ($when['Op'] ?? null)
		{
			'eq' => (string)($when['Value'] ?? '') === $type,
			'in' => in_array($type, array_map('strval', (array)($when['Values'] ?? [])), true),
			default => false,
		};
	}

	/** @return array{0: ?string, 1: SummaryItemState} */
	private function resolveParameter(string $parameter, array $property, mixed $value, bool $isOnce): array
	{
		if (!is_scalar($value))
		{
			return [null, SummaryItemState::Unresolved];
		}

		$value = trim((string)$value);
		if (\CBPActivity::isExpression($value))
		{
			return [null, SummaryItemState::Runtime];
		}

		$caption = match ($parameter)
		{
			self::MONTH_DAY => $this->formatMonthDay($value),
			self::RUN_AT => $this->formatRunAt($value, $isOnce),
			default => $this->findOptionLabel($property, $value),
		};

		return $caption === null ? [null, SummaryItemState::Unresolved] : [$caption, SummaryItemState::Value];
	}

	private function formatMonthDay(string $value): ?string
	{
		if (preg_match('/^[0-9]+$/D', $value) !== 1 || (int)$value < 1 || (int)$value > 31)
		{
			return null;
		}

		$day = (string)(int)$value;

		return $this->catalog->getLabel('SCHEDULE_MONTH_DAY', ['#DAY#' => $day]) ?? $day;
	}

	/**
	 * The form saves the time of the user with the offset of the user (`date [offset]`, as bizproc serializes a
	 * DATETIME), and that moment is shown in the time zone of the user. A value without an offset is shown by the
	 * form as it stands, in the zone of the user, so its time is not shifted.
	 */
	private function formatRunAt(string $value, bool $isOnce): ?string
	{
		try
		{
			$timestamp = (new BizprocDateTime($value))->getTimestamp();
		}
		catch (\Throwable)
		{
			return null;
		}

		if ($timestamp === null)
		{
			return null;
		}

		$runAt = DateTime::createFromTimestamp((int)$timestamp);
		if (BizprocDateTime::isSerialized($value))
		{
			$runAt->toUserTime();
		}

		return $runAt->format($isOnce ? $this->getDateTimeFormatWithoutSeconds() : self::PERIODIC_TIME_FORMAT);
	}

	private function getDateTimeFormatWithoutSeconds(): string
	{
		return trim((string)preg_replace('/[:.]s/', '', DateTime::getFormat()));
	}

	private function findOptionLabel(array $property, string $value): ?string
	{
		$options = $property['Options'] ?? null;
		if (!is_array($options))
		{
			return null;
		}

		foreach ($options as $key => $option)
		{
			if (is_array($option))
			{
				if (array_key_exists('value', $option) && (string)$option['value'] === $value)
				{
					return $this->nonEmptyCaption($option['name'] ?? null);
				}

				continue;
			}

			if ((string)$key === $value)
			{
				return $this->nonEmptyCaption($option);
			}
		}

		return null;
	}

	private function nonEmptyCaption(mixed $caption): ?string
	{
		if (!is_scalar($caption))
		{
			return null;
		}

		$caption = trim((string)$caption);

		return $caption === '' ? null : $caption;
	}

	/** @return list<mixed> */
	private function normalizeValues(mixed $value): array
	{
		$values = is_array($value) ? array_values($value) : [$value];

		return array_values(array_filter(
			$values,
			static fn(mixed $item): bool => $item !== null && $item !== '' && $item !== [],
		));
	}
}
