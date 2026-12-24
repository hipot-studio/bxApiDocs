<?php

declare(strict_types=1);

namespace Bitrix\Vibecodeconnector\Public\Provider;

use Bitrix\Main\Error;
use Bitrix\Main\Result;
use Bitrix\Vibecodeconnector\Internal\Entity\Catalog\ExternalToken;
use Bitrix\Vibecodeconnector\Internal\Integration\Main\UserNameResolver;
use Bitrix\Vibecodeconnector\Internal\Repository\Catalog\CatalogItemRepository;
use Bitrix\Vibecodeconnector\Internal\Repository\Catalog\ExternalTokenRepository;
use Bitrix\Vibecodeconnector\Internal\Service\App\AppApiKeyVersion;
use Bitrix\Vibecodeconnector\Internal\Service\Catalog\OpenApi\OpenApiMethodLoader;
use Bitrix\Vibecodeconnector\Public\Dto\App\AppApiKeyInfo;

final class AppApiKeyProvider
{
	public const ERROR_TOKEN_REQUIRED = 'APP_API_KEY_REQUIRED';
	public const ERROR_TOKEN_NOT_FOUND = 'APP_API_KEY_NOT_FOUND';
	public const ERROR_APP_UNAVAILABLE = 'APP_API_APP_UNAVAILABLE';

	public function __construct(
		private readonly ExternalTokenRepository $repository = new ExternalTokenRepository(),
		private readonly UserNameResolver $userNameResolver = new UserNameResolver(),
		private readonly AppApiKeyVersion $keyVersion = new AppApiKeyVersion(),
		private readonly CatalogItemRepository $itemRepository = new CatalogItemRepository(),
		private readonly CatalogProvider $catalog = new CatalogProvider(),
		private readonly OpenApiMethodLoader $methodLoader = new OpenApiMethodLoader(),
	) {}

	public function getInfo(int $apiKeyId): ?AppApiKeyInfo
	{
		$token = $this->findCurrent($this->repository->getById($apiKeyId));
		if (!$token)
		{
			return null;
		}

		$savedBy = $token->getSavedBy();

		return new AppApiKeyInfo(
			$token->getId(),
			$token->getUserId(),
			$token->getCatalogItemId(),
			$token->getLastChars(),
			$savedBy,
			$this->userNameResolver->resolveMany([$savedBy])[$savedBy] ?? '',
			$token->getSavedAt(),
		);
	}

	public function resolveForSave(int $userId, int $catalogItemId, ?int $apiKeyId): Result
	{
		$bound = $apiKeyId !== null ? $this->findCurrent($this->repository->getById($apiKeyId)) : null;
		if ($bound && $bound->getUserId() === $userId && $bound->getCatalogItemId() === $catalogItemId)
		{
			return (new Result())->setData(['apiKeyId' => $bound->getId(), 'ownerId' => $bound->getUserId()]);
		}

		$own = $this->findCurrent($this->repository->getByOwner($userId, $catalogItemId));
		if ($own)
		{
			return (new Result())->setData(['apiKeyId' => $own->getId(), 'ownerId' => $own->getUserId()]);
		}

		return (new Result())->addError(new Error(
			'The user has no token for this solution',
			self::ERROR_TOKEN_REQUIRED,
		));
	}

	public function loadMethods(int $userId, int $catalogItemId, int $apiKeyId): Result
	{
		$token = $this->findCurrent($this->repository->getById($apiKeyId));
		if (!$token || $token->getUserId() !== $userId || $token->getCatalogItemId() !== $catalogItemId)
		{
			return (new Result())->addError(new Error(
				'The user has no token for this solution',
				self::ERROR_TOKEN_NOT_FOUND,
			));
		}

		$item = $this->catalog->isAppAccessible($catalogItemId, $userId, requiresExternalApi: true)
			? $this->itemRepository->getById($catalogItemId)
			: null
		;
		if (!$item || $item->isDeactivated())
		{
			return (new Result())->addError(new Error(
				'The solution is not available to the user',
				self::ERROR_APP_UNAVAILABLE,
			));
		}

		return $this->methodLoader->load($item, $token->getToken());
	}

	private function findCurrent(?ExternalToken $token): ?ExternalToken
	{
		return $token && $this->keyVersion->isCurrent($token) ? $token : null;
	}
}
