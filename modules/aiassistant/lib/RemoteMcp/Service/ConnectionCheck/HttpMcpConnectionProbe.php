<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\RemoteMcp\Service\ConnectionCheck;

use Bitrix\AiAssistant\RemoteMcp\Dto\McpServerDto;
use Bitrix\AiAssistant\RemoteMcp\Dto\McpUserAuthDto;
use Bitrix\AiAssistant\RemoteMcp\Enum\McpAuthType;
use Bitrix\Main\Config;
use Bitrix\Main\Security\Random;
use Bitrix\Main\Web\HttpClient;
use Bitrix\Main\Web\Json;

final class HttpMcpConnectionProbe
{
	private const HTTP_TIMEOUT = 5;
	private const USER_AGENT = 'Bitrix24-MCP-Client/1.0';

	public function probe(McpServerDto $server, McpUserAuthDto $authDto): ConnectionCheckProbeResult
	{
		$httpClient = $this->buildHttpClient();
		$this->applyAuthHeaders($httpClient, $authDto);

		$response = $httpClient->post(
			$server->serverUrl,
			Json::encode($this->buildInitializePayload()),
		);

		$status = $httpClient->getStatus();

		return new ConnectionCheckProbeResult(
			httpStatus: $status,
			responseText: is_string($response) ? $response : '',
			httpError: $this->normalizeHttpError($httpClient->getError()),
			requestFailed: $response === false || $status === 0,
		);
	}

	private function buildHttpClient(): HttpClient
	{
		$httpClient = new HttpClient([
			'waitResponse' => true,
			'socketTimeout' => self::HTTP_TIMEOUT,
			'streamTimeout' => self::HTTP_TIMEOUT,
			'redirect' => false,
			'privateIp' => false,
		]);

		$exceptionHandling = Config\Configuration::getValue('exception_handling');
		if (is_array($exceptionHandling) && ($exceptionHandling['debug'] ?? false))
		{
			$httpClient->disableSslVerification();
		}

		$httpClient->setHeader('Content-Type', 'application/json');
		$httpClient->setHeader('Accept', 'application/json, text/event-stream');
		$httpClient->setHeader('User-Agent', self::USER_AGENT);
		$httpClient->setHeader('MCP-Protocol-Version', McpProtocolVersion::LATEST);

		return $httpClient;
	}

	private function applyAuthHeaders(HttpClient $httpClient, McpUserAuthDto $authDto): void
	{
		$authData = $authDto->authData ?? [];

		if ($authDto->authType === McpAuthType::ApiKey)
		{
			$apiKey = (string)($authData['api_key'] ?? '');
			$httpClient->setHeader('Authorization', 'Bearer ' . $apiKey);

			return;
		}

		if ($authDto->authType === McpAuthType::Basic1c)
		{
			$httpClient->setHeader('x-1c-base-url', (string)($authData['server'] ?? ''));
			$httpClient->setHeader('x-1c-username', urlencode((string)($authData['login'] ?? '')));
			$httpClient->setHeader('x-1c-password', urlencode((string)($authData['password'] ?? '')));
		}
	}

	private function buildInitializePayload(): array
	{
		return [
			'jsonrpc' => '2.0',
			'id' => 'bitrix24-precheck-' . Random::getString(16, true),
			'method' => 'initialize',
			'params' => [
				'protocolVersion' => McpProtocolVersion::LATEST,
				'capabilities' => new \stdClass(),
				'clientInfo' => [
					'name' => 'Bitrix24 MCP Connection Checker',
					'version' => '1.0',
				],
			],
		];
	}

	private function normalizeHttpError(array|string $httpError): string
	{
		if (is_array($httpError))
		{
			$parts = [];
			foreach ($httpError as $key => $message)
			{
				$parts[] = (string)$key . ':' . (string)$message;
			}

			return implode('; ', $parts);
		}

		return (string)$httpError;
	}
}
