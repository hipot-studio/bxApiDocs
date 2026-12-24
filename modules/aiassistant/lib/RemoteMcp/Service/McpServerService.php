<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\RemoteMcp\Service;

use Bitrix\AiAssistant\RemoteMcp\Dto\McpServerDto;
use Bitrix\AiAssistant\RemoteMcp\Enum\McpAuthType;
use Bitrix\AiAssistant\RemoteMcp\Enum\McpSourceType;
use Bitrix\AiAssistant\RemoteMcp\Repository\McpServerRepository;
use Bitrix\AiAssistant\RemoteMcp\Repository\AuthorizationRepository;
use Bitrix\Main\Application;
use Bitrix\Main\ArgumentException;
use Bitrix\Main\Error;
use Bitrix\Main\Result;
use Bitrix\Main\Web\HttpClient;
use Bitrix\Main\Web\Json;

/**
 * Business logic service for MCP registry operations
 * Handles validation, business rules, and orchestrates workflow
 * Uses McpRegistryManager for data access operations
 */
class McpServerService
{
	public function __construct(
		private readonly McpServerRepository $mcpServerRepository,
		private readonly AuthorizationRepository $authorizationRepository,
	)
	{
	}

	/**
	 * Create new MCP server with business logic validation
	 */
	public function createServer(McpServerDto $serverDto): Result
	{
		$businessValidation = $this->validateBusinessRules($serverDto);
		if (!$businessValidation->isSuccess())
		{
			return $businessValidation;
		}

		$createResult = $this->mcpServerRepository->create($serverDto);

		return $createResult;
	}

	/**
	 * Get server with additional business logic
	 */
	public function getServer(int $serverId): ?McpServerDto
	{
		return $this->mcpServerRepository->getById($serverId);
	}

	/**
	 * Delete all MCP servers by MARKET_APP_ID and their related data
	 */
	public function deleteServersByAppId(int $marketAppId): Result
	{
		$result = new Result();

		// Get all servers for this app
		$servers = $this->mcpServerRepository->getByAppId($marketAppId);

		if ($servers->isEmpty())
		{
			return $result; // No servers found, nothing to delete
		}

		$serverIds = [];
		foreach ($servers as $server)
		{
			if ($server->id === null)
			{
				continue;
			}

			$serverIds[] = $server->id;
		}

		if ($serverIds === [])
		{
			return $result;
		}

		$deleteAuthResult = $this->authorizationRepository->deleteAllByServerIds($serverIds);
		if (!$deleteAuthResult->isSuccess())
		{
			$result->addErrors($deleteAuthResult->getErrors());

			return $result;
		}

		foreach ($serverIds as $serverId)
		{
			$deleteResult = $this->mcpServerRepository->delete($serverId);
			if (!$deleteResult->isSuccess())
			{
				$result->addErrors($deleteResult->getErrors());

				return $result;
			}
		}

		return $result;
	}

	public function discoverOAuth(string $serverUrl, string $discoveryType = 'protected-resource'): Result
	{
		$result = $this->validateDiscoveryUrl($serverUrl, $discoveryType);

		if (!$result->isSuccess())
		{
			return $result;
		}

		try
		{
			$discoveryUrls = $this->getDiscoveryUrls($serverUrl, $discoveryType);
			$errors = [];

			foreach ($discoveryUrls as $discoveryUrl)
			{
				$httpClient = $this->createDiscoveryHttpClient();

				$httpClient->setHeader('Accept', 'application/json');
				$httpClient->setHeader('User-Agent', 'Bitrix24-MCP-Client/1.0');

				$response = $httpClient->get($discoveryUrl);
				$status = $httpClient->getStatus();

				// Get detailed error information
				$httpErrors = $httpClient->getError();
				$errorMessage = '';
				if (is_array($httpErrors))
				{
					$errorMessage = implode('; ', array_filter($httpErrors));
				}
				elseif (is_string($httpErrors))
				{
					$errorMessage = $httpErrors;
				}

				// Check HTTP status
				if ($status === 0)
				{
					$errors[] = sprintf('Failed to connect to OAuth discovery endpoint: %s. URL: %s',
						$errorMessage ?: 'Connection failed or timeout',
						$discoveryUrl,
					);

					continue;
				}

				if ($status !== 200)
				{
					$errors[] = sprintf('OAuth discovery failed with HTTP status %d: %s. URL: %s',
						$status,
						$errorMessage ?: 'Unknown error',
						$discoveryUrl,
					);

					continue;
				}

				if (empty($response))
				{
					$errors[] = sprintf('Empty response from URL: %s', $discoveryUrl);

					continue;
				}

				try
				{
					$result->setData(Json::decode($response));

					return $result;
				}
				catch (ArgumentException $e)
				{
					$errors[] = sprintf('Invalid JSON response from URL: %s. Error: %s',
						$discoveryUrl,
						$e->getMessage(),
					);

					continue;
				}
			}

			if (empty($errors))
			{
				$result->addError(new Error('Failed to discover OAuth configuration from all attempted URLs'));
			}
			else
			{
				// All attempts failed - add all collected errors. AJAX will
				// only show last error, so we join them into one message.
				$result->addError(new Error(join(PHP_EOL, $errors)));
			}

			return $result;
		}
		catch (\Throwable $e)
		{
			Application::getInstance()->getExceptionHandler()->writeToLog($e);
			$result->addError(new Error('Failed to connect to OAuth discovery endpoint: ' . $e->getMessage()));

			return $result;
		}
	}

	protected function createDiscoveryHttpClient(): HttpClient
	{
		return new HttpClient([
			'waitResponse' => true,
			'socketTimeout' => 15,
			'streamTimeout' => 15,
			'redirect' => true,
			'redirectMax' => 3,
			'privateIp' => false,
		]);
	}

	private function validateDiscoveryUrl(string $serverUrl, string $discoveryType): Result
	{
		$result = new Result();

		if (empty($serverUrl))
		{
			$result->addError(new Error('Server URL is empty'));

			return $result;
		}

		if (!filter_var($serverUrl, FILTER_VALIDATE_URL))
		{
			$result->addError(new Error('Invalid server URL'));

			return $result;
		}

		if ($this->isLocalHost($serverUrl))
		{
			$result->addError(new Error('Local host is not allowed'));

			return $result;
		}

		// Validate discovery type
		$allowedTypes = ['protected-resource', 'authorization-server'];
		if (!in_array($discoveryType, $allowedTypes, true))
		{
			$result->addError(new Error('Invalid discovery type'));

			return $result;
		}

		return $result;
	}

	/**
	 * Generate discovery URLs according to RFC 9728 Section 3.1 with fallbacks
	 *
	 * @param string $serverUrl The resource server URL
	 * @param string $discoveryType The discovery type ('protected-resource' or 'authorization-server')
	 * @return array<string> Array of discovery URLs to try (RFC-compliant first, then fallbacks)
	 */
	private function getDiscoveryUrls(string $serverUrl, string $discoveryType): array
	{
		$parsedUrl = parse_url($serverUrl);

		if (!$parsedUrl || !isset($parsedUrl['scheme']) || !isset($parsedUrl['host']))
		{
			throw new ArgumentException('Invalid server URL');
		}

		$scheme = $parsedUrl['scheme'];
		$host = $parsedUrl['host'];
		$port = $parsedUrl['port'] ?? null;
		$path = $parsedUrl['path'] ?? '';
		$query = $parsedUrl['query'] ?? '';

		$baseUrl = $scheme . '://' . $host;
		if ($port !== null && !in_array($port, [80, 443]))
		{
			$baseUrl .= ':' . $port;
		}

		$wellKnownSuffix = $discoveryType === 'protected-resource'
			? 'oauth-protected-resource'
			: 'oauth-authorization-server';

		$discoveryUrls = [];

		// RFC 9728 Section 3.1 compliant URL
		if (!empty($path) || !empty($query))
		{
			// Remove terminating slash after host if present
			$pathAndQuery = $path;
			if (!empty($query))
			{
				$pathAndQuery .= '?' . $query;
			}

			// Remove leading slash from path for concatenation
			$pathAndQuery = ltrim($pathAndQuery, '/');

			// Build RFC-compliant URL: /.well-known/{suffix}/{path}?{query}
			$rfcCompliantUrl = $baseUrl . '/.well-known/' . $wellKnownSuffix;
			if (!empty($pathAndQuery))
			{
				$rfcCompliantUrl .= '/' . $pathAndQuery;
			}

			$discoveryUrls[] = $rfcCompliantUrl;
		}

		// Fallback 1: Well-known at domain root (common non-compliant implementation)
		$discoveryUrls[] = $baseUrl . '/.well-known/' . $wellKnownSuffix;

		// Fallback 2: Well-known with path prefix (another common pattern)
		if (!empty($path) && $path !== '/')
		{
			$pathWithoutTrailingSlash = rtrim($path, '/');
			$discoveryUrls[] = $baseUrl . $pathWithoutTrailingSlash . '/.well-known/' . $wellKnownSuffix;
		}

		// Remove duplicates while preserving order
		return array_values(array_unique($discoveryUrls));
	}

	private function isLocalHost(string $serverUrl): bool
	{
		$parsedUrl = parse_url($serverUrl);
		$host = strtolower($parsedUrl['host'] ?? '');

		return in_array($host, ['localhost', '127.0.0.1', '::1'], true)
			|| str_starts_with($host, '192.168.')
			|| str_starts_with($host, '10.')
			|| preg_match('/^172\.(1[6-9]|2[0-9]|3[0-1])\./', $host);
	}

	/**
	 * Validate business rules for server data
	 */
	private function validateBusinessRules(McpServerDto $serverDto): Result
	{
		$result = new Result();

		// Business rule: Validate basic data
		$basicValidation = $this->validateBasicData($serverDto);
		if (!$basicValidation->isSuccess())
		{
			$result->addErrors($basicValidation->getErrors());
		}

		// Business rule: Check authentication type compatibility
		$authCompatibility = $this->validateAuthCompatibility($serverDto->authType, $serverDto->serverUrl);
		if (!$authCompatibility->isSuccess())
		{
			$result->addErrors($authCompatibility->getErrors());
		}

		return $result;
	}

	/**
	 * Validate basic server data
	 */
	private function validateBasicData(McpServerDto $serverDto): Result
	{
		$result = new Result();

		// Required fields validation
		if (empty($serverDto->name))
		{
			$result->addError(new Error('Server name is required'));
		}
		elseif (strlen($serverDto->name) > 255)
		{
			$result->addError(new Error('Server name is too long (max 255 characters)'));
		}

		if (empty($serverDto->serverUrl))
		{
			$result->addError(new Error('Server URL is required'));
		}
		elseif (strlen($serverDto->serverUrl) > 500)
		{
			$result->addError(new Error('Server URL is too long (max 500 characters)'));
		}
		elseif (!$this->isValidUrl($serverDto->serverUrl))
		{
			$result->addError(new Error('Invalid server URL format'));
		}

		if (!in_array($serverDto->authType, McpAuthType::cases(), true))
		{
			$result->addError(new Error('Invalid authentication type'));
		}

		if (!in_array($serverDto->sourceType, McpSourceType::cases(), true))
		{
			$result->addError(new Error('Invalid source type'));
		}

		return $result;
	}

	/**
	 * Validate URL format
	 */
	private function isValidUrl(string $url): bool
	{
		return filter_var($url, FILTER_VALIDATE_URL) !== false;
	}

	/**
	 * Validate authentication type compatibility
	 */
	private function validateAuthCompatibility(McpAuthType $authType, string $serverUrl): Result
	{
		$result = new Result();

		if ($authType === McpAuthType::OAuth && !$this->isHttpsUrl($serverUrl))
		{
			$result->addError(new Error('OAuth authentication requires HTTPS URL'));
		}
		
		return $result;
	}

	/**
	 * Check if URL uses HTTPS
	 */
	private function isHttpsUrl(string $url): bool
	{
		return str_starts_with(strtolower($url), 'https://');
	}

}
