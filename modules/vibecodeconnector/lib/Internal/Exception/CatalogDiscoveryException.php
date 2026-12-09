<?php

declare(strict_types=1);

namespace Bitrix\Vibecodeconnector\Internal\Exception;

final class CatalogDiscoveryException extends CodedSystemException
{
	public const CODE_INVALID_SELECTION = 'INVALID_SELECTION';
	public const CODE_INVALID_CURSOR = 'INVALID_CURSOR';

	public static function invalidCursor(): self
	{
		return new self('Invalid catalog cursor', self::CODE_INVALID_CURSOR);
	}

	public static function invalidSelection(): self
	{
		return new self('Unknown catalog selection', self::CODE_INVALID_SELECTION);
	}
}
