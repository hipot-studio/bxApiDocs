<?php
declare(strict_types = 1);

namespace Bitrix\Im\V2\Controller;

use Bitrix\Im\V2\Analytics\FolderAnalytics;
use Bitrix\Im\V2\Chat\DialogChatIdResolver;
use Bitrix\Im\V2\Common\Normalizer;
use Bitrix\Im\V2\Folder\Create\FolderFields;
use Bitrix\Im\V2\Folder\Detail\Enricher;
use Bitrix\Im\V2\Folder\Error\FolderError;
use Bitrix\Im\V2\Folder\Error\IneligibleChatsException;
use Bitrix\Im\V2\Folder\FolderChatService;
use Bitrix\Im\V2\Folder\FolderCollection;
use Bitrix\Im\V2\Folder\FolderLimits;
use Bitrix\Im\V2\Folder\FolderProvider;
use Bitrix\Im\V2\Folder\FolderService;
use Bitrix\Im\V2\Folder\Mute\MuteService;
use Bitrix\Im\V2\Folder\Sort\FolderSortService;
use Bitrix\Im\V2\Folder\Sort\SaveListFields;
use Bitrix\Im\V2\Folder\Source\FolderSourceService;
use Bitrix\Im\V2\Folder\Update\UpdateFields;
use Bitrix\Im\V2\Folder\Visibility\FolderVisibilityService;
use Bitrix\Im\V2\Rest\RestAdapter;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\Engine\AutoWire\BinderArgumentException;
use Bitrix\Main\Engine\CurrentUser;
use Bitrix\Main\Error;
use Bitrix\Main\Validation\Engine\AutoWire\ValidationParameter;

class Folder extends BaseController
{
	public function getAutoWiredParameters(): array
	{
		return array_merge(
			parent::getAutoWiredParameters(),
			[
				new ValidationParameter(
					FolderFields::class,
					fn ($className, array $fields): FolderFields => $this->buildFolderFields($fields),
					fn () => 'fields',
				),
				new ValidationParameter(
					UpdateFields::class,
					fn ($className, array $fields): UpdateFields => $this->buildUpdateFields($fields),
					fn () => 'fields',
				),
			],
		);
	}

	private function buildFolderFields(array $fields): FolderFields
	{
		try
		{
			return FolderFields::fromArray(
				$fields,
				$this->getDialogChatIdResolver(),
				(int)$this->getCurrentUser()?->getId(),
			);
		}
		catch (IneligibleChatsException $exception)
		{
			throw new BinderArgumentException(
				$exception->getMessage(),
				'',
				[new Error($exception->getMessage(), $exception->getErrorCode())],
			);
		}
	}

	private function buildUpdateFields(array $fields): UpdateFields
	{
		try
		{
			return UpdateFields::fromArray(
				$fields,
				$this->getDialogChatIdResolver(),
				(int)$this->getCurrentUser()?->getId(),
			);
		}
		catch (IneligibleChatsException $exception)
		{
			throw new BinderArgumentException(
				$exception->getMessage(),
				'',
				[new Error($exception->getMessage(), $exception->getErrorCode())],
			);
		}
	}

	private function getDialogChatIdResolver(): DialogChatIdResolver
	{
		return ServiceLocator::getInstance()->get(DialogChatIdResolver::class);
	}
	/**
	 * @restMethod im.v2.Folder.list
	 */
	public function listAction(CurrentUser $user, FolderProvider $folderProvider): array
	{
		$userId = (int)$user->getId();
		$collection = $folderProvider->getByUser($userId)->onlyAvailable($userId);

		return $this->toRestFormat($collection);
	}

	/**
	 * @restMethod im.v2.Folder.get
	 */
	public function getAction(
		\Bitrix\Im\V2\Folder\Folder $folder,
		Enricher $enricher,
		CurrentUser $user,
	): ?array
	{
		$result = $enricher->enrich($folder, (int)$user->getId());
		if (!$result->isSuccess())
		{
			$this->addErrors($result->getErrors());

			return null;
		}

		return $this->toRestFormat($result->getDetail());
	}

	/**
	 * @restMethod im.v2.Folder.add
	 */
	public function addAction(
		FolderFields $fields,
		CurrentUser $user,
		FolderService $folderService,
	): ?array
	{
		$result = $folderService->create($fields, (int)$user->getId());
		if (!$result->isSuccess())
		{
			$this->addErrors($result->getErrors());

			return null;
		}

		$folder = $result->getFolder();

		return $folder !== null ? $this->toRestFormat($folder) : null;
	}

	/**
	 * @restMethod im.v2.Folder.update
	 */
	public function updateAction(
		\Bitrix\Im\V2\Folder\Folder $folder,
		UpdateFields $fields,
		FolderService $folderService,
	): ?array
	{
		$result = $folderService->update($folder, $fields);
		if (!$result->isSuccess())
		{
			$this->addErrors($result->getErrors());

			return null;
		}

		$updated = $result->getFolder();

		return $updated !== null ? $this->toRestFormat($updated) : null;
	}

	/**
	 * @restMethod im.v2.Folder.delete
	 */
	public function deleteAction(\Bitrix\Im\V2\Folder\Folder $folder, FolderService $folderService): ?array
	{
		$result = $folderService->delete($folder);
		if (!$result->isSuccess())
		{
			$this->addErrors($result->getErrors());

			return null;
		}

		return ['result' => true];
	}

	/**
	 * @restMethod im.v2.Folder.readAll
	 */
	public function readAllAction(
		\Bitrix\Im\V2\Folder\Folder $folder,
		FolderService $folderService,
		CurrentUser $user,
	): ?array
	{
		$result = $folderService->readAll($folder, (int)$user->getId());
		if (!$result->isSuccess())
		{
			$this->addErrors($result->getErrors());

			return null;
		}

		return ['result' => true];
	}

	/**
	 * Reordering alone, and a thin layer over the save of the whole screen: it normalizes the order
	 * and calls the same implementation with both sets empty, so no second way to store the order
	 * exists. The answer stays what it was - the released versions of the applications wait for
	 * `{"result": true}` and for nothing else.
	 *
	 * @restMethod im.v2.Folder.sort
	 */
	public function sortAction(CurrentUser $user, FolderSortService $folderSortService, array $folderIds): ?array
	{
		$normalizedIds = Normalizer::toUniquePositiveIntegers($folderIds);

		$result = $folderSortService->saveSortOrder((int)$user->getId(), $normalizedIds);
		if (!$result->isSuccess())
		{
			$this->addErrors($result->getErrors());

			return null;
		}

		return ['result' => true];
	}

	/**
	 * The order, the folders coming back to the navigation and the folders leaving it, applied as one
	 * step (API-02): they are one screen, and a save that stored the order and refused the hiding
	 * would leave the client showing a list nobody asked for.
	 *
	 * The answer is the whole folder list and not the folders the save touched: the clients apply it
	 * as a snapshot of their collection, so a folder missing from it leaves the screen (DTO-03). The
	 * new composition of the general list arrives inside the ordinary object of "All".
	 *
	 * The defaults of the two sets are load bearing, as they are in {@see updateSourcesAction}: the
	 * form transport of the clients does not tell an empty array from a missing key, so a save that
	 * only reorders reaches us without the parameters at all.
	 *
	 * @restMethod im.v2.Folder.saveList
	 */
	public function saveListAction(
		CurrentUser $user,
		FolderSortService $folderSortService,
		array $folderIds,
		array $showFolderIds = [],
		array $hideFolderIds = [],
	): ?array
	{
		$result = $folderSortService->saveFolderList(
			(int)$user->getId(),
			SaveListFields::fromArray([
				'folderIds' => $folderIds,
				'showFolderIds' => $showFolderIds,
				'hideFolderIds' => $hideFolderIds,
			]),
		);
		if (!$result->isSuccess())
		{
			$this->addErrors($result->getErrors());

			return null;
		}

		return $this->toFolderListRestFormat($result->getFolders(), $result->getDialogIdMap());
	}

	/**
	 * The answer is the whole folder list and not the folders the hide touched: the clients apply
	 * it as a snapshot of their collection, so a folder missing from it leaves the screen (DTO-03).
	 * The new composition of the general list arrives inside the ordinary object of "All".
	 *
	 * Beside that snapshot the answer names the sources this hide switched on in "All", and goes out
	 * flat for the reason {@see getSourcesAction} names: the undo of the hide switches off exactly
	 * these, while a client comparing two compositions of its own would take away a source enabled
	 * meanwhile from another device. An empty set means the hide switched none on.
	 *
	 * @restMethod im.v2.Folder.hide
	 */
	public function hideAction(
		\Bitrix\Im\V2\Folder\Folder $folder,
		FolderVisibilityService $folderVisibilityService,
	): ?array
	{
		$result = $folderVisibilityService->hide($folder);
		if (!$result->isSuccess())
		{
			$this->addErrors($result->getErrors());

			return null;
		}

		$answer = $this->toFolderListRestFormat($result->getFolders(), $result->getDialogIdMap());
		if ($answer === null)
		{
			return null;
		}

		$answer['returnedSourceCodes'] = $result->getReturnedSourceCodes() ?? [];

		return $answer;
	}

	/**
	 * The pair of {@see hideAction} and the same answer: the whole folder list as a snapshot
	 * (DTO-03), with the folder back in the navigation and in the slot it kept while it was hidden.
	 *
	 * Takes the folder and nothing else. No order, unlike {@see saveListAction}, which is why the
	 * refusal of a screen built before somebody else's change cannot happen here; and no source,
	 * because the one the hide switched on stays switched on - the user decides about it on the
	 * composition screen.
	 *
	 * @restMethod im.v2.Folder.show
	 */
	public function showAction(
		\Bitrix\Im\V2\Folder\Folder $folder,
		FolderVisibilityService $folderVisibilityService,
	): ?array
	{
		$result = $folderVisibilityService->show($folder);
		if (!$result->isSuccess())
		{
			$this->addErrors($result->getErrors());

			return null;
		}

		return $this->toFolderListRestFormat($result->getFolders(), $result->getDialogIdMap());
	}

	/**
	 * The rule of the folder, and the same answer as an ordinary update: the folder as it is stored
	 * now (DTO-01). A repeat on a folder already muted writes nothing and sends nothing.
	 *
	 * @restMethod im.v2.Folder.mute
	 */
	public function muteAction(\Bitrix\Im\V2\Folder\Folder $folder, MuteService $muteService): ?array
	{
		return $this->setFolderMuted($folder, $muteService, true);
	}

	/**
	 * @restMethod im.v2.Folder.unmute
	 */
	public function unmuteAction(\Bitrix\Im\V2\Folder\Folder $folder, MuteService $muteService): ?array
	{
		return $this->setFolderMuted($folder, $muteService, false);
	}

	private function setFolderMuted(
		\Bitrix\Im\V2\Folder\Folder $folder,
		MuteService $muteService,
		bool $isMuted,
	): ?array
	{
		$result = $muteService->setMuted($folder, $isMuted);
		if (!$result->isSuccess())
		{
			$this->addErrors($result->getErrors());

			return null;
		}

		$muted = $result->getFolder();

		return $muted !== null ? $this->toRestFormat($muted) : null;
	}

	/**
	 * @restMethod im.v2.Folder.addChats
	 */
	public function addChatsAction(
		\Bitrix\Im\V2\Folder\Folder $folder,
		FolderChatService $folderChatService,
		DialogChatIdResolver $resolver,
		CurrentUser $user,
		array $chatIds = [],
		array $dialogIds = [],
	): ?array
	{
		if (FolderLimits::exceedsChatComposition($chatIds, $dialogIds))
		{
			$this->addError(new Error(
				'Folder chat composition exceeds the per-folder limit.',
				FolderError::FOLDER_CHATS_LIMIT_EXCEEDED,
			));

			return null;
		}

		$composition = $resolver->resolve($chatIds, $dialogIds, (int)$user->getId());

		$result = $folderChatService->addChats($folder, $composition->values);
		if (!$result->isSuccess())
		{
			$this->addErrors($result->getErrors());

			return null;
		}

		return ['result' => true];
	}

	/**
	 * @restMethod im.v2.Folder.deleteChats
	 */
	public function deleteChatsAction(
		\Bitrix\Im\V2\Folder\Folder $folder,
		FolderChatService $folderChatService,
		DialogChatIdResolver $resolver,
		CurrentUser $user,
		array $chatIds = [],
		array $dialogIds = [],
	): ?array
	{
		// Removal must not create chats: resolving a user dialogId here only needs to match
		// existing membership, so creating a private chat would be a pointless side effect.
		$composition = $resolver->resolve($chatIds, $dialogIds, (int)$user->getId(), createMissing: false);

		$result = $folderChatService->deleteChats($folder, $composition->values);
		if (!$result->isSuccess())
		{
			$this->addErrors($result->getErrors());

			return null;
		}

		return ['result' => true];
	}

	/**
	 * @restMethod im.v2.Folder.setChatFolders
	 */
	public function setChatFoldersAction(
		\Bitrix\Im\V2\Chat $chat,
		FolderChatService $folderChatService,
		CurrentUser $user,
		array $folderIds = [],
	): ?array
	{
		$result = $folderChatService->setChatFolders(
			(int)$user->getId(),
			$chat->getChatId(),
			Normalizer::toUniquePositiveIntegers($folderIds)
		);
		if (!$result->isSuccess())
		{
			$this->addErrors($result->getErrors());

			return null;
		}

		return ['result' => true];
	}

	/**
	 * The answer carries two named collections instead of one entity, so it goes out flat -
	 * an entity wrapper would only hide one of them.
	 *
	 * @restMethod im.v2.Folder.getSources
	 */
	public function getSourcesAction(
		\Bitrix\Im\V2\Folder\Folder $folder,
		FolderSourceService $folderSourceService,
	): ?array
	{
		$result = $folderSourceService->getSources($folder);
		if (!$result->isSuccess())
		{
			$this->addErrors($result->getErrors());

			return null;
		}

		return $result->getSourceList()?->toRestFormat();
	}

	/**
	 * The default of `$sourceCodes` is load bearing: the form transport of the clients does not tell
	 * an empty array from a missing key, so "every source switched off" reaches us as a request
	 * without the parameter at all. Absent means the empty set (API-02).
	 *
	 * @restMethod im.v2.Folder.updateSources
	 */
	public function updateSourcesAction(
		\Bitrix\Im\V2\Folder\Folder $folder,
		FolderSourceService $folderSourceService,
		array $sourceCodes = [],
	): ?array
	{
		$result = $folderSourceService->updateSources(
			$folder,
			$this->normalizeSourceCodes($sourceCodes),
		);

		// Before the fork of the answer: every outcome reachable here is a submit of the screen and
		// is reported, the refusal included. The owner is taken from the folder and not from the
		// current user for the reason the write path names - a pair passed in can disagree.
		(new FolderAnalytics((int)$folder->getUserId()))->addSubmitAllSettings(
			$result->getDisabledSourceCodes(),
			$result->getError()?->getCode(),
		);

		if (!$result->isSuccess())
		{
			$this->addErrors($result->getErrors());

			return null;
		}

		return ['sourceFolders' => $result->getSourceFolders()];
	}

	/**
	 * Source codes as the service takes them: unique non-empty strings. Deliberately nothing
	 * smarter - which of the codes are real sources is decided by the canonical registry inside
	 * the service, and a code it does not know is dropped there without an error (API-02).
	 *
	 * @return string[]
	 */
	private function normalizeSourceCodes(array $sourceCodes): array
	{
		$normalized = [];
		foreach ($sourceCodes as $code)
		{
			if (!is_scalar($code))
			{
				continue;
			}

			$code = (string)$code;
			if ($code !== '')
			{
				$normalized[$code] = $code;
			}
		}

		return array_values($normalized);
	}

	/**
	 * @param array<int, string>|null $dialogIdMap the resolution the operation built its pushes with
	 */
	private function toFolderListRestFormat(?FolderCollection $folders, ?array $dialogIdMap): ?array
	{
		if ($folders === null)
		{
			return null;
		}

		return (new RestAdapter($folders))->toRestFormat(['dialogIdMap' => $dialogIdMap]);
	}
}
