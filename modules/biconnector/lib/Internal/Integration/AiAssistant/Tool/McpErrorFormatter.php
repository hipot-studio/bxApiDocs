<?php

namespace Bitrix\BIConnector\Internal\Integration\AiAssistant\Tool;

use Bitrix\AiAssistant\Exceptions\AccessDeniedException;
use Bitrix\AiAssistant\Exceptions\DefinitionException;
use Bitrix\AiAssistant\Exceptions\McpException;
use Bitrix\AiAssistant\Exceptions\ValidationException;
use Bitrix\BIConnector\Integration\Superset\Integrator\SourceError;
use Bitrix\Main\Web\Json;

final class McpErrorFormatter
{
	private static ?\WeakMap $contexts = null;

	public static function remember(
		DefinitionException $exception,
		?array $sourceError,
		?string $prefix = null,
		array $payload = [],
	): DefinitionException
	{
		self::$contexts ??= new \WeakMap();
		self::$contexts[$exception] = [
			'sourceError' => $sourceError,
			'prefix' => $prefix ?? $exception->getMessage(),
			'payload' => $payload,
		];

		return $exception;
	}

	public static function format(DefinitionException $exception): DefinitionException
	{
		$context = self::$contexts[$exception] ?? null;
		if ($context['formatted'] ?? false)
		{
			return $exception;
		}

		$payload = $context['payload'] ?? [];
		$payload['sourceError'] = SourceError::normalize($context['sourceError'] ?? null);
		$message = ($context['prefix'] ?? $exception->getMessage()) . '. ' . Json::encode($payload);
		$args = [$message, $exception->getCode(), $exception->getFile(), $exception->getLine(),
			$exception->getPrevious()];
		$formatted = match ($exception::class) {
			McpException::class => new McpException(...$args),
			ValidationException::class => new ValidationException(...$args),
			AccessDeniedException::class => new AccessDeniedException(...$args),
			default => $exception,
		};
		self::$contexts ??= new \WeakMap();
		self::$contexts[$formatted] = ['formatted' => true];

		return $formatted;
	}
}
