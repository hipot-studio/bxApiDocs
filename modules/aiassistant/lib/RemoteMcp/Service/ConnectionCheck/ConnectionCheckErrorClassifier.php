<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\RemoteMcp\Service\ConnectionCheck;

use Bitrix\AiAssistant\RemoteMcp\Contract\McpConnectionErrorContract;
use Bitrix\Main\ArgumentException;
use Bitrix\Main\Web\Json;

final class ConnectionCheckErrorClassifier
{
	private const AUTH_KEYWORDS = [
		'unauthorized',
		'forbidden',
		'access denied',
		'access_denied',
		'invalid api key',
		'invalid_api_key',
		'invalid token',
		'invalid_token',
		'authentication failed',
		'auth failed',
		'unauthorised',
		'bad credentials',
		'invalid credentials',
		'invalid login',
		'invalid username',
		'incorrect password',
		'wrong password',
		'permission denied',
		'неверный логин',
		'неверного логина',
		'неверный пароль',
		'неверного пароля',
		'неверные учетные данные',
		'неверные учётные данные',
		'неправильный логин',
		'неправильный пароль',
		'неправильные учетные данные',
		'неправильные учётные данные',
		'ошибка авторизации',
		'ошибка аутентификации',
		'авторизация не выполнена',
		'аутентификация не выполнена',
		'доступ запрещен',
		'доступ запрещён',
	];

	private const TIMEOUT_KEYWORDS = [
		'timeout',
		'timed out',
		'time-out',
		'deadline exceeded',
		'read timeout',
		'connect timeout',
		'socket timeout',
		'stream timeout',
	];

	private const NETWORK_KEYWORDS = [
		'network',
		'connection refused',
		'connection reset',
		'failed to connect',
		'could not resolve',
		'host not found',
		'name or service not known',
		'no route to host',
		'unreachable',
		'dns',
		'ssl',
		'tls',
		'certificate',
		'peer',
	];

	public function classify(ConnectionCheckProbeResult $probeResult): ?ConnectionCheckFailure
	{
		$providerCode = $this->extractProviderCode($probeResult->responseText);
		$contextText = $this->normalizeContextText($probeResult->httpError . ' ' . $probeResult->responseText);

		if ($probeResult->requestFailed || $probeResult->httpStatus === 0)
		{
			if ($this->containsAny($contextText, self::TIMEOUT_KEYWORDS))
			{
				return new ConnectionCheckFailure(
					category: McpConnectionErrorContract::CATEGORY_NETWORK,
					code: McpConnectionErrorContract::CODE_NETWORK_TIMEOUT,
					message: 'Connection timed out during pre-check',
					httpStatus: $probeResult->httpStatus > 0 ? $probeResult->httpStatus : null,
					providerCode: $providerCode,
				);
			}

			return new ConnectionCheckFailure(
				category: McpConnectionErrorContract::CATEGORY_NETWORK,
				code: McpConnectionErrorContract::CODE_NETWORK_UNREACHABLE,
				message: 'Connection failed during pre-check',
				httpStatus: $probeResult->httpStatus > 0 ? $probeResult->httpStatus : null,
				providerCode: $providerCode,
			);
		}

		if (
			$probeResult->httpStatus === 401
			|| $probeResult->httpStatus === 403
			|| $this->isAuthProviderCode($providerCode)
			|| $this->containsAny($contextText, self::AUTH_KEYWORDS)
		)
		{
			return new ConnectionCheckFailure(
				category: McpConnectionErrorContract::CATEGORY_AUTHORIZATION,
				code: McpConnectionErrorContract::CODE_AUTH_INVALID_CREDENTIALS,
				message: 'Authorization failed during pre-check',
				httpStatus: $probeResult->httpStatus,
				providerCode: $providerCode,
			);
		}

		if ($probeResult->httpStatus === 408 || $this->containsAny($contextText, self::TIMEOUT_KEYWORDS))
		{
			return new ConnectionCheckFailure(
				category: McpConnectionErrorContract::CATEGORY_NETWORK,
				code: McpConnectionErrorContract::CODE_NETWORK_TIMEOUT,
				message: 'Connection timed out during pre-check',
				httpStatus: $probeResult->httpStatus,
				providerCode: $providerCode,
			);
		}

		if ($probeResult->httpStatus === 429)
		{
			return new ConnectionCheckFailure(
				category: McpConnectionErrorContract::CATEGORY_GENERIC,
				code: McpConnectionErrorContract::CODE_GENERIC_UNKNOWN,
				message: 'Rate limit during pre-check',
				httpStatus: $probeResult->httpStatus,
				providerCode: $providerCode,
			);
		}

		if ($this->containsAny($contextText, self::NETWORK_KEYWORDS))
		{
			return new ConnectionCheckFailure(
				category: McpConnectionErrorContract::CATEGORY_NETWORK,
				code: McpConnectionErrorContract::CODE_NETWORK_UNREACHABLE,
				message: 'Network error during pre-check',
				httpStatus: $probeResult->httpStatus,
				providerCode: $providerCode,
			);
		}

		if ($probeResult->httpStatus >= 500)
		{
			return new ConnectionCheckFailure(
				category: McpConnectionErrorContract::CATEGORY_GENERIC,
				code: McpConnectionErrorContract::CODE_GENERIC_UNKNOWN,
				message: 'Server error during pre-check',
				httpStatus: $probeResult->httpStatus,
				providerCode: $providerCode,
			);
		}

		if ($probeResult->isSuccessfulHttpResponse())
		{
			return null;
		}

		return new ConnectionCheckFailure(
			category: McpConnectionErrorContract::CATEGORY_GENERIC,
			code: McpConnectionErrorContract::CODE_GENERIC_UNKNOWN,
			message: 'Unknown server error during pre-check',
			httpStatus: $probeResult->httpStatus,
			providerCode: $providerCode,
		);
	}

	public function extractProviderCode(string $responseBody): ?string
	{
		if ($responseBody === '')
		{
			return null;
		}

		try
		{
			$decoded = Json::decode($responseBody);
			if (!is_array($decoded))
			{
				return null;
			}

			$candidateCodes = [
				$decoded['error']['code'] ?? null,
				$decoded['code'] ?? null,
				$decoded['error_code'] ?? null,
			];

			foreach ($candidateCodes as $candidateCode)
			{
				if (is_scalar($candidateCode) && $candidateCode !== '')
				{
					return (string)$candidateCode;
				}
			}
		}
		catch (ArgumentException)
		{
		}

		return null;
	}

	private function containsAny(string $haystack, array $needles): bool
	{
		if ($haystack === '')
		{
			return false;
		}

		foreach ($needles as $needle)
		{
			if ($needle !== '' && str_contains($haystack, $needle))
			{
				return true;
			}
		}

		return false;
	}

	private function normalizeContextText(string $contextText): string
	{
		$contextText = trim($contextText);
		if ($contextText === '')
		{
			return '';
		}

		return function_exists('mb_strtolower')
			? mb_strtolower($contextText)
			: strtolower($contextText)
		;
	}

	private function isAuthProviderCode(?string $providerCode): bool
	{
		if ($providerCode === null)
		{
			return false;
		}

		$normalizedCode = strtolower(trim($providerCode));
		if ($normalizedCode === '')
		{
			return false;
		}

		return in_array($normalizedCode, ['401', '403'], true)
			|| str_contains($normalizedCode, 'auth')
			|| str_contains($normalizedCode, 'unauthorized')
			|| str_contains($normalizedCode, 'forbidden')
			|| str_contains($normalizedCode, 'credential')
		;
	}
}
