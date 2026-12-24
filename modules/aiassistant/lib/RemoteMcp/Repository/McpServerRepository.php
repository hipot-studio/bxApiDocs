<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\RemoteMcp\Repository;

use Bitrix\AiAssistant\RemoteMcp\Dto\McpServerDto;
use Bitrix\AiAssistant\RemoteMcp\Dto\McpServerCollection;
use Bitrix\AiAssistant\RemoteMcp\Model\McpServerTable;
use Bitrix\AiAssistant\RemoteMcp\Service\McpServerActivityPresetCache;
use Bitrix\Main\ORM\Data\AddResult;
use Bitrix\Main\Result;
use Bitrix\Main\Type\DateTime;

/**
 * Repository for MCP server data access
 */
class McpServerRepository
{
	private McpServerActivityPresetCache $presetCache;

	public function __construct(?McpServerActivityPresetCache $presetCache = null)
	{
		$this->presetCache = $presetCache ?? new McpServerActivityPresetCache();
	}

	/**
	 * Get MCP server by ID
	 */
	public function getById(int $id): ?McpServerDto
	{
		return $this->fetchServerById($id);
	}

	/**
	 * Create new MCP server
	 */
	public function create(McpServerDto $serverDto): AddResult
	{
		$result = McpServerTable::add([
			'NAME' => $serverDto->name,
			'DESCRIPTION' => $serverDto->description,
			'SERVER_URL' => $serverDto->serverUrl,
			'TRANSPORT_TYPE' => $serverDto->transportType->value,
			'AUTH_TYPE' => $serverDto->authType->value,
			'CAPABILITIES' => $serverDto->capabilities->toArray(),
			'IS_ACTIVE' => $serverDto->isActive,
			'INTERNAL_CODE' => $serverDto->internalCode,
			'SOURCE_TYPE' => $serverDto->sourceType->value,
			'PROVIDER' => $serverDto->provider,
			'ICON_URL' => $serverDto->iconUrl,
			'MARKET_APP_ID' => $serverDto->marketAppId,
			'CREATED_BY' => $serverDto->createdBy,
			'CREATED_AT' => new DateTime(),
			'UPDATED_AT' => new DateTime(),
		]);

		if ($result->isSuccess())
		{
			$this->presetCache->clean();
		}

		return $result;
	}

	/**
	 * Delete MCP server (soft delete by deactivating)
	 */
	public function delete(int $id): Result
	{
		$result = McpServerTable::delete($id);
		if ($result->isSuccess())
		{
			$this->presetCache->clean();
		}

		return $result;
	}

	/**
	 * Activate MCP server
	 */
	public function activate(int $id): Result
	{
		$result = McpServerTable::update($id, [
			'IS_ACTIVE' => true,
		]);
		if ($result->isSuccess())
		{
			$this->presetCache->clean();
		}

		return $result;
	}

	/**
	 * Deactivate MCP server
	 */
	public function deactivate(int $id): Result
	{
		$result = McpServerTable::update($id, [
			'IS_ACTIVE' => false,
		]);
		if ($result->isSuccess())
		{
			$this->presetCache->clean();
		}

		return $result;
	}

	/**
	 * Get MCP servers by MARKET_APP_ID
	 */
	public function getByAppId(int $marketAppId): McpServerCollection
	{
		$result = McpServerTable::getList([
			'filter' => [
				'=MARKET_APP_ID' => $marketAppId,
			],
		]);

		$servers = [];
		while ($row = $result->fetch())
		{
			$servers[] = $this->mapDbRowToDto($row);
		}

		return McpServerCollection::createFromDtos($servers);
	}

	/**
	 * Fetch server by ID from database
	 */
	private function fetchServerById(int $id): ?McpServerDto
	{
		$result = McpServerTable::getById($id);
		
		if ($server = $result->fetch())
		{
			return $this->mapDbRowToDto($server);
		}

		return null;
	}

	private function mapDbRowToDto(array $row): McpServerDto
	{
		return McpServerDto::createFromArray([
			'id' => isset($row['ID']) ? (int)$row['ID'] : null,
			'name' => $row['NAME'] ?? '',
			'description' => $row['DESCRIPTION'] ?? null,
			'serverUrl' => $row['SERVER_URL'] ?? '',
			'transportType' => $row['TRANSPORT_TYPE'] ?? '',
			'authType' => $row['AUTH_TYPE'] ?? '',
			'capabilities' => $row['CAPABILITIES'] ?? null,
			'isActive' => $row['IS_ACTIVE'] ?? null,
			'internalCode' => $row['INTERNAL_CODE'] ?? null,
			'sourceType' => $row['SOURCE_TYPE'] ?? '',
			'provider' => $row['PROVIDER'] ?? null,
			'iconUrl' => $row['ICON_URL'] ?? null,
			'marketAppId' => isset($row['MARKET_APP_ID']) ? (int)$row['MARKET_APP_ID'] : null,
			'createdBy' => isset($row['CREATED_BY']) ? (int)$row['CREATED_BY'] : null,
			'createdAt' => isset($row['CREATED_AT']) ? new DateTime($row['CREATED_AT']) : null,
			'updatedAt' => isset($row['UPDATED_AT']) ? new DateTime($row['UPDATED_AT']) : null,
		]);
	}
}
