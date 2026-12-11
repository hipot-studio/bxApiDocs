<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Internal\Service\Binding;

use Bitrix\Main\Error;
use Bitrix\Main\Localization\Loc;

final class FailureFactory
{
	/** The canonical input is the unprefixed RuleViolation suffix, also used by ErrorCode constants. */
	public static function create(string $code, array $parameters = []): Error
	{
		if (!ErrorCode::isKnown($code))
		{
			throw new \InvalidArgumentException('Unknown binding error code');
		}

		$allowed = match ($code)
		{
			ErrorCode::RELATION_USED => ['TITLE'],
			ErrorCode::OBJECT_HAS_VALUES,
			ErrorCode::SOURCE_HAS_VALUES,
			ErrorCode::MULTIPLE_VALUES => ['OBJECT_CODE'],
			ErrorCode::TYPE_SOURCE_USED,
			ErrorCode::TYPE_CONNECTION_USED,
			ErrorCode::TYPE_SOURCE_AND_CONNECTION_USED => ['TITLE', 'BINDING_ID', 'ENTITY_TYPE_ID'],
			default => [],
		};
		$data = [];
		$replacements = ['#TITLE#' => '', '#OBJECT_CODE#' => ''];
		foreach ($allowed as $key)
		{
			if (!array_key_exists($key, $parameters))
			{
				continue;
			}

			$value = $parameters[$key];
			if (in_array($key, ['TITLE', 'OBJECT_CODE'], true))
			{
				if (!is_string($value))
				{
					throw new \TypeError('Binding error text parameter must be a string');
				}
				$replacements['#' . $key . '#'] = $value;
			}
			elseif (!is_int($value))
			{
				throw new \TypeError('Binding error identifier must be an integer');
			}
			$data[$key] = $value;
		}

		Loc::loadMessages(__FILE__);
		$message = Loc::getMessage('CRM_BINDING_ERROR_' . $code);
		if ($message === null)
		{
			throw new \LogicException('Binding error message is missing');
		}

		// A single pass preserves placeholder-like text inside user data.
		return new Error(strtr($message, $replacements), 'BINDING_' . $code, $data);
	}
}
