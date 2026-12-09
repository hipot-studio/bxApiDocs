<?php

declare(strict_types=1);

namespace Bitrix\Tasks\Control\Group;

use Bitrix\Tasks\Control\Task;
use Bitrix\Tasks\Internals\Task\EventGuid;

class TaskControlFactory
{
	private const EVENT_GUID_KEY = 'META::EVENT_GUID';

	private string $eventGuid;

	public function __construct(?string $eventGuid = null)
	{
		$this->eventGuid = EventGuid::normalizeOrGenerate($eventGuid);
	}

	public static function createFromActionData(array $data): self
	{
		$eventGuid = $data[self::EVENT_GUID_KEY] ?? null;

		return new self(is_string($eventGuid) ? $eventGuid : null);
	}

	public function create(int $userId): Task
	{
		return (new Task($userId))
			->setEventGuid($this->eventGuid)
			->setByPassParams([
				self::EVENT_GUID_KEY => $this->eventGuid,
			])
		;
	}

	public function getEventGuid(): string
	{
		return $this->eventGuid;
	}
}
