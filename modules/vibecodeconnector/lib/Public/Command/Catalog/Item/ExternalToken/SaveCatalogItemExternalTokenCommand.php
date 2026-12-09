<?php

declare(strict_types=1);

namespace Bitrix\Vibecodeconnector\Public\Command\Catalog\Item\ExternalToken;

use Bitrix\Main;
use Bitrix\Main\Validation\Rule;

final class SaveCatalogItemExternalTokenCommand extends Main\Command\AbstractCommand
{
	public const ERROR_EMPTY_TOKEN = 'APP_API_KEY_EMPTY';
	public const ERROR_ENCRYPTION_UNAVAILABLE = 'APP_API_KEY_ENCRYPTION_UNAVAILABLE';
	public const ERROR_APP_UNAVAILABLE = 'APP_API_KEY_APP_UNAVAILABLE';

	public function __construct(
		#[Rule\PositiveNumber]
		public readonly int $userId,
		#[Rule\PositiveNumber]
		public readonly int $catalogItemId,
		public readonly string $token,
	)
	{
	}

	protected function execute(): Main\Result
	{
		return (new SaveCatalogItemExternalTokenCommandHandler())($this);
	}
}
