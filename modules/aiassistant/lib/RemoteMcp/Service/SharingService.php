<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\RemoteMcp\Service;

use Bitrix\AiAssistant\Facade\TracedLogger;
use Bitrix\AiAssistant\RemoteMcp\Dto\McpAuthSharingCollection;
use Bitrix\AiAssistant\RemoteMcp\Dto\McpAuthSharingDto;
use Bitrix\AiAssistant\RemoteMcp\Enum\SharingEntityType;
use Bitrix\AiAssistant\RemoteMcp\Repository\SharingRepository;
use Bitrix\Main\Error;
use Bitrix\Main\Result;

/**
 * Business logic service for MCP authorization sharing
 * 
 * Handles validation, permission checks, and orchestrates sharing operations
 * between MCP authorizations and recipients (users, departments, all-users)
 */
class SharingService
{
	public function __construct(
		private readonly SharingRepository $sharingRepository,
		private readonly TracedLogger $logger,
		private readonly DepartmentService $departmentService,
	)
	{
	}

	/**
	 * Create sharing with validation and business rules
	 * 
	 * @param int $ownerUserAuthId Owner authorization ID
	 * @param int $ownerUserId Owner user ID
	 * @param array $recipients Array of recipients with structure: [['id' => mixed, 'entityId' => string], ...]
	 * @return Result
	 */
	public function createSharing(int $ownerUserAuthId, int $ownerUserId, array $recipients): Result
	{
		$result = new Result();

		try
		{
			$validationResult = $this->validateRecipients($recipients);
			if (!$validationResult->isSuccess())
			{
				return $validationResult;
			}

			// Transform frontend recipients format to backend format
			$transformedRecipients = $this->transformRecipients($ownerUserAuthId, $recipients);
			$createResult = $this->sharingRepository->createForRecipients($ownerUserAuthId, $transformedRecipients);

			if (!$createResult->isSuccess())
			{
				$this->logger->error('Failed to create sharing', [
					'ownerUserAuthId' => $ownerUserAuthId,
					'ownerUserId' => $ownerUserId,
					'errors' => array_map(fn($e) => $e->getMessage(), $createResult->getErrors()),
				]);

				return $createResult;
			}

			return $createResult;

		}
		catch (\Exception $e)
		{
			$this->logger->error('Exception in createSharing', [
				'ownerUserAuthId' => $ownerUserAuthId,
				'ownerUserId' => $ownerUserId,
				'error' => $e->getMessage(),
				'trace' => $e->getTraceAsString(),
			]);

			$result->addError(new Error('Internal error: ' . $e->getMessage()));

			return $result;
		}
	}

	/**
	 * Revoke all sharing for authorization
	 * 
	 * Used when user switches authorization from "shared" to "self-only" mode
	 * 
	 * @param int $ownerUserAuthId Owner authorization ID
	 * @return Result
	 */
	public function revokeAllSharing(int $ownerUserAuthId): Result
	{
		try
		{
			return $this->sharingRepository->deleteAllForOwnerAuth($ownerUserAuthId);
		}
		catch (\Exception $e)
		{
			$this->logger->error('Exception in revokeAllSharing', [
				'ownerUserAuthId' => $ownerUserAuthId,
				'error' => $e->getMessage(),
			]);

			$result = new Result();
			$result->addError(new Error('Internal error: ' . $e->getMessage()));

			return $result;
		}
	}

	/**
	 * Get sharing recipients for authorization
	 * 
	 * @param int $ownerUserAuthId Owner authorization ID
	 * @return McpAuthSharingCollection
	 */
	public function getSharingRecipients(int $ownerUserAuthId): McpAuthSharingCollection
	{
		return $this->getSharingRecipientsByOwnerAuthIds([$ownerUserAuthId])[$ownerUserAuthId]
			?? new McpAuthSharingCollection()
		;
	}

	/**
	 * Get sharing recipients for authorizations
	 *
	 * @param list<int> $ownerUserAuthIds
	 * @return array<int, McpAuthSharingCollection>
	 */
	public function getSharingRecipientsByOwnerAuthIds(array $ownerUserAuthIds): array
	{
		if ($ownerUserAuthIds === [])
		{
			return [];
		}

		$recipientsByOwnerAuthId = $this->sharingRepository->getRecipientsByOwnerAuthIds($ownerUserAuthIds);
		if ($recipientsByOwnerAuthId === [])
		{
			return [];
		}

		$departmentIds = [];
		foreach ($recipientsByOwnerAuthId as $recipients)
		{
			foreach ($recipients->getDepartmentSharings()->getEntityIds() as $departmentId)
			{
				$departmentIds[(int)$departmentId] = (int)$departmentId;
			}
		}

		if ($departmentIds === [])
		{
			return $recipientsByOwnerAuthId;
		}

		$existingDepartmentIds = $this->departmentService->getExistingActiveDepartmentIds(
			array_values($departmentIds),
		);
		$existingDepartmentIdMap = array_fill_keys($existingDepartmentIds, true);

		$filteredRecipientsByOwnerAuthId = [];
		foreach ($recipientsByOwnerAuthId as $ownerAuthId => $recipients)
		{
			$filteredRecipientsByOwnerAuthId[$ownerAuthId] = $this->filterExistingDepartmentRecipients(
				$recipients,
				$existingDepartmentIdMap,
			);
		}

		return $filteredRecipientsByOwnerAuthId;
	}

	/**
	 * Get sharing recipients without global-active department filtering.
	 */
	public function getRawSharingRecipients(int $ownerUserAuthId): McpAuthSharingCollection
	{
		return $this->sharingRepository->getRecipientsByOwnerAuth($ownerUserAuthId);
	}

	/**
	 * Existence check of a grant shared to all users or to the user directly,
	 * without loading the recipients collection. Department grants are checked
	 * separately by isSharedToDepartments() so callers can resolve the user's
	 * departments lazily — only when this narrow check misses.
	 *
	 * @param int $ownerUserAuthId Owner authorization ID
	 * @param int $userId Recipient user ID
	 */
	public function isSharedToUserDirectlyOrAll(int $ownerUserAuthId, int $userId): bool
	{
		return $this->sharingRepository->hasDirectOrAllUsersSharing($ownerUserAuthId, $userId);
	}

	/**
	 * Existence check of a grant shared to one of the given departments,
	 * without loading the recipients collection.
	 *
	 * @param int $ownerUserAuthId Owner authorization ID
	 * @param int[] $userDepartmentIds Department IDs of the recipient user
	 */
	public function isSharedToDepartments(int $ownerUserAuthId, array $userDepartmentIds): bool
	{
		return $this->sharingRepository->hasDepartmentSharing($ownerUserAuthId, $userDepartmentIds);
	}

	/**
	 * Validate recipients array
	 * 
	 * @param array $recipients Recipients array
	 * @return Result
	 */
	private function validateRecipients(array $recipients): Result
	{
		$result = new Result();

		if (empty($recipients))
		{
			$result->addError(new Error('Recipients list cannot be empty'));

			return $result;
		}

		foreach ($recipients as $index => $recipient)
		{
			if (!isset($recipient['id']) || !isset($recipient['entityId']))
			{
				$result->addError(new Error("Invalid recipient structure at index {$index}"));
				continue;
			}

			$entityIdType = $recipient['entityId'];
			$id = $recipient['id'];

			switch ($entityIdType)
			{
				case 'meta-user': // all-users
					break;

				case 'department':
					if (!is_string($id) && !is_int($id))
					{
						$result->addError(new Error("Invalid department ID at index {$index}"));
						continue 2;
					}

					['departmentId' => $departmentId] = $this->parseDepartmentId($id);
					if ($departmentId <= 0)
					{
						$result->addError(new Error("Invalid department ID at index {$index}"));
						continue 2;
					}
					break;

				case 'user':
					if (
						(!is_int($id) && !is_string($id))
						|| filter_var($id, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) === false
					)
					{
						$result->addError(new Error("Invalid user ID at index {$index}"));
						continue 2;
					}
					break;

				default:
					$result->addError(new Error("Unknown entity type '{$entityIdType}' at index {$index}"));
			}
		}

		return $result;
	}

	/**
	 * Transform frontend recipients format to backend format
	 * 
	 * Frontend: [['id' => mixed, 'entityId' => string], ...]
	 * Backend: [['entityType' => string, 'entityId' => ?int], ...]
	 * 
	 * Department ID format:
	 * - '123' = recursive (department + all descendants)
	 * - '123:F' = flat (only this department, no descendants)
	 *
	 * @param int $ownerUserAuthId Owner authorization ID
	 * @param array $recipients Frontend recipients
	 * @return array Backend recipients
	 */
	private function transformRecipients(int $ownerUserAuthId, array $recipients): array
	{
		$transformed = [];
		$incomingDepartmentIds = [];
		$incomingRecursiveDepartmentIds = [];

		foreach ($recipients as $recipient)
		{
			$entityIdType = $recipient['entityId'];
			$id = $recipient['id'];

			switch ($entityIdType)
			{
				case 'meta-user':
					$transformed[] = [
						'entityType' => SharingEntityType::AllUsers->value,
						'entityId' => null,
					];
					break;

				case 'department':
					['departmentId' => $departmentId, 'isFlat' => $isFlat] = $this->parseDepartmentId($id);
					if ($departmentId <= 0)
					{
						break;
					}

					$incomingDepartmentIds[$departmentId] = true;
					if (!$isFlat)
					{
						$incomingRecursiveDepartmentIds[$departmentId] = true;
					}
					break;

				case 'user':
					$transformed[] = [
						'entityType' => SharingEntityType::User->value,
						'entityId' => (int)$id,
					];
					break;
			}
		}

		// Expand only newly-added recursive departments to keep updates idempotent.
		$newRecursiveDepartmentIds = [];
		if ($incomingRecursiveDepartmentIds !== [])
		{
			$existingDepartmentIds = $this->getExistingDepartmentIdMap($ownerUserAuthId);
			$newRecursiveDepartmentIds = array_keys(
				array_diff_key($incomingRecursiveDepartmentIds, $existingDepartmentIds),
			);
		}

		if ($newRecursiveDepartmentIds !== [])
		{
			foreach ($this->departmentService->getDepartmentsWithDescendants($newRecursiveDepartmentIds) as $depId)
			{
				$incomingDepartmentIds[(int)$depId] = true;
			}
		}

		foreach (array_keys($incomingDepartmentIds) as $departmentId)
		{
			if ((int)$departmentId <= 0)
			{
				continue;
			}

			$transformed[] = [
				'entityType' => SharingEntityType::Department->value,
				'entityId' => (int)$departmentId,
			];
		}

		return $this->deduplicateRecipients($transformed);
	}

	private function getExistingDepartmentIdMap(int $ownerUserAuthId): array
	{
		$departmentIds = [];
		$existingRecipients = $this->sharingRepository->getRecipientsByOwnerAuth($ownerUserAuthId);
		foreach ($existingRecipients->getDepartmentSharings() as $sharing)
		{
			if ($sharing->entityId !== null && $sharing->entityId > 0)
			{
				$departmentIds[$sharing->entityId] = true;
			}
		}

		return $departmentIds;
	}

	private function filterExistingDepartmentRecipients(
		McpAuthSharingCollection $recipients,
		array $existingDepartmentIdMap,
	): McpAuthSharingCollection
	{
		return $recipients->filter(
			static fn(McpAuthSharingDto $sharing) => !$sharing->isForDepartment()
				|| ($sharing->entityId !== null && isset($existingDepartmentIdMap[$sharing->entityId])),
		);
	}

	private function deduplicateRecipients(array $recipients): array
	{
		$deduplicated = [];
		$seen = [];

		foreach ($recipients as $recipient)
		{
			$entityType = $recipient['entityType'] ?? null;
			$entityId = $recipient['entityId'] ?? null;
			$normalizedEntityId = $entityType === SharingEntityType::AllUsers->value || $entityId === null
				? null
				: (int)$entityId;
			$key = $entityType . ':' . ($normalizedEntityId ?? 'null');
			if (isset($seen[$key]))
			{
				continue;
			}

			$seen[$key] = true;
			$deduplicated[] = [
				'entityType' => $entityType,
				'entityId' => $normalizedEntityId,
			];
		}

		return $deduplicated;
	}

	/**
	 * Parse department ID and determine if it's flat or recursive
	 *
	 * Department ID format:
	 * - '123' or 123 = recursive (department + all descendants)
	 * - '123:F' = flat (only this department, no descendants)
	 *
	 * @param string|int $id Department ID
	 * @return array ['departmentId' => int, 'isFlat' => bool]
	 */
	private function parseDepartmentId(string|int $id): array
	{
		$idString = (string)$id;
		$isFlat = str_ends_with($idString, ':F');
		$departmentIdString = $isFlat ? substr($idString, 0, -2) : $idString;
		if (preg_match('/^[1-9][0-9]*$/D', $departmentIdString) !== 1)
		{
			return [
				'departmentId' => 0,
				'isFlat' => false,
			];
		}

		$departmentId = filter_var(
			$departmentIdString,
			FILTER_VALIDATE_INT,
			['options' => ['min_range' => 1]],
		);
		if ($departmentId === false)
		{
			return [
				'departmentId' => 0,
				'isFlat' => false,
			];
		}

		return [
			'departmentId' => $departmentId,
			'isFlat' => $isFlat,
		];
	}
}
