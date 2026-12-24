<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\External\AiNode\Service;

use Bitrix\Main\Error;
use Bitrix\Main\Result;
use stdClass;
use Throwable;

final class NodeJsonResultProcessor
{
	/** @param callable(string): string $restoreString */
	public function process(string $outputJson, callable $restoreString): Result
	{
		try
		{
			$output = json_decode($outputJson, false, 512, JSON_THROW_ON_ERROR);
			if (!$output instanceof stdClass)
			{
				throw new \UnexpectedValueException('Node JSON output must be an object.');
			}
			$output = $this->restore($output, $restoreString);
			$json = json_encode(
				$output,
				JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_LINE_TERMINATORS | JSON_THROW_ON_ERROR,
			);
		}
		catch (Throwable)
		{
			return (new Result())->addError(new Error('Invalid node JSON result.', 'output'));
		}

		return (new Result())->setData(['json' => $json]);
	}

	private function restore(mixed $value, callable $restoreString): mixed
	{
		if (is_string($value))
		{
			$restored = $restoreString($value);
			if (!is_string($restored))
			{
				throw new \UnexpectedValueException('String restoration must preserve its type.');
			}

			return $restored;
		}
		if ($value instanceof stdClass || is_array($value))
		{
			foreach ($value as $key => $child)
			{
				if ($value instanceof stdClass)
				{
					$value->{$key} = $this->restore($child, $restoreString);
				}
				else
				{
					$value[$key] = $this->restore($child, $restoreString);
				}
			}
		}

		return $value;
	}
}
