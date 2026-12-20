<?php
declare(strict_types=1);

namespace Bitrix\Disk\Realtime\Events;

use Bitrix\Disk\Internal\Service\MarkdownEditor\SessionService;
use Bitrix\Disk\Realtime;
use Bitrix\Disk\Realtime\Tags\MarkdownObjectTag;

/**
 * A light signal of the markdown page: it names the object, never its name, content or editor.
 */
final class MarkdownObjectEvent extends Realtime\Event
{
	public const COMMAND_CONTENT_UPDATED = 'markdownContentUpdated';

	private function __construct(
		private readonly int $objectId,
		string $category,
		array $data
	)
	{
		parent::__construct($category, $data);
	}

	public static function contentUpdated(int $objectId, int $updatedBy): self
	{
		return new self(
			$objectId,
			self::COMMAND_CONTENT_UPDATED,
			['objectId' => $objectId, 'updatedBy' => $updatedBy],
		);
	}

	public static function released(int $objectId): self
	{
		return new self($objectId, SessionService::PULL_COMMAND_RELEASED, ['objectId' => $objectId]);
	}

	public function sendToTag(): void
	{
		$this->send([new MarkdownObjectTag($this->objectId)]);
	}
}
