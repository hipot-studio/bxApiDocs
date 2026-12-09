<?php

declare(strict_types=1);

namespace Bitrix\Vibecodeconnector\Public\Command\Catalog\Item\ExternalToken;

use Bitrix\Vibecodeconnector\Internal\Repository\Catalog\ExternalTokenRepository;

final class RevokeCatalogItemExternalTokensCommandHandler
{
	public function __construct(
		private readonly ExternalTokenRepository $repository = new ExternalTokenRepository(),
	)
	{
	}

	public function __invoke(RevokeCatalogItemExternalTokensCommand $command): int
	{
		return match (true)
		{
			$command->apiKeyId !== null => $this->repository->deleteById($command->apiKeyId),
			$command->userId !== null => $this->repository->deleteAllForUser($command->userId),
			$command->catalogItemId !== null => $this->repository->deleteAllForCatalogItem($command->catalogItemId),
			default => $this->repository->deleteByFingerprint(mb_strtolower((string)$command->fingerprint)),
		};
	}
}
