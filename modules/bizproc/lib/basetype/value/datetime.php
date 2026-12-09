<?php

namespace Bitrix\Bizproc\BaseType\Value;

use Bitrix\Main;

class DateTime extends Date
{
	/**
	 * The value is a moment read from a field that stores moments: its offset only shows the moment
	 * in the zone of the hit and is not a wall-clock time of its own.
	 * The default keeps the states of workflows serialized before the property appeared unmarked.
	 */
	private bool $offsetDisplayOnly = false;

	/**
	 * The moment of a marked value restored with the offset of the hit user on the date of the value,
	 * as the field itself formats it; used only for the wall-clock time of a field without time zones.
	 */
	private ?int $displayOnlyMoment = null;

	public function __construct($dateFormatted = null, $offset = 0)
	{
		$offset = (int) $offset;

		if ($dateFormatted === null)
		{
			$this->timestamp = time();
		}
		elseif (is_numeric($dateFormatted))
		{
			$this->timestamp = (int) $dateFormatted;
		}
		else
		{
			if (preg_match(static::SERIALIZED_PATTERN, $dateFormatted, $matches))
			{
				$dateFormatted = $matches[1];
				$offset = (int) $matches[2];
			}

			try
			{
				$datetime = new Main\Type\DateTime($dateFormatted);
				$this->checkYear($datetime);

				$this->timestamp = $datetime->getTimestamp() - $offset;
			}
			catch (Main\ObjectException $exception)
			{
				try
				{
					$this->timestamp = (new Main\Type\DateTime($dateFormatted, DATE_ISO8601))->getTimestamp() - $offset;
				}
				catch (Main\ObjectException $exception)
				{
					$this->timestamp = null;
				}
			}
		}

		$this->offset = $offset;
	}

	public function toSystemObject()
	{
		return Main\Type\DateTime::createFromTimestamp($this->getTimestamp());
	}

	public function getFormat()
	{
		return Main\Type\DateTime::getFormat();
	}

	public function markOffsetAsDisplayOnly(?int $moment = null): static
	{
		$this->offsetDisplayOnly = true;
		$this->displayOnlyMoment = $moment;

		return $this;
	}

	public function isOffsetDisplayOnly(): bool
	{
		return $this->offsetDisplayOnly;
	}

	/**
	 * Returns the wall-clock time of the value for a field without time zones: the moment in the zone of PHP
	 * for a marked value, the moment shifted by its own offset otherwise.
	 *
	 * @return string
	 */
	public function toWallClockString(): string
	{
		if ($this->offsetDisplayOnly)
		{
			return date($this->getFormat(), $this->displayOnlyMoment ?? $this->getTimestamp());
		}

		return (string)$this;
	}
}