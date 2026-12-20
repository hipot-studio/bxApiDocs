<?php

declare(strict_types=1);

namespace Bitrix\Disk\Internal\Service\MarkdownEditor;

use Bitrix\Disk\Document\DocumentEditorUser;
use Bitrix\Disk\File;
use Bitrix\Disk\Realtime\Tags\MarkdownObjectTag;

/**
 * Keeps the watch of the light signals of a Markdown file alive for whoever may read it now, and takes it away
 * from whoever may not any more: the page asks for it periodically instead of extending the watch blindly.
 *
 * The right is the one to read the real file, the unified link taken into account as {@see AccessResolver} does.
 * A guest of a public link never watches the tag.
 */
class WatchService
{
	/**
	 * The watch asked by the id the page names. A file that is gone takes the watch of its tag away: the row of
	 * one's own watch is safe to delete without any right.
	 *
	 * @return bool Whether the user watches the file now.
	 */
	public function watchById(int $fileId, int $userId, ?string $uniqueCode = null): bool
	{
		$file = $fileId > 0 ? File::loadById($fileId) : null;
		if (!$file instanceof File)
		{
			if ($fileId > 0 && !$this->isGuest($userId))
			{
				(new MarkdownObjectTag($fileId))->unsubscribe($userId);
			}

			return false;
		}

		return $this->watch($file, $userId, $uniqueCode);
	}

	/**
	 * @return bool Whether the user watches the file now.
	 */
	public function watch(File $file, int $userId, ?string $uniqueCode = null): bool
	{
		if ($this->isGuest($userId))
		{
			return false;
		}

		$tag = new MarkdownObjectTag((int)$file->getRealObjectId());
		if (!$this->canRead($file, $userId, $uniqueCode))
		{
			$tag->unsubscribe($userId);

			return false;
		}

		$tag->renew($userId);

		return true;
	}

	protected function canRead(File $file, int $userId, ?string $uniqueCode): bool
	{
		$realFile = $file->getRealObject();
		if (!$realFile instanceof File || $realFile->isDeleted())
		{
			return false;
		}

		$securityContext = (new AccessResolver())->getSecurityContext($realFile, $userId, $uniqueCode);

		return $securityContext !== null && $realFile->canRead($securityContext);
	}

	/**
	 * A guest is nobody or the current user of the session being a guest of the document editor: the latter is
	 * judged by the session, not by the id passed.
	 */
	protected function isGuest(int $userId): bool
	{
		if ($userId <= 0)
		{
			return true;
		}

		// The check reads the global user, which a hit outside the page (a CLI, an agent) may have none of.
		return ($GLOBALS['USER'] ?? null) instanceof \CUser && DocumentEditorUser::isCurrentUserDocumentEditor();
	}
}
