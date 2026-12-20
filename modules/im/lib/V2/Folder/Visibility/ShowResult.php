<?php
declare(strict_types=1);

namespace Bitrix\Im\V2\Folder\Visibility;

use Bitrix\Im\V2\Folder\FolderCollection;
use Bitrix\Im\V2\Result;

/**
 * Result of {@see FolderVisibilityService::show}: every folder available to the user once the folder
 * is back, in the order the server keeps them in - the answer of the operation as it is published
 * (DTO-03), the same shape {@see HideResult} carries.
 *
 * The whole set and not the folder that came back: the clients apply it as a snapshot of their
 * collection, and the order every folder rides with is what puts the returned one back where it
 * stood.
 *
 * Carries no list of sources, unlike its pair: the show switches none - the source the hide
 * switched on to keep the chats of the section reachable stays on, and the user decides about it on
 * the composition screen.
 *
 * @extends Result<FolderCollection>
 */
class ShowResult extends Result
{
	/** @var array<int, string>|null chatId => dialogId the push of the operation was built with */
	private ?array $dialogIdMap = null;

	public function setFolders(FolderCollection $folders): self
	{
		$this->setResult($folders);

		return $this;
	}

	public function getFolders(): ?FolderCollection
	{
		return $this->getResult();
	}

	/**
	 * The resolution of the dialog ids of {@see self::getFolders()} the operation has already paid
	 * for, so the answer is serialized without resolving them a second time.
	 *
	 * @param array<int, string>|null $dialogIdMap see {@see FolderCollection::buildDialogIdMap}
	 */
	public function setDialogIdMap(?array $dialogIdMap): self
	{
		$this->dialogIdMap = $dialogIdMap;

		return $this;
	}

	/**
	 * @return array<int, string>|null
	 */
	public function getDialogIdMap(): ?array
	{
		return $this->dialogIdMap;
	}
}
