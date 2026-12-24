<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\RemoteMcp\Repository;

use Bitrix\AiAssistant\RemoteMcp\Dto\McpAuthSharingDto;
use Bitrix\AiAssistant\RemoteMcp\Dto\McpAuthSharingCollection;
use Bitrix\AiAssistant\RemoteMcp\Enum\SharingEntityType;
use Bitrix\AiAssistant\RemoteMcp\Model\McpAuthSharingTable;
use Bitrix\Main\Application;
use Bitrix\Main\ORM\Query\Filter\ConditionTree;
use Bitrix\Main\ORM\Query\Query;
use Bitrix\Main\Error;
use Bitrix\Main\Result;
use Bitrix\Main\Type\DateTime;

/**
 * Repository for MCP authorization sharing data access
 */
class SharingRepository
{
	/**
	 * Recipients already loaded in this request; every write below drops the affected keys.
	 *
	 * @var array<int, McpAuthSharingCollection>
	 */
	private array $recipientsCache = [];

	/**
	 * Create sharing records for multiple recipients
	 * 
	 * Deletes all existing sharing records for the authorization and creates new ones
	 * This ensures clean state and avoids dealing with duplicates
	 * 
	 * @param int $ownerUserAuthId Owner authorization ID
	 * @param array $recipients Array of recipients with structure: [['entityType' => string, 'entityId' => ?int], ...]
	 * @return Result
	 */
	public function createForRecipients(int $ownerUserAuthId, array $recipients): Result
	{
		$result = new Result();
		$connection = Application::getConnection();
		
		try
		{
			$connection->startTransaction();
			
			// Step 1: Delete all existing sharing records for this authorization
			$deleteResult = $this->deleteAllForOwnerAuth($ownerUserAuthId);
			if (!$deleteResult->isSuccess()) {
				$connection->rollbackTransaction();
				$result->addErrors($deleteResult->getErrors());
				return $result;
			}
			
			// Step 2: Create new sharing records
			$now = new DateTime();
			$createdCount = 0;
			
			foreach ($recipients as $recipient)
			{
				$entityType = $recipient['entityType'] ?? null;
				$entityId = $recipient['entityId'] ?? null;

				if (!in_array($entityType, SharingEntityType::getAll(), true))
				{
					$result->addError(new Error("Invalid entity type: {$entityType}"));
					$connection->rollbackTransaction();

					return $result;
				}

				if ($entityType === SharingEntityType::AllUsers->value && $entityId !== null)
				{
					$entityId = null;
				}
				
				$addResult = McpAuthSharingTable::add([
					'OWNER_USER_AUTH_ID' => $ownerUserAuthId,
					'ENTITY_TYPE' => $entityType,
					'ENTITY_ID' => $entityId,
					'CREATED_AT' => $now,
					'UPDATED_AT' => $now,
				]);
				
				if (!$addResult->isSuccess())
				{
					$connection->rollbackTransaction();
					$result->addErrors($addResult->getErrors());

					return $result;
				}
				
				$createdCount++;
			}
			
			$connection->commitTransaction();
			
			$result->setData(['created_count' => $createdCount]);
			
		}
		catch (\Throwable $e)
		{
			$connection->rollbackTransaction();
			Application::getInstance()->getExceptionHandler()->writeToLog($e);
			$result->addError(new Error($e->getMessage()));
		}
		
		return $result;
	}

	/**
	 * Existence check of a grant shared to all users or to the user directly.
	 * A single indexed SELECT ... LIMIT 1 without hydrating the recipients collection;
	 * department grants are checked separately by hasDepartmentSharing() so callers
	 * can resolve the user's departments lazily.
	 *
	 * @param int $ownerUserAuthId Owner authorization ID
	 * @param int $userId Recipient user ID
	 */
	public function hasDirectOrAllUsersSharing(int $ownerUserAuthId, int $userId): bool
	{
		$recipientFilter = Query::filter()
			->logic('or')
			->where('ENTITY_TYPE', SharingEntityType::AllUsers->value)
			->where(
				Query::filter()
					->where('ENTITY_TYPE', SharingEntityType::User->value)
					->where('ENTITY_ID', $userId)
			)
		;

		return $this->hasSharingRow($ownerUserAuthId, $recipientFilter);
	}

	/**
	 * Existence check of a grant shared to one of the given departments.
	 *
	 * @param int $ownerUserAuthId Owner authorization ID
	 * @param int[] $departmentIds Department IDs of the recipient user
	 */
	public function hasDepartmentSharing(int $ownerUserAuthId, array $departmentIds): bool
	{
		if (empty($departmentIds))
		{
			return false;
		}

		$recipientFilter = Query::filter()
			->where('ENTITY_TYPE', SharingEntityType::Department->value)
			->whereIn('ENTITY_ID', $departmentIds)
		;

		return $this->hasSharingRow($ownerUserAuthId, $recipientFilter);
	}

	private function hasSharingRow(int $ownerUserAuthId, ConditionTree $recipientFilter): bool
	{
		$row = McpAuthSharingTable::query()
			->setSelect(['ID'])
			->where('OWNER_USER_AUTH_ID', $ownerUserAuthId)
			->where($recipientFilter)
			->setLimit(1)
			->fetch()
		;

		return $row !== false;
	}

	/**
	 * Get all recipients for owner authorization
	 * 
	 * @param int $ownerUserAuthId Owner authorization ID
	 * @return McpAuthSharingCollection
	 */
	public function getRecipientsByOwnerAuth(int $ownerUserAuthId): McpAuthSharingCollection
	{
		return $this->getRecipientsByOwnerAuthIds([$ownerUserAuthId])[$ownerUserAuthId]
			?? new McpAuthSharingCollection()
		;
	}

	/**
	 * Get all recipients for owner authorizations
	 *
	 * @param list<int> $ownerUserAuthIds
	 * @return array<int, McpAuthSharingCollection>
	 */
	public function getRecipientsByOwnerAuthIds(array $ownerUserAuthIds): array
	{
		$ownerUserAuthIds = $this->normalizeOwnerAuthIds($ownerUserAuthIds);
		if ($ownerUserAuthIds === [])
		{
			return [];
		}

		$ownerAuthIdsToLoad = array_values(
			array_diff($ownerUserAuthIds, array_keys($this->recipientsCache)),
		);
		if ($ownerAuthIdsToLoad !== [])
		{
			$this->loadRecipientsIntoCache($ownerAuthIdsToLoad);
		}

		$collectionsByOwnerAuthId = [];
		foreach ($ownerUserAuthIds as $ownerAuthId)
		{
			$collectionsByOwnerAuthId[$ownerAuthId] = $this->recipientsCache[$ownerAuthId];
		}

		return $collectionsByOwnerAuthId;
	}

	/**
	 * @param list<int> $ownerUserAuthIds
	 */
	private function loadRecipientsIntoCache(array $ownerUserAuthIds): void
	{
		$sharingsByOwnerAuthId = array_fill_keys($ownerUserAuthIds, []);
		$result = McpAuthSharingTable::query()
			->setSelect(['ID', 'OWNER_USER_AUTH_ID', 'ENTITY_TYPE', 'ENTITY_ID', 'CREATED_AT', 'UPDATED_AT'])
			->whereIn('OWNER_USER_AUTH_ID', $ownerUserAuthIds)
			->setOrder(['ID' => 'ASC'])
			->exec()
		;

		while ($row = $result->fetch())
		{
			$ownerAuthId = (int)$row['OWNER_USER_AUTH_ID'];
			$sharingsByOwnerAuthId[$ownerAuthId][] = $this->mapDbRowToDto($row);
		}

		foreach ($ownerUserAuthIds as $ownerAuthId)
		{
			$this->recipientsCache[$ownerAuthId] = McpAuthSharingCollection::createFromDtos(
				$sharingsByOwnerAuthId[$ownerAuthId],
			);
		}
	}

	/**
	 * Delete all sharing records for owner authorization
	 * 
	 * @param int $ownerUserAuthId Owner authorization ID
	 * @return Result
	 */
	public function deleteAllForOwnerAuth(int $ownerUserAuthId): Result
	{
		return $this->deleteAllForOwnerAuthIds([$ownerUserAuthId]);
	}

	/**
	 * Delete all sharing records for multiple owner authorizations.
	 *
	 * @param list<int> $ownerUserAuthIds
	 * @return Result
	 */
	public function deleteAllForOwnerAuthIds(array $ownerUserAuthIds): Result
	{
		$result = new Result();
		$ownerUserAuthIds = $this->normalizeOwnerAuthIds($ownerUserAuthIds);
		if ($ownerUserAuthIds === [])
		{
			$result->setData(['deleted_count' => 0]);

			return $result;
		}

		try
		{
			$sharingCount = (int)McpAuthSharingTable::query()
				->whereIn('OWNER_USER_AUTH_ID', $ownerUserAuthIds)
				->queryCountTotal()
			;

			McpAuthSharingTable::deleteByFilter([
				'=OWNER_USER_AUTH_ID' => $ownerUserAuthIds,
			]);
			$this->recipientsCache = array_diff_key(
				$this->recipientsCache,
				array_flip($ownerUserAuthIds),
			);
		}
		catch (\Throwable $e)
		{
			$result->addError(new Error($e->getMessage()));

			return $result;
		}

		$result->setData(['deleted_count' => $sharingCount]);

		return $result;
	}

	/**
	 * Map database row to DTO
	 * 
	 * @param array $row Database row
	 * @return McpAuthSharingDto
	 */
	private function mapDbRowToDto(array $row): McpAuthSharingDto
	{
		return McpAuthSharingDto::createFromArray([
			'id' => (int)$row['ID'],
			'ownerUserAuthId' => (int)$row['OWNER_USER_AUTH_ID'],
			'entityType' => $row['ENTITY_TYPE'],
			'entityId' => isset($row['ENTITY_ID']) ? (int)$row['ENTITY_ID'] : null,
			'createdAt' => $row['CREATED_AT'] instanceof DateTime ? $row['CREATED_AT'] : new DateTime($row['CREATED_AT']),
			'updatedAt' => $row['UPDATED_AT'] instanceof DateTime ? $row['UPDATED_AT'] : new DateTime($row['UPDATED_AT']),
		]);
	}

	/**
	 * @param list<int> $ownerUserAuthIds
	 * @return list<int>
	 */
	private function normalizeOwnerAuthIds(array $ownerUserAuthIds): array
	{
		$normalizedOwnerAuthIds = [];
		foreach ($ownerUserAuthIds as $ownerUserAuthId)
		{
			$ownerUserAuthId = (int)$ownerUserAuthId;
			if ($ownerUserAuthId <= 0 || isset($normalizedOwnerAuthIds[$ownerUserAuthId]))
			{
				continue;
			}

			$normalizedOwnerAuthIds[$ownerUserAuthId] = $ownerUserAuthId;
		}

		return array_values($normalizedOwnerAuthIds);
	}
}
