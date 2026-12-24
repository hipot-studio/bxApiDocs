<?php

namespace Bitrix\Mail\Helper;

final class SmtpSenderSearch
{
	/**
	 * Normalizes an optional SMTP sender search query.
	 *
	 * @param mixed $value
	 * @return string
	 */
	public static function normalize(mixed $value): string
	{
		if (!is_string($value) || !mb_check_encoding($value, 'UTF-8'))
		{
			throw new \InvalidArgumentException('Invalid search parameter.');
		}

		$search = trim($value);
		if (mb_strlen($search, 'UTF-8') > 255)
		{
			throw new \InvalidArgumentException('Invalid search parameter.');
		}

		return $search;
	}
}
