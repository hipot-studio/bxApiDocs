<?php

declare(strict_types=1);

namespace Bitrix\Vibecodeconnector\Public\Command\Catalog\Item\Method;

use Bitrix\Main\Command\AbstractCommand;
use Bitrix\Main\Result;
use Bitrix\Vibecodeconnector\Internal\Service\Catalog\OpenApi\OpenApiMethodExtractor;

final class CallCatalogItemMethodCommand extends AbstractCommand
{
	public const ERROR_UNAVAILABLE = 'APP_UNAVAILABLE';
	public const ERROR_APP_REMOVED = 'APP_REMOVED';
	public const ERROR_NO_EXTERNAL_API = 'APP_NO_EXTERNAL_API';
	public const ERROR_TOKEN_EMPTY = 'TOKEN_EMPTY';
	public const ERROR_TOKEN_REVOKED = 'TOKEN_REVOKED';
	public const ERROR_OWNER_NO_ACCESS = 'OWNER_NO_ACCESS';
	public const ERROR_METHOD_INVALID = 'METHOD_INVALID';

	public function __construct(
		public readonly int $catalogItemId,
		public readonly int $apiKeyId,
		public readonly string $method,
		public readonly array $methodSchema,
		public readonly array $input,
		public readonly ?int $apiKeyOwnerId = null,
	)
	{
	}

	protected function execute(): Result
	{
		return (new CallCatalogItemMethodCommandHandler())($this);
	}

	public static function findMethodError(string $method, array $methodSchema): ?string
	{
		return match (true)
		{
			!OpenApiMethodExtractor::isValidMethod($method) => self::ERROR_METHOD_INVALID,
			!OpenApiMethodExtractor::fitsMethodLimit($methodSchema) => 'METHOD_TOO_LARGE',
			default => null,
		};
	}
}
