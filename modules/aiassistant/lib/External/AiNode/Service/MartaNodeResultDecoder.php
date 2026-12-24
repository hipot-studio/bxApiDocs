<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\External\AiNode\Service;

use Bitrix\AiAssistant\Exceptions\ValidationException;
use JsonException;
use stdClass;

final class MartaNodeResultDecoder
{
	public function extractOutput(string $raw): ?string
	{
		try
		{
			$envelope = json_decode($raw, false, 512, JSON_THROW_ON_ERROR);
			if (!$envelope instanceof stdClass)
			{
				throw new ValidationException('Invalid node response envelope.');
			}

			// Keep JSON objects distinct from arrays when the BP event is serialized.
			return property_exists($envelope, 'output')
				? json_encode($envelope->output, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)
				: null;
		}
		catch (JsonException)
		{
			throw new ValidationException('Invalid node response JSON.');
		}
	}

	public function extractFileOutput(string $raw): ?array
	{
		try
		{
			$envelope = json_decode($raw, false, 512, JSON_THROW_ON_ERROR);
			if (!$envelope instanceof stdClass)
			{
				throw new ValidationException('Invalid node response envelope.');
			}
			if (!property_exists($envelope, 'fileOutput'))
			{
				return null;
			}
			if (!$envelope->fileOutput instanceof stdClass)
			{
				throw new ValidationException('Invalid node file output.');
			}

			$fileOutput = json_decode(
				json_encode($envelope->fileOutput, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
				true,
				512,
				JSON_THROW_ON_ERROR,
			);

			return is_array($fileOutput) ? $fileOutput : null;
		}
		catch (JsonException)
		{
			throw new ValidationException('Invalid node response JSON.');
		}
	}
}
