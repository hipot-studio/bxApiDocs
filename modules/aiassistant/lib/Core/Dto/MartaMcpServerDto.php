<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\Core\Dto;

use Bitrix\AiAssistant\Core\Enum\McpServerType;
use Bitrix\Main\Type\Contract\Arrayable;

/**
 * DTO for MCP server definition
 */
class MartaMcpServerDto implements Arrayable
{
	public function __construct(
		public readonly string $uri,
		public readonly McpServerType $type = McpServerType::External,
		public readonly ?array $auth = null,
		public readonly ?string $name = null,
		public readonly string $transport = 'http',
	)
	{
	}

	public function toArray(): array
	{
		$result = [
			'uri' => $this->uri,
			'type' => $this->type->value,
			'transport' => $this->transport,
		];

		if ($this->name !== null)
		{
			$result['name'] = $this->name;
		}

		if ($this->auth !== null)
		{
			$result['auth'] = $this->auth;
		}

		return $result;
	}

	public static function createWithBearerToken(
		string $uri,
		string $token,
		McpServerType $type = McpServerType::External,
		?string $name = null,
		string $transport = 'http',
	): ?self
	{
		if (empty($token))
		{
			return null;
		}

		if (empty($uri))
		{
			return null;
		}

		return new self(
			uri: $uri,
			type: $type,
			auth: [
				'type' => 'oauth',
				'headerName' => 'Authorization',
				'token' => "Bearer $token",
			],
			name: $name,
			transport: $transport,
		);
	}

	/**
	 * Create MCP server with API Key authentication
	 *
	 * @param string $uri Server URI
	 * @param string $apiKey API key value
	 * @param string $headerName Header name for API key (default: 'X-API-Key')
	 * @param McpServerType $type Server type (default: External)
	 * @param string|null $name Server name
	 * @param string $transport Transport type (default: 'http')
	 * @return self|null Returns null if apiKey is empty
	 */
	public static function createWithApiKey(
		string $uri,
		string $apiKey,
		string $headerName,
		McpServerType $type = McpServerType::External,
		?string $name = null,
		string $transport = 'http',
	): ?self
	{
		if (empty($apiKey))
		{
			return null;
		}

		if (empty($uri))
		{
			return null;
		}

		return new self(
			uri: $uri,
			type: $type,
			auth: [
				'type' => 'apiKey',
				'key' => $apiKey,
				'headerName' => $headerName,
			],
			name: $name,
			transport: $transport,
		);
	}

	/**
	 * Create MCP server with Basic 1c authentication (login & password)
	 *
	 * @param string $uri Server URI
	 * @param array $customHeaders Custom headers for auth
	 * @param McpServerType $type Server type (default: External)
	 * @param string|null $name Server name
	 * @param string $transport Transport type (default: 'http')
	 * @return self|null Returns null if login or password is empty
	 */
	public static function createWithCustomAuthHeaders(
		string $uri,
		array $customHeaders,
		McpServerType $type = McpServerType::External,
		?string $name = null,
		string $transport = 'http',
	): ?self
	{
		if (!count($customHeaders))
		{
			return null;
		}

		return new self(
			uri: $uri,
			type: $type,
			auth: [
				'type' => 'customAuthHeaders',
				'custom_headers' => $customHeaders,
			],
			name: $name,
			transport: $transport,
		);
	}

	/**
	 * Create MCP server without authentication
	 *
	 * @param string $uri Server URI
	 * @param McpServerType $type Server type (default: External)
	 * @param string|null $name Server name
	 * @param string $transport Transport type (default: 'http')
	 * @return self
	 */
	public static function createWithoutAuth(
		string $uri,
		McpServerType $type = McpServerType::External,
		?string $name = null,
		string $transport = 'http',
	): ?self
	{
		if (empty($uri))
		{
			return null;
		}

		return new self(
			uri: $uri,
			type: $type,
			auth: [
				'type' => 'none',
			],
			name: $name,
			transport: $transport,
		);
	}

	public static function createRagnarok(
		string $uri,
		string $authToken = '',
		?string $name = null,
		string $transport = 'http',
	): ?self
	{
		if (empty($uri))
		{
			return null;
		}

		$auth = [
			'type' => 'none',
		];

		if (!empty($authToken))
		{
			$auth = [
				'type' => 'oauth',
				'headerName' => 'Authorization',
				'token' => $authToken,
			];
		}

		return new self(
			uri: $uri,
			type: McpServerType::Ragnarok,
			auth: $auth,
			name: $name,
			transport: $transport,
		);
	}
}
