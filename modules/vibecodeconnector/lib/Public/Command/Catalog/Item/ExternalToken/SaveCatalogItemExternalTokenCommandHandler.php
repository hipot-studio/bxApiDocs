<?php

declare(strict_types=1);

namespace Bitrix\Vibecodeconnector\Public\Command\Catalog\Item\ExternalToken;

use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\Error;
use Bitrix\Main\ORM\Fields\CryptoField;
use Bitrix\Main\Repository\Exception\PersistenceException;
use Bitrix\Main\Result;
use Bitrix\Vibecodeconnector\Internal\Entity\Catalog\ExternalToken;
use Bitrix\Vibecodeconnector\Internal\Repository\Catalog\CatalogItemRepository;
use Bitrix\Vibecodeconnector\Internal\Repository\Catalog\ExternalTokenRepository;
use Bitrix\Vibecodeconnector\Internal\Service\Catalog\OpenApi\OpenApiMethodExtractor;
use Bitrix\Vibecodeconnector\Internal\Service\Catalog\Vibecode\CatalogItemApiClient;
use Bitrix\Vibecodeconnector\Internal\Service\App\AppApiKeyVersion;

final class SaveCatalogItemExternalTokenCommandHandler
{
	private readonly CatalogItemApiClient $appApi;

	public function __construct(
		?CatalogItemApiClient $appApi = null,
		private readonly CatalogItemRepository $itemRepository = new CatalogItemRepository(),
		private readonly OpenApiMethodExtractor $methodExtractor = new OpenApiMethodExtractor(),
		private readonly ExternalTokenRepository $tokenRepository = new ExternalTokenRepository(),
		private readonly AppApiKeyVersion $keyVersion = new AppApiKeyVersion(),
	)
	{
		$this->appApi = $appApi ?? ServiceLocator::getInstance()->get(CatalogItemApiClient::class);
	}

	public function __invoke(SaveCatalogItemExternalTokenCommand $command): Result
	{
		$result = new Result();

		if ($command->token === '')
		{
			return $result->addError(
				new Error('The token is empty', SaveCatalogItemExternalTokenCommand::ERROR_EMPTY_TOKEN),
			);
		}

		$item = $this->itemRepository->getById($command->catalogItemId);
		if (!$item || $item->isDeactivated())
		{
			return $result->addError(new Error(
				'The solution is removed',
				SaveCatalogItemExternalTokenCommand::ERROR_APP_UNAVAILABLE,
			));
		}

		$fetched = $this->appApi->fetchOpenApi($item, $command->token);
		if (!$fetched->isSuccess())
		{
			return $result->addErrors($fetched->getErrors());
		}

		$extracted = $this->methodExtractor->extract($fetched->getData()['document']);
		if (!$extracted->isSuccess())
		{
			return $result->addErrors($extracted->getErrors());
		}

		if (!CryptoField::cryptoAvailable())
		{
			return $result->addError(new Error(
				'The portal has no encryption key, the token cannot be stored',
				SaveCatalogItemExternalTokenCommand::ERROR_ENCRYPTION_UNAVAILABLE,
			));
		}

		$token = new ExternalToken(
			$command->userId,
			$command->catalogItemId,
			$command->token,
			$this->keyVersion->get(),
		);
		try
		{
			$this->tokenRepository->save($token);
		}
		catch (PersistenceException $exception)
		{
			return $result->addError(new Error($exception->getMessage(), 'REQUEST_FAILED'));
		}

		return $result->setData([
			'apiKeyId' => $token->getId(),
			'lastChars' => $token->getLastChars(),
			'savedBy' => $token->getSavedBy(),
			'savedAt' => $token->getSavedAt(),
			'methods' => $extracted->getData()['methods'],
		]);
	}
}
