<?php
declare(strict_types=1);

namespace Bitrix\Disk\Realtime\Tags;

use Bitrix\Main\Loader;
use CPullWatch;

/**
 * The tag of the markdown page: it carries only light signals that name no content, so the right to
 * listen to it is no right to read; the page asks the server for the content itself.
 */
final class MarkdownObjectTag extends Tag
{
	public function __construct(private readonly int $objectId)
	{
	}

	public function getObjectId(): int
	{
		return $this->objectId;
	}

	public function getName(): string
	{
		return "disk_md_object_{$this->getObjectId()}";
	}

	/**
	 * Lets the user hear the light signals of the object at once; the client keeps the watch alive.
	 */
	public function subscribe(int $userId): void
	{
		if ($userId > 0 && Loader::includeModule('pull'))
		{
			CPullWatch::Add($userId, $this->getName(), true);
		}
	}

	/**
	 * Moves the expiry of the existing watch at once, which Add leaves to the end of the hit; makes it anew if
	 * it has gone out.
	 */
	public function renew(int $userId): void
	{
		if ($userId > 0 && Loader::includeModule('pull') && !CPullWatch::Extend($userId, $this->getName()))
		{
			// Delete drops the cached list of watches, which may still hold the gone row and turn Add into an update.
			CPullWatch::Delete($userId, $this->getName());
			CPullWatch::Add($userId, $this->getName(), true);
		}
	}

	public function unsubscribe(int $userId): void
	{
		if ($userId > 0 && Loader::includeModule('pull'))
		{
			CPullWatch::Delete($userId, $this->getName());
		}
	}
}
