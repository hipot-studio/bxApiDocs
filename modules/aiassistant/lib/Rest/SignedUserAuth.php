<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\Rest;

use Bitrix\AiAssistant\Request\Service\Authentication\RequestSignerService;
use Bitrix\Main\Application;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\Security\Sign\BadSignatureException;
use Bitrix\Rest\Engine\ScopeManager;
use CRestServer;
use CRestUtil;

final class SignedUserAuth
{
	public const AUTH_TYPE = 'aiassistant_signed_user';
	private const HEADER_NAME = RequestSignerService::HEADER_NAME;

	public static function onRestCheckAuth(array $query, mixed $scope, &$result): ?bool
	{
		$signedUserId = self::extractSignedUserId();
		if ($signedUserId === '')
		{
			return null;
		}

		try
		{
			$userId = self::getRequestSigner()->resolveSignedUserId($signedUserId);
		}
		catch (BadSignatureException)
		{
			self::getAuditor()->logFailure('INVALID_SIGNATURE', null, null);
			$result = [
				'error' => 'ACCESS_DENIED',
				'error_description' => 'Authentication failed',
			];

			return false;
		}

		if (!self::getSignedUserAccessGate()->canAuthorize($userId))
		{
			self::getAuditor()->logFailure('USER_DENIED', $userId, null);
			$result = [
				'error' => 'ACCESS_DENIED',
				'error_description' => 'Authentication failed',
			];

			return false;
		}

		$method = self::resolveCurrentMethod();
		if ($method === null)
		{
			self::getAuditor()->logFailure('METHOD_UNRESOLVED', $userId, null);
			$result = [
				'error' => 'METHOD_NOT_ALLOWED',
				'error_description' => 'Could not resolve REST method for policy check',
			];

			return false;
		}

		$decision = SignedUserRestAccessPolicy::decide($method, $query);
		if (!$decision->isAllowed())
		{
			self::getAuditor()->logFailure('METHOD_NOT_ALLOWED', $userId, $method);
			$result = [
				'error' => 'METHOD_NOT_ALLOWED',
				'error_description' => (string)$decision->getErrorDescription(),
			];

			return false;
		}

		$result = [
			'user_id' => $userId,
			'auth_type' => self::AUTH_TYPE,
			'parameters_clear' => [],
			'scope' => self::resolveResponseScope($decision, $scope),
		];

		if (!CRestUtil::makeAuth($result, self::AUTH_TYPE))
		{
			self::getAuditor()->logFailure('AUTHORIZATION_FAILED', $userId, $method);
			$result = [
				'error' => 'AUTHORIZATION_ERROR',
				'error_description' => 'Could not authorize user from X-Signed-User-Id',
			];

			return false;
		}

		return true;
	}

	private static function resolveResponseScope(SignedUserRestPolicyDecision $decision, mixed $scope): string
	{
		// Batch needs the full scope envelope so nested allowed methods do
		// not trip Bitrix's internal/public scope-alias mismatch checks.
		if ($decision->shouldUseFullScopeEnvelope())
		{
			return implode(',', ScopeManager::getInstance()->listScope());
		}

		if ($decision->getScope() === null)
		{
			return $scope === CRestUtil::GLOBAL_SCOPE ? '' : (string)$scope;
		}

		return (string)$decision->getScope();
	}

	private static function extractSignedUserId(): string
	{
		$request = Application::getInstance()->getContext()->getRequest();
		$value = $request->getHeader(self::HEADER_NAME);
		if (!is_string($value))
		{
			return '';
		}

		return trim($value);
	}

	private static function getRequestSigner(): RequestSignerService
	{
		return ServiceLocator::getInstance()->get(RequestSignerService::class);
	}

	private static function getSignedUserAccessGate(): SignedUserAccessGate
	{
		return ServiceLocator::getInstance()->get(SignedUserAccessGate::class);
	}

	private static function getAuditor(): SignedUserAuthAuditor
	{
		return ServiceLocator::getInstance()->get(SignedUserAuthAuditor::class);
	}

	private static function resolveCurrentMethod(): ?string
	{
		$server = CRestServer::instance();
		if ($server === null)
		{
			return null;
		}

		$method = $server->getMethod();

		return is_string($method) && $method !== '' ? mb_strtolower($method) : null;
	}
}
