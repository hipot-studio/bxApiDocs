<?php

declare(strict_types=1);

namespace Bitrix\Vibecodeconnector\Public\Provider;

use Bitrix\Main\Error;
use Bitrix\Main\Result;
use Bitrix\Vibecodeconnector\Internal\Entity\Catalog\ExternalToken;
use Bitrix\Vibecodeconnector\Internal\Integration\Main\UserNameResolver;
use Bitrix\Vibecodeconnector\Internal\Repository\Catalog\ExternalTokenRepository;
use Bitrix\Vibecodeconnector\Internal\Service\App\AppApiKeyVersion;
use Bitrix\Vibecodeconnector\Public\Dto\App\AppApiKeyInfo;

final class AppApiKeyProvider
{
	public const ERROR_TOKEN_REQUIRED = 'APP_API_KEY_REQUIRED';

	public function __construct(
		private readonly ExternalTokenRepository $repository = new ExternalTokenRepository(),
		private readonly UserNameResolver $userNameResolver = new UserNameResolver(),
		private readonly AppApiKeyVersion $keyVersion = new AppApiKeyVersion(),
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

	private function findCurrent(?ExternalToken $token): ?ExternalToken
	{
		return $token && $this->keyVersion->isCurrent($token) ? $token : null;
	}
}
