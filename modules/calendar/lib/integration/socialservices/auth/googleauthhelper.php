<?php

declare(strict_types=1);

namespace Bitrix\Calendar\Integration\Socialservices\Auth;

use Bitrix\Calendar\Internal\Integration\Socialservices\Auth\AbstractAuthService;
use Bitrix\Calendar\Synchronization\Internal\Exception\LogicException;
use Bitrix\Calendar\Synchronization\Internal\Exception\NoLogSynchronizerException;
use Bitrix\Calendar\Synchronization\Internal\Exception\Repository\RepositoryReadException;
use Bitrix\Calendar\Synchronization\Internal\Exception\Vendor\AuthorizationException;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\Loader;
use Bitrix\Main\SystemException;
use Bitrix\Socialservices\UserTable;
use CGoogleOAuthInterface;
use CGoogleProxyOAuthInterface;
use CSocServGoogleOAuth;
use CSocServGoogleProxyOAuth;

class GoogleAuthHelper extends AbstractAuthService
{
	/**
	 * @param int $userId
	 * @param bool $forceRefresh
	 *
	 * @return CGoogleOAuthInterface
	 *
	 * @throws RepositoryReadException
	 * @throws AuthorizationException
	 * @throws NoLogSynchronizerException
	 */
	public static function getUserAuthEntity(int $userId, bool $forceRefresh = false): CGoogleOAuthInterface
	{
		if (!Loader::includeModule('socialservices'))
		{
			throw new LogicException('The module "socialservices" did not loaded but user is authorized');
		}

		return ServiceLocator::getInstance()
			->get(GoogleAuthHelper::class)
			->prepareAuthEntity($userId, $forceRefresh)
		;
	}

	/** Identifies a temporary Google OAuth refresh failure for legacy consumers. */
	public static function isTemporaryAuthError(SystemException $exception): bool
	{
		return $exception instanceof NoLogSynchronizerException;
	}

	/**
	 * @throws SystemException
	 */
	protected function prepareAuthEntity(int $userId, bool $forceRefresh): CGoogleOAuthInterface
	{
		$tokens = $this->getGoogleUserTokens($userId);
		$authEntity = $this->createAuthEntity($userId);
		$authEntity->setToken($tokens['OATOKEN'] ?? '');
		$authEntity->setAccessTokenExpires($tokens['OATOKEN_EXPIRES'] ?? 0);
		$authEntity->setRefreshToken($tokens['REFRESH_TOKEN'] ?? '');

		if (!$forceRefresh && $authEntity->getToken() && $authEntity->checkAccessToken())
		{
			return $authEntity;
		}

		if (
			!empty($tokens['REFRESH_TOKEN'])
			&& $authEntity->getAppID()
			&& ($authEntity instanceof CGoogleProxyOAuthInterface || $authEntity->getAppSecret())
		)
		{
			if ($authEntity->getNewAccessToken($tokens['REFRESH_TOKEN'], $userId, true))
			{
				return $authEntity;
			}

			$error = $authEntity->getError();
			if (
				!is_string($error)
				|| $error === ''
				|| in_array($error, ['server_error', 'temporarily_unavailable'], true)
			)
			{
				throw new NoLogSynchronizerException('Temporary Google OAuth token refresh failure');
			}
		}

		throw new AuthorizationException(
			sprintf('Unable to get Google OAuth token for user %d', $userId),
			401,
		);
	}

	protected function getGoogleUserTokens(int $userId): ?array
	{
		if ($userId <= 0)
		{
			return null;
		}

		$tokens = UserTable::getList([
			'filter' => [
				'=USER_ID' => $userId,
				'=EXTERNAL_AUTH_ID' => 'GoogleOAuth',
			],
			'select' => ['USER_ID', 'XML_ID', 'OATOKEN', 'OATOKEN_EXPIRES', 'REFRESH_TOKEN', 'PERMISSIONS'],
		])->fetch();

		return $tokens ?: null;
	}

	protected function createAuthEntity(int $userId): CGoogleOAuthInterface
	{
		if (CSocServGoogleProxyOAuth::isProxyAuth())
		{
			$auth = new CSocServGoogleProxyOAuth($userId);
		}
		else
		{
			$auth = new CSocServGoogleOAuth($userId);
		}

		$authEntity = $auth->getEntityOAuth();

		$authEntity->addScope([
			'https://www.googleapis.com/auth/calendar',
			'https://www.googleapis.com/auth/calendar.readonly',
		]);
		$authEntity->removeScope('https://www.googleapis.com/auth/drive');

		$authEntity->setUser($userId);

		return $authEntity;
	}

	/**
	 * @throws RepositoryReadException
	 *
	 * @noinspection PhpDocMissingThrowsInspection
	 */
	public static function getStoredTokens(int $userId): ?array
	{
		/** @noinspection PhpUnhandledExceptionInspection */
		return ServiceLocator::getInstance()
			->get(GoogleAuthHelper::class)
			->getUserTokens($userId, 'GoogleOAuth')
		;
	}
}
