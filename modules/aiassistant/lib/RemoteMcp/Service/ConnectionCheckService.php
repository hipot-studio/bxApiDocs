<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\RemoteMcp\Service;

use Bitrix\AiAssistant\Facade\TracedLogger;
use Bitrix\AiAssistant\RemoteMcp\Contract\McpConnectionErrorContract;
use Bitrix\AiAssistant\RemoteMcp\Dto\McpServerDto;
use Bitrix\AiAssistant\RemoteMcp\Dto\McpUserAuthDto;
use Bitrix\AiAssistant\RemoteMcp\Enum\McpAuthType;
use Bitrix\AiAssistant\RemoteMcp\Enum\McpTransportType;
use Bitrix\AiAssistant\RemoteMcp\Service\ConnectionCheck\ConnectionCheckErrorClassifier;
use Bitrix\AiAssistant\RemoteMcp\Service\ConnectionCheck\ConnectionCheckOutcome;
use Bitrix\AiAssistant\RemoteMcp\Service\ConnectionCheck\HttpMcpConnectionProbe;
use Bitrix\AiAssistant\RemoteMcp\Service\ConnectionCheck\McpInitializeResponseValidator;
use Bitrix\Main\Error;
use Bitrix\Main\Result;

/**
 * Performs MCP connection pre-check before authorization save.
 *
 * Scope of this service:
 * - Transport: http only
 * - Auth types: apiKey and basic1c only
 * - Timeout: 5 seconds
 */
class ConnectionCheckService
{
	private const CODE_OK = 'OK';

	public function __construct(
		private readonly TracedLogger $logger,
		private readonly HttpMcpConnectionProbe $connectionProbe,
		private readonly ConnectionCheckErrorClassifier $errorClassifier,
		private readonly McpInitializeResponseValidator $initializeResponseValidator,
	)
	{
	}

	public function isSupported(McpServerDto $server, McpUserAuthDto $authDto): bool
	{
		// Scope is intentionally limited:
		// - SSE pre-check is skipped because external SSE MCP providers are not implemented yet.
		// - OAuth has a separate authorization verification flow and is not handled here.
		return $server->transportType === McpTransportType::Http
			&& in_array($authDto->authType, [McpAuthType::ApiKey, McpAuthType::Basic1c], true)
		;
	}

	public function check(McpServerDto $server, McpUserAuthDto $authDto): Result
	{
		if (!$this->isSupported($server, $authDto))
		{
			return $this->createFailureResult(
				category: McpConnectionErrorContract::CATEGORY_GENERIC,
				code: McpConnectionErrorContract::CODE_GENERIC_UNKNOWN,
				message: 'Connection pre-check is not supported for this transport/auth type',
			);
		}

		try
		{
			$probeResult = $this->connectionProbe->probe($server, $authDto);
			$providerCode = $this->errorClassifier->extractProviderCode($probeResult->responseText);
			$handshakeValidationError = null;
			if ($probeResult->isSuccessfulHttpResponse())
			{
				$handshakeValidationError = $this->initializeResponseValidator->validate($probeResult->responseText);
				if ($handshakeValidationError === null)
				{
					return $this->createSuccessResult();
				}
			}

			$classifiedFailure = $this->errorClassifier->classify($probeResult);
			if ($classifiedFailure !== null)
			{
				return $this->createFailureResult(
					category: $classifiedFailure->category,
					code: $classifiedFailure->code,
					message: $classifiedFailure->message,
					httpStatus: $classifiedFailure->httpStatus,
					providerCode: $classifiedFailure->providerCode,
				);
			}

			if ($handshakeValidationError !== null)
			{
				return $this->createFailureResult(
					category: McpConnectionErrorContract::CATEGORY_GENERIC,
					code: McpConnectionErrorContract::CODE_GENERIC_UNKNOWN,
					message: $handshakeValidationError,
					httpStatus: $probeResult->httpStatus,
					providerCode: $providerCode,
				);
			}

			return $this->createFailureResult(
				category: McpConnectionErrorContract::CATEGORY_GENERIC,
				code: McpConnectionErrorContract::CODE_GENERIC_UNKNOWN,
				message: 'Unknown server error during pre-check',
				httpStatus: $probeResult->httpStatus,
				providerCode: $providerCode,
			);
		}
		catch (\Throwable $e)
		{
			$this->logger->warning('Unexpected error during MCP connection pre-check', [
				'exceptionClass' => $e::class,
				'message' => $e->getMessage(),
			]);

			return $this->createFailureResult(
				category: McpConnectionErrorContract::CATEGORY_GENERIC,
				code: McpConnectionErrorContract::CODE_GENERIC_UNKNOWN,
				message: 'Unexpected error during connection pre-check',
				exceptionClass: $e::class,
			);
		}
	}

	public function shouldRunPreCheck(McpServerDto $server, McpUserAuthDto $authDto, ?McpUserAuthDto $existingAuth): bool
	{
		if (!$this->isSupported($server, $authDto))
		{
			return false;
		}

		if ($authDto->id === null)
		{
			return true;
		}

		if ($existingAuth === null || $existingAuth->authType !== $authDto->authType)
		{
			return true;
		}

		return $this->extractCredentialFields($authDto) !== $this->extractCredentialFields($existingAuth);
	}

	public function buildSafePreCheckApiError(Result $preCheckResult): Error
	{
		$data = $preCheckResult->getData();
		$rawCode = is_scalar($data['code'] ?? null) ? (string)$data['code'] : '';
		$code = $this->normalizePreCheckCode($rawCode);
		$category = $this->normalizePreCheckCategory($data['category'] ?? null);

		// Unknown code is treated as generic failure for API clients.
		if (
			$code === McpConnectionErrorContract::CODE_GENERIC_UNKNOWN
			&& $rawCode !== McpConnectionErrorContract::CODE_GENERIC_UNKNOWN
		)
		{
			$category = McpConnectionErrorContract::CATEGORY_GENERIC;
		}

		return new Error(
			'Connection pre-check failed',
			$code,
			[
				'category' => $category,
				'code' => $code,
			],
		);
	}

	public function logPreCheckFailure(Result $preCheckResult, McpServerDto $server, McpUserAuthDto $authDto): void
	{
		$data = $preCheckResult->getData();
		$debug = is_array($data['debug'] ?? null) ? $data['debug'] : [];

		$this->logger->warning('MCP connection pre-check failed', [
			'mcpServerId' => $server->id,
			'mcpServerUrl' => $server->serverUrl,
			'authId' => $authDto->id,
			'userId' => $authDto->userId,
			'authType' => $authDto->authType->value,
			'category' => $this->normalizePreCheckCategory($data['category'] ?? null),
			'code' => $this->normalizePreCheckCode(is_scalar($data['code'] ?? null) ? (string)$data['code'] : ''),
			'message' => (string)($data['message'] ?? ''),
			'debug' => [
				'httpStatus' => $debug['httpStatus'] ?? null,
				'providerCode' => $debug['providerCode'] ?? null,
				'exceptionClass' => $debug['exceptionClass'] ?? null,
			],
		]);
	}

	private function extractCredentialFields(McpUserAuthDto $authDto): array
	{
		$authData = $authDto->authData ?? [];

		return match ($authDto->authType)
		{
			McpAuthType::ApiKey => [
				'api_key' => (string)($authData['api_key'] ?? ''),
			],
			McpAuthType::Basic1c => [
				'server' => (string)($authData['server'] ?? ''),
				'login' => (string)($authData['login'] ?? ''),
				'password' => (string)($authData['password'] ?? ''),
			],
			default => [],
		};
	}

	private function normalizePreCheckCategory(mixed $category): string
	{
		return McpConnectionErrorContract::normalizeCategory($category);
	}

	private function normalizePreCheckCode(string $code): string
	{
		return McpConnectionErrorContract::normalizeCode($code);
	}

	private function createSuccessResult(): Result
	{
		$result = new Result();
		$result->setData([
			'status' => ConnectionCheckOutcome::STATUS_OK,
			'category' => null,
			'code' => self::CODE_OK,
			'message' => '',
			'debug' => [
				'httpStatus' => null,
				'providerCode' => null,
				'exceptionClass' => null,
			],
		]);

		return $result;
	}

	private function createFailureResult(
		string $category,
		string $code,
		string $message,
		?int $httpStatus = null,
		?string $providerCode = null,
		?string $exceptionClass = null,
	): Result
	{
		$result = new Result();
		$data = [
			'status' => ConnectionCheckOutcome::STATUS_FAIL,
			'category' => $category,
			'code' => $code,
			'message' => $message,
			'debug' => [
				'httpStatus' => $httpStatus,
				'providerCode' => $providerCode,
				'exceptionClass' => $exceptionClass,
			],
		];

		$result->setData($data);
		$result->addError(new Error($message, $code, $data));

		return $result;
	}
}
