<?php

declare(strict_types=1);

namespace Bitrix\Vibecodeconnector\Public\Command\Catalog\Item\ExternalToken;

use Bitrix\Main;
use Bitrix\Main\Validation\ValidationError;
use Bitrix\Main\Validation\ValidationResult;

final class RevokeCatalogItemExternalTokensCommand extends Main\Command\AbstractCommand
{
	public function __construct(
		public readonly ?int $apiKeyId = null,
		public readonly ?int $userId = null,
		public readonly ?int $catalogItemId = null,
		public readonly ?string $fingerprint = null,
	)
	{
	}

	protected function validate(): ValidationResult
	{
		$result = new ValidationResult();
		$selectors = [$this->apiKeyId, $this->userId, $this->catalogItemId, $this->fingerprint];
		if (count(array_filter($selectors, static fn($selector) => $selector !== null)) !== 1)
		{
			$result->addError(new ValidationError('Exactly one selector of the tokens to revoke is expected'));
		}

		return $result;
	}

	protected function execute(): Main\Result
	{
		return (new Main\Result())->setData([
			'revoked' => (new RevokeCatalogItemExternalTokensCommandHandler())($this),
		]);
	}
}
