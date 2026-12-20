<?php

declare(strict_types=1);

namespace Bitrix\Vibecodeconnector\Internal\Service\AiLimits;

use Bitrix\Main\Type\DateTime;

final class PlatformDate
{
	/** Decode the platform's timestamp with its explicit offset, independently of portal culture. */
	public static function parse(mixed $value): ?DateTime
	{
		$pattern = '/\A(\d{4}-\d{2}-\d{2})T(\d{2}):(\d{2}):(\d{2})'
			. '(?:\.(\d+))?(Z|[+-](?:[01]\d|2[0-3]):[0-5]\d)\z/';
		if (!is_string($value) || preg_match($pattern, $value, $parts) !== 1)
		{
			return null;
		}

		[, $day, $hour, $minute, $second, $fraction, $offset] = $parts;
		$date = new DateTime($day, 'Y-m-d', new \DateTimeZone($offset));
		$microseconds = (int)str_pad(substr($fraction, 0, 6), 6, '0');
		$date->setTime((int)$hour, (int)$minute, (int)$second, $microseconds);
		if ($date->format('Y-m-d\TH:i:s') !== substr($value, 0, 19))
		{
			return null;
		}

		return $date->setTimeZone(new \DateTimeZone('UTC'));
	}

	public static function compare(DateTime $left, DateTime $right): int
	{
		return ($left->getTimestamp() <=> $right->getTimestamp()) ?: ($left->format('u') <=> $right->format('u'));
	}
}
