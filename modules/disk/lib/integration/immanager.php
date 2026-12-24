<?php

namespace Bitrix\Disk\Integration;

use Bitrix\Disk\Folder;
use Bitrix\Disk\Internal\Service\Audit\AuditTransaction;
use Bitrix\Disk\Internal\Service\Audit\AuditTransactionOutcome;
use Bitrix\Disk\Internals\StorageTable;
use Bitrix\Im\Dialog;
use Bitrix\Im\Model\ChatTable;
use Bitrix\Im\V2\Chat;
use Bitrix\Im\V2\Permission\Action;
use Bitrix\Main\Application;
use Bitrix\Main\Engine\CurrentUser;
use Bitrix\Main\Loader;
use Bitrix\Main\ModuleManager;
use Bitrix\Main\SystemException;

final class ImManager
{
	public function resolveCollabUploadFolder(int $chatId, int $userId, bool $allowCreate = false): ?Folder
	{
		if ($chatId <= 0 || $userId <= 0 || $userId !== (int)CurrentUser::get()->getId())
		{
			return null;
		}

		if (!Loader::includeModule('im'))
		{
			return null;
		}

		$pool = Application::getInstance()->getConnectionPool();
		$pool->useMasterOnly(true);
		try
		{
			return $this->resolveChatUploadFolder($chatId, $userId, $allowCreate);
		}
		finally
		{
			$pool->useMasterOnly(false);
		}
	}

	private function resolveChatUploadFolder(int $chatId, int $userId, bool $allowCreate): ?Folder
	{
		$chat = Chat::getInstance($chatId)->withContextUser($userId);
		if (
			!$this->isCollabChatType($chat->getType())
			|| !Dialog::hasAccess('chat' . $chatId, $userId)
			|| !$chat->canDo(Action::Send)
		)
		{
			return null;
		}

		$storageId = \CIMDisk::GetStorageId($chatId);
		if ($storageId <= 0)
		{
			return null;
		}

		return $allowCreate
			? $this->resolveOrRestoreCollabUploadFolder($chatId, $storageId)
			: $this->validateCollabUploadFolder(\CIMDisk::GetFolderModel($chatId, false), $storageId);
	}

	private function resolveOrRestoreCollabUploadFolder(int $chatId, int $storageId): ?Folder
	{
		$transaction = new AuditTransaction(Application::getConnection());
		if (!$transaction->canStartRootTransaction() || !\CIMDisk::Enabled())
		{
			return null;
		}

		$result = $transaction->executeRoot(
			function (AuditTransaction $owner) use ($chatId, $storageId): AuditTransactionOutcome
			{
				$table = StorageTable::getTableName();
				$connection = $owner->getConnection();
				// Acquire the row before starting a consistent read in MySQL repeatable read.
				$storage = $connection->query("SELECT ID FROM {$table} WHERE ID = {$storageId} FOR UPDATE")->fetch();
				if (!$storage)
				{
					return AuditTransactionOutcome::failure();
				}

				$folder = $this->findOrRestoreCollabUploadFolder($chatId, $storageId);

				return $folder === null
					? AuditTransactionOutcome::failure()
					: AuditTransactionOutcome::success($folder);
			},
		);

		foreach ($result->getExceptions() as $exception)
		{
			Application::getInstance()->getExceptionHandler()->writeToLog($exception);
		}

		return $result->isSuccess() ? $result->getOutcome()->getValue() : null;
	}

	private function findOrRestoreCollabUploadFolder(int $chatId, int $storageId): ?Folder
	{
		// Read the binding from the database, since CIMDisk may have cached it before admission.
		$chat = $this->readChatFolderBinding($chatId);
		if ($chat === null || !$this->isCollabChatType($chat['TYPE']))
		{
			return null;
		}

		$folderId = (int)$chat['DISK_FOLDER_ID'];
		if ($folderId > 0)
		{
			$folder = $this->validateCollabUploadFolder(Folder::loadById($folderId), $storageId);
			if ($folder !== null)
			{
				return $folder;
			}
		}

		$folder = \CIMDisk::GetFolderModel($chatId, true);
		$resolvedFolderId = $folder instanceof Folder ? (int)$folder->getId() : 0;
		if (
			$resolvedFolderId <= 0
			|| (int)($this->readChatFolderBinding($chatId)['DISK_FOLDER_ID'] ?? 0) !== $resolvedFolderId
		)
		{
			return null;
		}

		return $this->validateCollabUploadFolder(Folder::loadById($resolvedFolderId), $storageId);
	}

	private function readChatFolderBinding(int $chatId): ?array
	{
		return ChatTable::getRow([
			'select' => ['TYPE', 'DISK_FOLDER_ID'],
			'filter' => ['=ID' => $chatId],
		]);
	}

	private function isCollabChatType(?string $type): bool
	{
		return $type === Chat::IM_TYPE_COLLAB || $type === Chat::IM_TYPE_OPEN_COLLAB;
	}

	private function validateCollabUploadFolder(mixed $folder, int $storageId): ?Folder
	{
		if (
			!($folder instanceof Folder)
			|| $folder->isDeleted()
			|| (int)$folder->getStorageId() !== $storageId
		)
		{
			return null;
		}

		return $folder;
	}

	/**
	 * Answers which of the given disk objects are already published as chat message files.
	 *
	 * @param array<int, int> $objectIds
	 * @return array<int, true>
	 * @throws SystemException When im is installed but could not be loaded. Callers use the
	 *                         answer to prove an upload is orphaned, so an empty list must
	 *                         never stand in for an unavailable one.
	 */
	public function getFileIdsPublishedInChats(array $objectIds): array
	{
		$objectIds = array_values(array_unique(array_filter(array_map('intval', $objectIds))));
		if ($objectIds === [])
		{
			return [];
		}

		if (!ModuleManager::isModuleInstalled('im'))
		{
			return [];
		}

		if (!Loader::includeModule('im'))
		{
			throw new SystemException('Module im is installed but could not be loaded.');
		}

		$rows = \Bitrix\Im\Model\MessageParamTable::query()
			->setSelect(['PARAM_VALUE'])
			->where('PARAM_NAME', 'FILE_ID')
			->whereIn('PARAM_VALUE', array_map('strval', $objectIds))
			->setDistinct()
			->exec()
		;

		$result = [];
		while ($row = $rows->fetch())
		{
			$result[(int)$row['PARAM_VALUE']] = true;
		}

		return $result;
	}

	public function sendMessageToGeneralChat(int $fromUserId, array $params): bool
	{
		if (!Loader::includeModule('im'))
		{
			return false;
		}

		$chatId = \CIMChat::GetGeneralChatId();
		if (!$chatId)
		{
			return false;
		}

		$params = array_merge(
			$params,
			[
				'TO_CHAT_ID' => $chatId,
				'FROM_USER_ID' => $fromUserId,
				'SKIP_USER_CHECK' => 'Y',
			]
		);

		$result = \CIMChat::AddMessage($params);

		return $result !== false;
	}
}
