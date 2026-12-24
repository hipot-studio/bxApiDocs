<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\RemoteMcp\Repository;

use Bitrix\AiAssistant\RemoteMcp\Dto\McpUserAuthDto;
use Bitrix\AiAssistant\RemoteMcp\Model\McpServerTable;
use Bitrix\AiAssistant\RemoteMcp\Model\McpUserAuthTable;
use Bitrix\Main\Application;
use Bitrix\Main\Error;
use Bitrix\Main\ORM\Data\AddResult;
use Bitrix\Main\ORM\Fields\Relations\Reference;
use Bitrix\Main\ORM\Query\Join;
use Bitrix\Main\Result;
use Bitrix\Main\Type\DateTime;
use Bitrix\Main\Web\Json;

/**
 * Repository for MCP user authorization data access
 */
class AuthorizationRepository
{
	public function __construct(private readonly SharingRepository $mcpAuthSharingRepository)
	{
	}

	/**
	 * Get user authorization by ID
	 */
	public function getById(int $id): ?McpUserAuthDto
	{
		$result = McpUserAuthTable::getById($id);
		
		if ($auth = $result->fetch())
		{
			return $this->mapDbRowToDto($auth);
		}

		return null;
	}

	/**
	 * Get user authorizations by IDs.
	 *
	 * @param list<int> $ids
	 * @return array<int, McpUserAuthDto>
	 */
	public function getByIds(array $ids): array
	{
		if ($ids === [])
		{
			return [];
		}

		$ids = array_values(array_unique($ids, SORT_NUMERIC));
		$auths = [];
		$result = McpUserAuthTable::query()
			->setSelect(['*'])
			->whereIn('ID', $ids)
			->exec()
		;

		while ($row = $result->fetch())
		{
			$auths[(int)$row['ID']] = $this->mapDbRowToDto($row);
		}

		return $auths;
	}

	/**
	 * Narrow projection for name-only consumers (e.g. analytics): a single indexed
	 * query returning the authorization owner and the joined server name, without
	 * hydrating the full DTO — in particular without decrypting AUTH_DATA.
	 *
	 * @return array{ownerId: int, serverName: string}|null
	 */
	public function getOwnerAndServerNameById(int $id): ?array
	{
		$row = McpUserAuthTable::query()
			->setSelect(['USER_ID', 'SERVER_NAME' => 'SERVER.NAME'])
			->registerRuntimeField(
				new Reference(
					'SERVER',
					McpServerTable::class,
					Join::on('this.MCP_SERVER_ID', 'ref.ID'),
					['join_type' => Join::TYPE_INNER]
				)
			)
			->where('ID', $id)
			->fetch()
		;

		if ($row === false)
		{
			return null;
		}

		return [
			'ownerId' => (int)$row['USER_ID'],
			'serverName' => (string)$row['SERVER_NAME'],
		];
	}

	/**
	 * Create new user authorization
	 */
	public function create(McpUserAuthDto $authDto): AddResult
	{
		return McpUserAuthTable::add([
			'USER_ID' => $authDto->userId,
			'MCP_SERVER_ID' => $authDto->mcpServerId,
			'NAME' => $authDto->name,
			'AUTH_TYPE' => $authDto->authType->value,
			'AUTH_DATA' => Json::encode($authDto->authData),
			'EXPIRES_AT' => $authDto->expiresAt,
			'IS_ACTIVE' => $authDto->isActive,
			'CREATED_AT' => new DateTime(),
			'UPDATED_AT' => new DateTime(),
			'SHARING_OPTION' => $authDto->sharingOption?->value,
		]);
	}

	/**
	 * Update user authorization
	 */
	public function update(int $id, McpUserAuthDto $authDto): Result
	{
		return McpUserAuthTable::update($id, [
			'NAME' => $authDto->name,
			'AUTH_TYPE' => $authDto->authType->value,
			'AUTH_DATA' => Json::encode($authDto->authData),
			'EXPIRES_AT' => $authDto->expiresAt,
			'IS_ACTIVE' => $authDto->isActive,
			'SHARING_OPTION' => $authDto->sharingOption?->value,
		]);
	}

	/**
	 * Deactivate user authorization
	 */
	public function deactivate(int $id): Result
	{
		return McpUserAuthTable::update($id, [
			'IS_ACTIVE' => false,
		]);
	}

	/**
	 * Delete user authorization with cascade deletion of sharing records
	 * 
	 * Implements cascade delete on application level (Bitrix24 doesn't use FK constraints)
	 * Uses transaction to ensure data integrity
	 */
	public function delete(int $id): Result
	{
		$result = new Result();
		$connection = Application::getConnection();

		$auth = $this->getById($id);
		if (!$auth)
		{
			$result->addError(new Error('Authorization not found'));

			return $result;
		}

		// Start transaction
		$connection->startTransaction();

		try
		{
			// Step 1: Delete all sharing records for this authorization
			// Get sharing repository from ServiceLocator
			$sharingDeleteResult = $this->mcpAuthSharingRepository->deleteAllForOwnerAuth($id);

			if (!$sharingDeleteResult->isSuccess())
			{
				$connection->rollbackTransaction();
				$result->addErrors($sharingDeleteResult->getErrors());

				return $result;
			}


			// Step 2: Delete the authorization itself
			$deleteResult = McpUserAuthTable::delete($id);

			if ($deleteResult->isSuccess())
			{
				$connection->commitTransaction();
			}
			else
			{
				$connection->rollbackTransaction();
				$result->addErrors($deleteResult->getErrors());
			}
		}
		catch (\Throwable $e)
		{
			$connection->rollbackTransaction();
			Application::getInstance()->getExceptionHandler()->writeToLog($e);

			throw $e;
		}

		return $result;
	}

	public function getUserAuthIdsByServerId(int $mcpServerId): array
	{
		return $this->getUserAuthIdsByServerIds([$mcpServerId]);
	}

	/**
	 * Get user authorization IDs for multiple MCP servers in one query.
	 *
	 * @param list<int> $mcpServerIds
	 * @return list<int>
	 */
	public function getUserAuthIdsByServerIds(array $mcpServerIds): array
	{
		$mcpServerIds = $this->normalizeServerIds($mcpServerIds);
		if ($mcpServerIds === [])
		{
			return [];
		}

		$result = McpUserAuthTable::query()
			->setSelect(['ID'])
			->whereIn('MCP_SERVER_ID', $mcpServerIds)
			->exec()
		;

		$userAuthIds = [];
		while ($row = $result->fetch())
		{
			$userAuthIds[] = (int)$row['ID'];
		}

		return $userAuthIds;
	}

	public function deleteAllByServerId(int $mcpServerId): Result
	{
		return $this->deleteAllByServerIds([$mcpServerId]);
	}

	/**
	 * Delete all user authorizations for multiple MCP servers in one transaction.
	 *
	 * @param list<int> $mcpServerIds
	 */
	public function deleteAllByServerIds(array $mcpServerIds): Result
	{
		$result = new Result();
		$userAuthIds = $this->getUserAuthIdsByServerIds($mcpServerIds);
		if ($userAuthIds === [])
		{
			return $result;
		}

		$connection = Application::getConnection();
		$connection->startTransaction();

		try
		{
			$sharingDeleteResult = $this->mcpAuthSharingRepository->deleteAllForOwnerAuthIds($userAuthIds);
			if (!$sharingDeleteResult->isSuccess())
			{
				$connection->rollbackTransaction();
				$result->addErrors($sharingDeleteResult->getErrors());

				return $result;
			}

			McpUserAuthTable::deleteByFilter([
				'=ID' => $userAuthIds,
			]);
			$connection->commitTransaction();
		}
		catch (\Throwable $e)
		{
			$connection->rollbackTransaction();
			Application::getInstance()->getExceptionHandler()->writeToLog($e);

			throw $e;
		}

		return $result;
	}

	/**
	 * @param list<int> $mcpServerIds
	 * @return list<int>
	 */
	private function normalizeServerIds(array $mcpServerIds): array
	{
		$normalizedServerIds = [];
		foreach ($mcpServerIds as $mcpServerId)
		{
			$mcpServerId = (int)$mcpServerId;
			if ($mcpServerId <= 0 || isset($normalizedServerIds[$mcpServerId]))
			{
				continue;
			}

			$normalizedServerIds[$mcpServerId] = $mcpServerId;
		}

		return array_values($normalizedServerIds);
	}

	private function mapDbRowToDto(array $row): McpUserAuthDto
	{
		return McpUserAuthDto::createFromArray([
			'id' => (int)$row['ID'],
			'userId' => (int)$row['USER_ID'],
			'mcpServerId' => (int)$row['MCP_SERVER_ID'],
			'name' => $row['NAME'],
			'authType' => $row['AUTH_TYPE'],
			'authData' => Json::decode($row['AUTH_DATA']),
			'expiresAt' => $row['EXPIRES_AT'] instanceof DateTime ? $row['EXPIRES_AT'] : ($row['EXPIRES_AT'] ? new DateTime($row['EXPIRES_AT']) : null),
			'isActive' => (bool)$row['IS_ACTIVE'],
			'createdAt' => $row['CREATED_AT'] instanceof DateTime ? $row['CREATED_AT'] : new DateTime($row['CREATED_AT']),
			'updatedAt' => $row['UPDATED_AT'] instanceof DateTime ? $row['UPDATED_AT'] : new DateTime($row['UPDATED_AT']),
			'sharingOption' => !empty($row['SHARING_OPTION']) ? $row['SHARING_OPTION'] : null,
			'selectedUsers' => null, // selectedUsers are stored in McpAuthSharingTable and loaded separately when needed
		]);
	}
}
