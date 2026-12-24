<?php

declare(strict_types=1);

namespace Bitrix\Disk\Document\Flipchart;

use Bitrix\Disk\Analytics\DiskAnalytics;
use Bitrix\Disk\AttachedObject;
use Bitrix\Disk\Configuration as DiskConfiguration;
use Bitrix\Disk\Document\Flipchart\DualMode\BoardApiServiceFactory;
use Bitrix\Disk\Document\Flipchart\DualMode\ConfigurationException;
use Bitrix\Disk\Document\Flipchart\DualMode\PilotLog;
use Bitrix\Disk\Document\Flipchart\DualMode\ServiceProfile;
use Bitrix\Disk\Document\Flipchart\DualMode\ServiceProfileResolver;
use Bitrix\Disk\Document\Flipchart\Enum\BoardReadyStatus;
use Bitrix\Disk\Document\Flipchart\Messenger\DownloadBoardMessage;
use Bitrix\Disk\Document\Models\DocumentSession;
use Bitrix\Disk\Document\Models\DocumentSessionTable;
use Bitrix\Disk\File;
use Bitrix\Disk\Folder;
use Bitrix\Disk\Internal\Enum\WriteOperationContext;
use Bitrix\Disk\Public\Service\Restrictions\WriteErrorTransportMap;
use Bitrix\Disk\TypeFile;
use Bitrix\Disk\User;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\Engine\CurrentUser;
use Bitrix\Main\Error;
use Bitrix\Main\IO;
use Bitrix\Main\Result;
use Bitrix\Main\Localization\Loc;

class BoardService
{
	private const NEW_BOARD_MAX_SIZE = 500;

	protected DocumentSession $session;

	public function __construct(DocumentSession $session)
	{
		$this->session = $session;
	}

	public function closeSession(): bool
	{
		return $this->session->setAsNonActive();
	}

	public static function convertDocumentIdToExternal(int|string $documentId, int|string|null $versionId = null): string
	{
		if ($versionId)
		{
			$documentId .= '.' . $versionId;
		}

		$id = [
			Configuration::getDocumentIdSalt(),
			SITE_ID,
			$documentId,
		];
		$id = array_filter($id);

		return implode('-', $id);
	}

	public static function getDocumentIdFromExternal($documentId): string
	{
		return self::getDocumentIdAndVersionFromExternal($documentId)[0];
	}

	public static function getDocumentIdAndVersionFromExternal($documentId): array
	{
		$documentId = explode('-', $documentId);
		$documentId = array_pop($documentId);
		return explode('.', $documentId);
	}

	public static function getSiteIdFromExternal($documentId): string
	{
		$documentId = explode('-', $documentId);
		array_pop($documentId);
		return array_pop($documentId);
	}

	public function saveDocument(
		$isNewBoard = false,
		int $attempt = 0,
		?int $authorId = null,
		?string $externalDocumentId = null,
	): Error|bool
	{
		if (!$this->session->getObject())
		{
			return new Error('Could not find the file.');
		}

		$profile = ServiceProfileResolver::createFromOptions()->resolveForObject($this->session->getObject());
		if ($profile === null)
		{
			self::logUnresolvedProfile('saveDocument', (int)$this->session->getObject()->getId());

			return new Error('Board service profile is not resolved.');
		}

		$boardId = $externalDocumentId ?? self::convertDocumentIdToExternal($this->session->getObject()->getId());

		try
		{
			$boardApiService = self::createApiService($profile);
		}
		catch (ConfigurationException $exception)
		{
			self::logUnconfiguredProfile('saveDocument', (int)$this->session->getObject()->getId(), $exception);

			return new Error('Board service profile is not configured.');
		}

		$boardStatus = $boardApiService->getBoardReadyStatus($boardId);
		switch ($boardStatus) {
			case BoardReadyStatus::ERROR:
			case BoardReadyStatus::FAILED:
				return new Error('Error preparing board to download');
				break;
			case BoardReadyStatus::IN_PROGRESS:
				if (!DiskConfiguration::isDeferredBoardSaveEnabled())
				{
					return false;
				}
				(new DownloadBoardMessage(
					(int)$this->session->getId(),
					$this->session->getUserId(),
					(bool)$isNewBoard,
					$attempt + 1,
					(int)$this->session->getObjectId(),
					$authorId,
					$boardId,
				))->schedule();
				return false;
				break;
		}
		$downloadResult = $boardApiService->downloadBoard(
			"/api/v1/flip/{$boardId}/download",
			isNewBoard: $isNewBoard,
			documentId: $boardId,
		);
		if (!$downloadResult->isSuccess())
		{
			return new Error('Could not download the file.');
		}

		$tmpFile = $downloadResult->getData()['file'];
		try
		{
			$tmpFileArray = \CFile::makeFileArray($tmpFile);

			// Dunno what is it
			$options = [
				'commentAttachedObjects' => false,
				WriteOperationContext::OPTION_KEY => WriteOperationContext::EditingSession,
				WriteOperationContext::OPTION_KEY_EDITING_SESSION_STARTED_AT =>
					$this->session->getCreateTime()->getTimestamp(),
				WriteOperationContext::OPTION_KEY_EDITING_SESSION_OWNER_ID => $this->session->getUserId(),
			];
			$authorId ??= $this->session->getUserId();
			if (!$this->session->getObject()->uploadVersion($tmpFileArray, $authorId, $options))
			{
				return $this->refusalOfTheWriteNode($this->session->getObject());
			}
		}
		finally
		{
			self::removeDownloadedExport((string)$tmpFile);
		}

		// $this->sendEventToParticipants('saved');
		return true;
	}

	/**
	 * CFile::saveFile() copies the export into the storage before uploadVersion() returns, so the
	 * temporary copy is not needed afterwards. CTempFile removes it only at the end of the process,
	 * which a long-running queue consumer reaches late; the export and its own directory go now.
	 */
	private static function removeDownloadedExport(string $path): void
	{
		if ($path === '')
		{
			return;
		}

		IO\File::deleteFile($path);

		$directory = dirname($path);
		if ($directory !== rtrim(\CTempFile::GetAbsoluteRoot(), '/') && is_dir($directory))
		{
			@rmdir($directory);
		}
	}

	/**
	 * The refusal the write node left on the model, carried out under the domain code the node
	 * named it by. The code is what tells a format the portal forbids from an obstacle of the
	 * moment, and the channel above has no other way to learn it: it never sees the model.
	 *
	 * The model may leave more than one error behind, so the whole collection is read and the code
	 * that decides is the one {@see WriteErrorTransportMap} calls final, wherever it stands among
	 * them - the neighbouring channels read the errors of a refused write the same way.
	 * uploadVersion() empties the collection before it writes, so what is found there belongs to
	 * this write alone.
	 *
	 * A refusal the registry says nothing about carries the code of the model all the same: the
	 * channel above decides on retry by asking the registry, which knows nothing of that code
	 * either, so the answer does not change - but the code is the only thing that says what stopped
	 * the write, and without it the backend of the boards and the journal of the portal are left
	 * with one text for every obstacle there is.
	 */
	private function refusalOfTheWriteNode(File $file): WriteNodeRefusal
	{
		$message = 'Could not upload new version of the file.';

		$errors = $file->getErrors();

		$code = WriteErrorTransportMap::findFinalRefusalCode($errors) ?? $this->findFirstCode($errors);
		if ($code === null)
		{
			return new WriteNodeRefusal($message);
		}

		return new WriteNodeRefusal($message, $code);
	}

	/**
	 * The first code the model actually named the refusal by. An error left with the code every
	 * Error carries by default counts as named by none: the refusal then travels the way it did
	 * before any code was carried at all.
	 *
	 * @param \Bitrix\Disk\Internals\Error\Error[] $errors
	 * @return string|null
	 */
	private function findFirstCode(array $errors): ?string
	{
		foreach ($errors as $error)
		{
			$code = (string)$error->getCode();
			if ($code !== '' && $code !== '0')
			{
				return $code;
			}
		}

		return null;
	}

	/**
	 * A board is a document the user asks for: the write declares no product-generated context, so a
	 * format the portal restricts is refused here exactly as it is refused on upload.
	 */
	public static function createNewDocument(User $user, Folder $folder, ?string $filename = null): Result
	{
		if (!$filename)
		{
			$filename = Loc::getMessage('DISK_BLANK_FILE_DATA_NEW_FILE_BOARD') . '.board';
		}

		$result = new Result();

		$formatRefusal = self::findFormatRefusal($filename, (int)$user->getId());
		if ($formatRefusal)
		{
			$result->addError($formatRefusal);
			DiskAnalytics::sendBlockedUploadEvent((string)$formatRefusal->getCode(), (int)$user->getId());

			return $result;
		}

		$downloadResult = (new BoardApiService())->downloadBlank();
		// The object does not exist yet, so the destination folder decides the instance: the blank
		// is requested before the file is created.
		$profile = ServiceProfileResolver::createFromOptions()->resolveForDestination($folder);
		if ($profile === null)
		{
			self::logUnresolvedProfile('createNewDocument', (int)$folder->getId());
			$result->addError(new Error('Board service profile is not resolved.'));

			return $result;
		}

		try
		{
			$boardApiService = self::createApiService($profile);
		}
		catch (ConfigurationException $exception)
		{
			self::logUnconfiguredProfile('createNewDocument', (int)$folder->getId(), $exception);
			$result->addError(new Error('Board service profile is not configured.'));

			return $result;
		}

		$downloadResult = $boardApiService->downloadBlank();
		if (!$downloadResult->isSuccess())
		{
			$result->addErrors($downloadResult->getErrors());

			return $result;
		}

		$tmpFile = $downloadResult->getData()['file'];
		$fileArray = \CFile::makeFileArray($tmpFile);
		if (!$fileArray)
		{
			$result->addError(new Error('Cannot create file'));

			return $result;
		}

		$fileArray['type'] = 'application/board';
		$fileArray['name'] = $filename;
		$file = $folder->uploadFile(
			$fileArray,
			[
				'NAME' => $filename,
				'CREATED_BY' => $user->getId(),
			],
			[],
			true,
		);

		if (!$file)
		{
			$result->addErrors(static::errorsOfTheRefusedWrite($folder));

			return $result;
		}

		$result->setData([
			'file' => $file,
		]);

		return $result;
	}

	/**
	 * The refusal of the write in the words the folder named it by. A format the portal forbids and
	 * an exhausted personal disk are stated there under their own domain codes, and the creator of
	 * the board learns the reason only through them: the caller never sees the folder.
	 *
	 * uploadFile() empties the collection before it writes, so everything found there belongs to
	 * this write alone. A write the folder named nothing for keeps the refusal this method always
	 * handed over - the general one, the only thing the caller had before the folder was read at all.
	 *
	 * @param Folder $folder Folder the board was to be written into.
	 * @return Error[]
	 */
	private static function errorsOfTheRefusedWrite(Folder $folder): array
	{
		$writeErrors = $folder->getErrors();

		return $writeErrors === [] ? [new Error('Cannot save file')] : $writeErrors;
	}

	/**
	 * An early verdict by the name alone, before the blank of the board is fetched over the network.
	 * The write node judges the same upload again anyway.
	 */
	private static function findFormatRefusal(string $filename, int $userId): ?Error
	{
		$options = [];

		return File::findFormatPolicyErrorForUpload([], $filename, $userId, $options);
	}

	/**
	 * Kicks the users off the board, or off the given version of it.
	 *
	 * @return bool false when the board service did not take the kick; a file which is not a board and a board
	 *   whose service is not resolved or not configured have nothing to repeat the kick for, so they count as taken
	 */
	public static function kickUsers(File $file, array $userIds, ?int $versionId = null): bool
	{
		if ($file->getTypeFile() != TypeFile::FLIPCHART)
		{
			return true;
		}

		$profile = ServiceProfileResolver::createFromOptions()->resolveForObject($file);
		if ($profile === null)
		{
			// Batch paths (folder-wide rights change) must skip the object rather than contact any
			// instance: touching the old one would break the invariant for a clean board.
			self::logUnresolvedProfile('kickUsers', (int)$file->getId());

			return true;
		}

		// An active pilot whose address is not configured yet must skip the object as well: an exception
		// here would abort the folder-wide walk and leave the remaining boards with live sessions.
		try
		{
			$apiService = self::createApiService($profile);

			$documentId = static::convertDocumentIdToExternal($file->getId(), $versionId);

			return $apiService->kickUsers($documentId, $userIds) === true;
		}
		catch (ConfigurationException $exception)
		{
			self::logUnconfiguredProfile('kickUsers', (int)$file->getId(), $exception);

			return true;
		}
	}

	/**
	 * @param DocumentSession[] $sessions
	 * @param int|null $versionId the version of the board the sessions are of, null for the board itself
	 * @param \Closure|null $mayKickGuests `fn(): bool`, asked before every request after the first one whether there
	 *   is still time for it, see self::kickGuestsUsers()
	 * @return bool false when the board service did not take a kick, see self::kickUsers()
	 */
	public static function kickUnallowedUsers(
		array $sessions,
		File|AttachedObject $object,
		?int $versionId = null,
		?\Closure $mayKickGuests = null,
	): bool
	{
		$userIds = [];
		$guestSessionIds = [];
		/** @var array<int, string[]|null> $keptGuestLists */
		$keptGuestLists = [];
		foreach ($sessions as $session)
		{
			$userId = $session->getUserId();
			if ($userId < 0)
			{
				$guestSessionIds[] = (int)$session->getId();
				$keptGuestLists[] = $session->getGuestsToKick();
				continue;
			}

			$userIds[] = $userId;
		}
		if ($object instanceof AttachedObject)
		{
			$object = $object->getFile();
		}

		$isTaken = $userIds === [] || static::kickUsers($object, $userIds, $versionId);
		if ($guestSessionIds === [])
		{
			return $isTaken;
		}

		// two more requests to the service: without the time for them the guests wait for a repeated kick
		if ($userIds !== [] && $mayKickGuests !== null && !$mayKickGuests())
		{
			return false;
		}
		// the guests are kicked whatever the answer for the users: a repeated kick asks for both again anyway
		if (!static::kickGuestsUsers($object, $versionId, $mayKickGuests, $guestSessionIds, self::commonList($keptGuestLists)))
		{
			$isTaken = false;
		}

		return $isTaken;
	}

	/**
	 * When the list of the guests leaves no time for their kick, the list is kept in the rows of the guest sessions
	 * and the next call kicks them without reading it again: a list slower than the time of a pass would otherwise
	 * keep the kick from ever going, and a kick after it would run past that time. A list kept is used only when all
	 * the guest sessions of the kick have it: other sessions, as after the board was restored and deleted again, may
	 * have guests the list has not. An old list does no harm: the id of a guest is random for each session, and the
	 * board service takes a kick of an absent one.
	 *
	 * @param \Closure|null $mayKick `fn(): bool`, asked after the guests are read whether there is still time for
	 *   their kick
	 * @param int[] $guestSessionIds the guest sessions the kick is for
	 * @param string[]|null $keptGuestIds the guests kept for these sessions by an earlier call, null when none
	 * @return bool false when the guests on the board could not be read, there was no time for their kick or the board
	 *   service did not take it
	 */
	public static function kickGuestsUsers(
		File|AttachedObject $object,
		?int $versionId = null,
		?\Closure $mayKick = null,
		array $guestSessionIds = [],
		?array $keptGuestIds = null,
	): bool
	{
		if ($object instanceof AttachedObject)
		{
			$object = $object->getFile();
		}
		if ($object->getTypeFile() != TypeFile::FLIPCHART)
		{
			return true;
		}
		$profile = ServiceProfileResolver::createFromOptions()->resolveForObject($object);
		if ($profile === null)
		{
			self::logUnresolvedProfile('kickGuestsUsers', (int)$object->getId());

			return true;
		}

		$documentId = static::convertDocumentIdToExternal($object->getId(), $versionId);
		$guestIds = $keptGuestIds;
		if ($guestIds === null)
		{
			try
			{
				$userIds = self::createApiService($profile)->getActiveUsersByDocumentId($documentId);
			}
			catch (ConfigurationException $exception)
			{
				self::logUnconfiguredProfile('kickGuestsUsers', (int)$object->getId(), $exception);

				return true;
			}

			if ($userIds === null)
			{
				return false;
			}

			$guestIds = array_values(
				array_filter($userIds, static function ($userId) {
					return str_starts_with((string)$userId, '~');
				}),
			);
		}
		if ($guestIds === [])
		{
			return true;
		}
		if ($mayKick !== null && !$mayKick())
		{
			DocumentSessionTable::keepGuestsToKick($guestSessionIds, $guestIds);

			return false;
		}

		return static::kickUsers($object, $guestIds, $versionId);
	}

	/**
	 * @param array<int, string[]|null> $lists
	 * @return string[]|null the list all of them have, null when one has another one or none
	 */
	private static function commonList(array $lists): ?array
	{
		$common = $lists[0] ?? null;
		foreach ($lists as $list)
		{
			if ($list === null || $list !== $common)
			{
				return null;
			}
		}

		return $common;
	}

	/**
	 * Determine whether to show the template selection modal for a newly created board.
	 * @param File $file
	 * @return bool
	 */
	public static function shouldShowTemplateModal(File $file): bool
	{
		$secondsSinceCreation = time() - $file->getCreateTime()->getTimestamp();
		$isRealObject = (int)$file->getRealObjectId() === (int)$file->getId();

		$currentUser = CurrentUser::get();
		$isCreatedByCurrentUser = (int)$file->getCreatedBy() === (int)$currentUser->getId();

		$isSmallNewBoard = $file->getSize() < self::NEW_BOARD_MAX_SIZE;

		return $secondsSinceCreation < 30
			&& $isCreatedByCurrentUser
			&& $isRealObject
			&& $isSmallNewBoard;
	}

	private static function createApiService(ServiceProfile $profile): BoardApiService
	{
		return ServiceLocator::getInstance()->get(BoardApiServiceFactory::class)->create($profile);
	}

	private static function logUnresolvedProfile(string $entryPoint, int $objectId): void
	{
		PilotLog::error(
			'Board service profile is not resolved: {entryPoint}, object {objectId}',
			[
				'entryPoint' => $entryPoint,
				'objectId' => $objectId,
			],
		);
	}

	private static function logUnconfiguredProfile(
		string $entryPoint,
		int $objectId,
		ConfigurationException $exception,
	): void
	{
		PilotLog::error(
			'Board service profile is not configured: {entryPoint}, object {objectId}, {reason}',
			[
				'entryPoint' => $entryPoint,
				'objectId' => $objectId,
				'reason' => $exception->getMessage(),
			],
		);
	}
}
