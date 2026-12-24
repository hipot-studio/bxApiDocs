<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\RemoteMcp\Service;

use Bitrix\AiAssistant\RemoteMcp\Contract\McpSelectionContract;
use Bitrix\Main\Application;
use Bitrix\Main\ArgumentException;
use Bitrix\Main\Config;
use Bitrix\Main\Error;
use Bitrix\Main\Result;
use Bitrix\Main\Web\Http;
use Bitrix\Main\Web\HttpClient;
use Bitrix\Main\Web\Json;
use Bitrix\Main\Web\Uri;
use Psr\Http\Message\ResponseInterface;
use Throwable;

/**
 * OAuth 2.1 client service with dynamic client registration support
 * Implements MCP specification for OAuth 2.1 authorization
 */
class OAuth21Client
{
	private const HTTP_TIMEOUT = 30;

	/**
	 * Refresh OAuth token using refresh token
	 * 
	 * @param string $tokenEndpoint OAuth provider's token endpoint URL
	 * @param string $clientId OAuth client ID (from dynamic registration)
	 * @param string $refreshToken Refresh token to use
	 * @param string $resource Resource identifier for the MCP server
	 * @param string|null $clientSecret OAuth client secret (if required by provider)
	 * @param array $additionalParams Additional parameters for token request
	 * @return Result Result containing new token data or errors
	 */
	public function refreshToken(
		string $tokenEndpoint,
		string $clientId,
		string $refreshToken,
		string $resource,
		?string $clientSecret = null,
		array $additionalParams = []
	): Result
	{
		return $this->refreshTokens([[
			'tokenEndpoint' => $tokenEndpoint,
			'clientId' => $clientId,
			'refreshToken' => $refreshToken,
			'resource' => $resource,
			'clientSecret' => $clientSecret,
			'additionalParams' => $additionalParams,
		]])[0];
	}

	/**
	 * Every request is submitted before any response is awaited. The selection wire limit is also
	 * the hard concurrency bound, so a caller cannot turn this batch into an unbounded fan-out.
	 *
	 * @param list<array{
	 *     tokenEndpoint: string,
	 *     clientId: string,
	 *     refreshToken: string,
	 *     resource: string,
	 *     clientSecret?: ?string,
	 *     additionalParams?: array<string, mixed>
	 * }> $requests
	 * @return list<Result>
	 */
	public function refreshTokens(array $requests): array
	{
		if ($requests === [])
		{
			return [];
		}

		if (!array_is_list($requests) || count($requests) > McpSelectionContract::MAX_AUTH_IDS)
		{
			return array_values(array_map(
				fn(): Result => $this->buildErrorResult('OAuth refresh batch is invalid'),
				$requests,
			));
		}

		$httpClient = $this->createHttpClient();
		$promises = [];
		$results = [];
		foreach ($requests as $index => $request)
		{
			try
			{
				$promises[$index] = $httpClient->sendAsyncRequest($this->buildRefreshRequest($request));
			}
			catch (Throwable $exception)
			{
				$this->logException($exception);
				$results[$index] = $this->buildErrorResult('OAuth refresh request failed');
			}
		}

		foreach ($promises as $index => $promise)
		{
			try
			{
				$results[$index] = $this->buildRefreshResult($promise->wait());
			}
			catch (Throwable $exception)
			{
				$this->logException($exception);
				$results[$index] = $this->buildErrorResult('OAuth refresh request failed');
			}
		}

		ksort($results);

		return array_values($results);
	}

	protected function createHttpClient(): HttpClient
	{
		$httpClient = new HttpClient(['privateIp' => false]);
		$httpClient->setTimeout(self::HTTP_TIMEOUT);
		$httpClient->setStreamTimeout(self::HTTP_TIMEOUT);

		$exceptionHandling = Config\Configuration::getValue('exception_handling');
		if (($exceptionHandling['debug'] ?? false) === true)
		{
			$httpClient->disableSslVerification();
		}

		return $httpClient;
	}

	/**
	 * @param array{
	 *     tokenEndpoint: string,
	 *     clientId: string,
	 *     refreshToken: string,
	 *     resource: string,
	 *     clientSecret?: ?string,
	 *     additionalParams?: array<string, mixed>
	 * } $request
	 */
	private function buildRefreshRequest(array $request): Http\Request
	{
		$params = [
			'grant_type' => 'refresh_token',
			'client_id' => $request['clientId'],
			'refresh_token' => $request['refreshToken'],
			'resource' => $request['resource'],
		];

		if (($request['clientSecret'] ?? null) !== null)
		{
			$params['client_secret'] = $request['clientSecret'];
		}

		$params = array_merge($params, $request['additionalParams'] ?? []);

		return new Http\Request(
			Http\Method::POST,
			new Uri($request['tokenEndpoint']),
			[
				'Content-Type' => 'application/x-www-form-urlencoded',
				'Accept' => 'application/json',
			],
			new Http\FormStream($params),
		);
	}

	private function buildRefreshResult(ResponseInterface $response): Result
	{
		$responseData = $this->parseJsonResponse((string)$response->getBody());
		if (!$responseData)
		{
			return $this->buildErrorResult('Invalid response from OAuth provider');
		}

		if (isset($responseData['error']))
		{
			$errorMessage = $responseData['error_description'] ?? $responseData['error'];

			return $this->buildErrorResult("OAuth error: {$errorMessage}");
		}

		if ($response->getStatusCode() < 200 || $response->getStatusCode() >= 300)
		{
			return $this->buildErrorResult(
				'OAuth provider returned HTTP status ' . $response->getStatusCode(),
			);
		}

		if (empty($responseData['access_token']))
		{
			return $this->buildErrorResult('No access token in OAuth response');
		}

		$result = new Result();
		$result->setData($responseData);

		return $result;
	}

	private function buildErrorResult(string $message): Result
	{
		$result = new Result();
		$result->addError(new Error($message));

		return $result;
	}

	private function logException(Throwable $exception): void
	{
		Application::getInstance()->getExceptionHandler()->writeToLog($exception);
	}

	/**
	 * Parse JSON response and handle errors
	 * 
	 * @param string $response HTTP response body
	 * @return array|null Parsed response data or null if parsing failed
	 */
	private function parseJsonResponse(string $response): ?array
	{
		try
		{
			$data = Json::decode($response);

			return is_array($data) ? $data : null;
		}
		catch (ArgumentException $e)
		{
			return null;
		}
	}
}
