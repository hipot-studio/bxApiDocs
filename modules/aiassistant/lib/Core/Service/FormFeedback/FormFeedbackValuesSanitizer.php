<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\Core\Service\FormFeedback;

class FormFeedbackValuesSanitizer
{
	private const MAX_KEYS = 30;
	private const MAX_VALUES_PER_KEY = 20;
	private const MAX_TOTAL_BYTES = 16384;
	private const DROPPED_KEY_PREFIX = 'CONTACT_';

	/**
	 * Drops CONTACT_* keys (case-insensitive), non-string and empty values silently, returns null when caps are exceeded.
	 *
	 * @return array<string, string[]>|null
	 */
	public function sanitize(array $values): ?array
	{
		$result = [];
		$totalBytes = 0;

		foreach ($values as $key => $items)
		{
			if (
				!is_string($key)
				|| strncasecmp($key, self::DROPPED_KEY_PREFIX, strlen(self::DROPPED_KEY_PREFIX)) === 0
			)
			{
				continue;
			}

			$strings = [];
			foreach ((array)$items as $item)
			{
				if (is_string($item) && $item !== '')
				{
					$strings[] = $item;
				}
			}

			if ($strings === [])
			{
				continue;
			}

			if (count($strings) > self::MAX_VALUES_PER_KEY)
			{
				return null;
			}

			$totalBytes += strlen($key);
			foreach ($strings as $string)
			{
				$totalBytes += strlen($string);
			}

			if ($totalBytes > self::MAX_TOTAL_BYTES)
			{
				return null;
			}

			$result[$key] = $strings;

			if (count($result) > self::MAX_KEYS)
			{
				return null;
			}
		}

		return $result;
	}
}
