<?php

declare(strict_types=1);

namespace Bitrix\Vibecodeconnector\Internal\Service\Catalog\OpenApi;

use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\Result;
use Bitrix\Vibecodeconnector\Internal\Entity\Catalog\CatalogItem;
use Bitrix\Vibecodeconnector\Internal\Service\Catalog\Vibecode\CatalogItemApiClient;

final class OpenApiMethodLoader
{
	public function __construct(
		private readonly ?CatalogItemApiClient $appApi = null,
		private readonly OpenApiMethodExtractor $extractor = new OpenApiMethodExtractor(),
	) {}

	public function load(CatalogItem $item, string $token): Result
	{
		$appApi = $this->appApi ?? ServiceLocator::getInstance()->get(CatalogItemApiClient::class);
		$fetched = $appApi->fetchOpenApi($item, $token);
		if (!$fetched->isSuccess())
		{
			return $fetched;
		}

		return $this->extractor->extract($fetched->getData()['document']);
	}
}
