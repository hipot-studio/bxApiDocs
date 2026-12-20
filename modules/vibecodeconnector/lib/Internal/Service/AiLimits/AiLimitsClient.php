<?php

declare(strict_types=1);

namespace Bitrix\Vibecodeconnector\Internal\Service\AiLimits;

use Bitrix\Main\Error;
use Bitrix\Main\Result;
use Bitrix\Main\Web\HttpClient;
use Bitrix\Vibecodeconnector\Internal\Dto\AiLimits\AiSubscriptionState;
use Bitrix\Vibecodeconnector\Internal\Dto\AiLimits\ResetRequest;
use Bitrix\Vibecodeconnector\Internal\Service\Vibecode\AbstractMicroserviceClient;

final class AiLimitsClient extends AbstractMicroserviceClient
{
	private ?string $lastRetryAfter = null;
	private bool $decodeRateLimitResponse = false;

	public const MAX_USER_IDS = 50;
	public const TIMEOUT_SECONDS = 5;
	public const ERROR_INVALID_USER_IDS = 'AI_LIMITS_INVALID_USER_IDS';
	public const ERROR_TOO_MANY_USER_IDS = 'AI_LIMITS_TOO_MANY_USER_IDS';

	private const STREAM_TIMEOUT_SECONDS = 10;
	private const ACTION_USER_GET = 'aiLimits.user.get';
	private const ACTION_PORTAL_GET = 'aiLimits.portal.get';

	public function fetchUsers(string $memberId, array $bitrixUserIds): Result
	{
		if (count($bitrixUserIds) > self::MAX_USER_IDS)
		{
			return $this->errorResult(
				'No more than ' . self::MAX_USER_IDS . ' user ids are allowed per request',
				self::ERROR_TOO_MANY_USER_IDS,
			);
		}

		$userIds = $this->normalizeUserIds($bitrixUserIds);
		if ($userIds === null)
		{
			return $this->errorResult('User ids must be a non-empty list of positive integers', self::ERROR_INVALID_USER_IDS);
		}

		return $this->performRequest(self::ACTION_USER_GET, [
			'memberId' => $memberId,
			'bitrixUserIds' => $userIds,
		]);
	}

	public function fetchPortal(string $memberId, AiSubscriptionState $subscription): Result
	{
		return $this->performRequest(self::ACTION_PORTAL_GET, [
			'memberId' => $memberId,
			'subscription' => $subscription->toArray(),
		]);
	}

	public function fetchUsage(string $memberId, string $windowId): Result
	{
		if (trim($memberId) === '' || mb_strlen($memberId) > 64
			|| !in_array($windowId, ['day', 'week', 'month'], true))
		{
			return $this->errorResult('BAD_PARAMS', 'AI_LIMITS_BAD_PARAMS');
		}

		$this->decodeRateLimitResponse = true;
		try
		{
			return $this->performRequest('aiLimits.usage.get', [
				'memberId' => $memberId,
				'windowId' => $windowId,
			]);
		}
		finally
		{
			$this->decodeRateLimitResponse = false;
		}
	}

	public function setSwitch(string $memberId, string $scope, bool $on, int $version): Result
	{
		if (trim($memberId) === '' || mb_strlen($memberId) > 64
			|| !in_array($scope, ['company', 'personal'], true)
			|| $version < 1 || $version > 9_007_199_254_740_991)
		{
			return $this->errorResult('BAD_PARAMS', 'AI_LIMITS_BAD_PARAMS');
		}

		$this->decodeRateLimitResponse = true;
		try
		{
			return $this->performRequest('aiLimits.switch.set', [
				'memberId' => $memberId,
				$scope => ['on' => $on, 'version' => $version],
			]);
		}
		finally
		{
			$this->decodeRateLimitResponse = false;
		}
	}

	public function resetUser(ResetRequest $request, array $serverContext): Result
	{
		return $this->sendReset('aiLimits.user.reset', $request->toArray(), $serverContext);
	}

	public function resetPortal(ResetRequest $request, array $serverContext): Result
	{
		return $this->sendReset('aiLimits.portal.reset', $request->toArray(), $serverContext);
	}

	public function fetchResetOperation(array $selector, array $serverContext): Result
	{
		$allowed = ['operationId', 'requestId', 'requestPortalKey'];
		$operation = array_key_exists('operationId', $selector);
		$request = array_key_exists('requestId', $selector);
		if (array_diff(array_keys($selector), $allowed) || $operation === $request
			|| ($operation && array_key_exists('requestPortalKey', $selector)))
		{
			return $this->errorResult('BAD_PARAMS', 'AI_LIMITS_BAD_PARAMS');
		}
		$key = $operation ? 'operationId' : 'requestId';
		if (!is_string($selector[$key])
			|| preg_match('/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/i', $selector[$key]) !== 1
			|| (array_key_exists('requestPortalKey', $selector)
				&& (!is_string($selector['requestPortalKey']) || trim($selector['requestPortalKey']) === '')))
		{
			return $this->errorResult('BAD_PARAMS', 'AI_LIMITS_BAD_PARAMS');
		}
		$selector[$key] = strtolower($selector[$key]);

		return $this->sendReset('aiLimits.reset.operation.get', $selector, $serverContext);
	}

	private function sendReset(string $action, array $parameters, array $context): Result
	{
		$portal = $action === 'aiLimits.portal.reset';
		$allowed = ['memberId', 'b24UserId'];
		if ($portal || $action === 'aiLimits.reset.operation.get')
		{
			$allowed[] = 'isAdmin';
		}
		if ($portal)
		{
			$allowed[] = 'subscription';
		}
		$member = $context['memberId'] ?? null;
		$user = $context['b24UserId'] ?? null;
		if (array_diff(array_keys($context), $allowed)
			|| !is_string($member) || trim($member) === '' || mb_strlen($member) > 64
			|| !is_int($user) || $user < 1
			|| ($portal && !array_key_exists('isAdmin', $context))
			|| (array_key_exists('isAdmin', $context) && !is_bool($context['isAdmin'])))
		{
			return $this->errorResult('BAD_PARAMS', 'AI_LIMITS_BAD_PARAMS');
		}
		if (array_key_exists('subscription', $context))
		{
			$subscription = $context['subscription'];
			if (!is_array($subscription)
				|| array_diff(array_keys($subscription), ['active', 'checkedAt', 'count', 'endsAt'])
				|| !is_bool($subscription['active'] ?? null)
				|| PlatformDate::parse($subscription['checkedAt'] ?? null) === null
				|| (isset($subscription['count'])
					&& (!is_int($subscription['count']) || $subscription['count'] < ($subscription['active'] ? 1 : 0)))
				|| (isset($subscription['endsAt']) && PlatformDate::parse($subscription['endsAt']) === null))
			{
				return $this->errorResult('BAD_PARAMS', 'AI_LIMITS_BAD_PARAMS');
			}
			$context['subscription'] += ['count' => null, 'endsAt' => null];
		}

		$this->decodeRateLimitResponse = true;
		try
		{
			$result = $this->performRequest($action, array_merge($context, $parameters));
		}
		finally
		{
			$this->decodeRateLimitResponse = false;
		}

		return new ResetTransportResult($result, $this->lastRetryAfter);
	}

	protected function buildResult(HttpClient $httpClient, bool $requestResult): Result
	{
		$this->lastRetryAfter = null;
		if ($requestResult)
		{
			$this->lastRetryAfter = ResetTransportResult::validateRetryAfter(
				$httpClient->getHeaders()->get('Retry-After'),
			);
		}

		return parent::buildResult($httpClient, $requestResult);
	}

	protected function createAnswerForJsonResponse($queryResult, $response, $errors, $status): Result
	{
		if (!$this->decodeRateLimitResponse || !$queryResult || (int)$status !== 429)
		{
			return parent::createAnswerForJsonResponse($queryResult, $response, $errors, $status);
		}

		$result = parent::createAnswerForJsonResponse($queryResult, $response, $errors, 200);
		if ($result->isSuccess())
		{
			return $this->errorResult('Invalid Vibecode response', 'PROTOCOL_ERROR');
		}

		return $result;
	}

	public function getHttpClientParameters(): array
	{
		return array_replace(parent::getHttpClientParameters(), [
			'socketTimeout' => self::TIMEOUT_SECONDS,
			'streamTimeout' => self::STREAM_TIMEOUT_SECONDS,
		]);
	}

	/**
	 * @return int[]|null
	 */
	private function normalizeUserIds(array $bitrixUserIds): ?array
	{
		if ($bitrixUserIds === [])
		{
			return null;
		}

		$userIds = [];
		foreach ($bitrixUserIds as $bitrixUserId)
		{
			$userId = is_int($bitrixUserId) || is_string($bitrixUserId)
				? filter_var($bitrixUserId, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]])
				: false;
			if ($userId === false)
			{
				return null;
			}

			$userIds[] = $userId;
		}

		return $userIds;
	}

	private function errorResult(string $message, string $code): Result
	{
		return (new Result())->addError(new Error($message, $code));
	}
}
