<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\RemoteMcp\Repository\Mapper;

use Bitrix\AiAssistant\RemoteMcp\Dto\McpServerDto;
use Bitrix\AiAssistant\RemoteMcp\Dto\McpServerWithAuthDto;
use Bitrix\AiAssistant\RemoteMcp\Dto\McpToolCollection;
use Bitrix\AiAssistant\RemoteMcp\Dto\McpUserAuthDto;
use Bitrix\AiAssistant\RemoteMcp\Enum\McpAuthType;
use Bitrix\AiAssistant\RemoteMcp\Enum\McpSourceType;
use Bitrix\AiAssistant\RemoteMcp\Enum\McpTransportType;
use Bitrix\AiAssistant\RemoteMcp\Enum\SharingOptionType;
use Bitrix\Main\Type\DateTime;
use Bitrix\Main\Web\Json;

/**
 * Mapper for converting database results to DTOs in McpUserRepository
 */
class McpUserGridRepositoryMapper
{
	/**
	 * Map database row to McpServerWithAuthDto
	 * 
	 * @param array $row Raw database row with prefixed fields
	 * @return McpServerWithAuthDto
	 */
	public function mapRowToDto(array $row): McpServerWithAuthDto
	{
		$server = $this->mapServerData($row);
		$auth = $this->mapAuthData($row);
		
		return new McpServerWithAuthDto(
			server: $server,
			isAuthorized: $auth !== null,
			authorization: $auth,
		);
	}

	/**
	 * Map server data from row
	 * 
	 * @param array $row
	 * @return McpServerDto
	 */
	private function mapServerData(array $row): McpServerDto
	{
		$capabilities = null;
		if (!empty($row['server_capabilities']))
		{
			$capabilitiesData = is_string($row['server_capabilities'])
				? Json::decode($row['server_capabilities'])
				: $row['server_capabilities']
			;
			
			if (is_array($capabilitiesData))
			{
				$capabilities = McpToolCollection::createFromArray($capabilitiesData);
			}
		}

		return new McpServerDto(
			id: $row['server_id'] ? (int)$row['server_id'] : null,
			name: $row['server_name'],
			description: $row['server_description'] ?? null,
			serverUrl: $row['mcp_url'],
			transportType: McpTransportType::from($row['server_transport_type']),
			authType: McpAuthType::from((string)$row['server_auth_type']),
			capabilities: $capabilities,
			internalCode: $row['server_internal_code'] ?? null,
			isActive: $this->normalizeBoolean($row['server_is_active'] ?? null, true),
			sourceType: McpSourceType::from((string)$row['server_source_type']),
			provider: $row['server_provider'] ?? null,
			iconUrl: $row['server_icon_url'] ?? null,
			marketAppId: null,
			createdBy: $row['server_created_by'] ? (int)$row['server_created_by'] : null,
			createdAt: $this->parseDateTime($row['server_created_at']),
			updatedAt: $this->parseDateTime($row['server_updated_at'])
		);
	}

	/**
	 * Map auth data from row (returns null if no auth exists)
	 *
	 * @param array $row
	 * @return McpUserAuthDto|null
	 */
	private function mapAuthData(array $row): ?McpUserAuthDto
	{
		if (empty($row['user_auth_id']))
		{
			return null;
		}

		$sharingOption = isset($row['user_auth_sharing_option'])
			? SharingOptionType::from($row['user_auth_sharing_option'])
			: SharingOptionType::Self
		;

		return new McpUserAuthDto(
			id: (int)$row['user_auth_id'],
			userId: (int)$row['user_auth_user_id'],
			mcpServerId: (int)$row['user_auth_server_id'],
			name: $row['user_auth_name'],
			authType: McpAuthType::from((string)$row['user_auth_type']),
			authData: null,
			expiresAt: $this->parseDateTime($row['user_auth_expires_at']),
			isActive: $this->normalizeBoolean($row['user_auth_is_active'] ?? null, true),
			createdAt: $this->parseDateTime($row['user_auth_created_at']) ?? new DateTime(),
			updatedAt: $this->parseDateTime($row['user_auth_updated_at']) ?? new DateTime(),
			sharingOption: $sharingOption,
			selectedUsers: null,
		);
	}

	/**
	 * Parse DateTime from various formats
	 * 
	 * @param mixed $value
	 * @return DateTime|null
	 */
	private function parseDateTime($value): ?DateTime
	{
		if ($value === null)
		{
			return null;
		}

		if ($value instanceof DateTime)
		{
			return $value;
		}

		if (is_string($value))
		{
			$timestamp = strtotime($value);
			if ($timestamp === false)
			{
				return null;
			}

			return DateTime::createFromTimestamp($timestamp);
		}

		return null;
	}

	private function normalizeBoolean(mixed $value, bool $default): bool
	{
		if ($value === null)
		{
			return $default;
		}

		if (is_string($value))
		{
			return match (strtolower(trim($value)))
			{
				'1', 'true', 'yes', 'on', 'y' => true,
				'0', 'false', 'no', 'off', 'n' => false,
				default => (bool)$value,
			};
		}

		return (bool)$value;
	}
}
