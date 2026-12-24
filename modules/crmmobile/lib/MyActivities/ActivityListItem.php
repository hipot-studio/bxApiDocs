<?php

declare(strict_types=1);

namespace Bitrix\CrmMobile\MyActivities;

use Bitrix\Main\Type\Contract\Arrayable;

/**
 * An activity as the JN list shows it. Values are plain: the client renders them as native text.
 */
final readonly class ActivityListItem implements Arrayable
{
	/**
	 * @param array{typeId: int, id: int, title: string}|null $owner null when the owner is unavailable
	 */
	public function __construct(
		public int $id,
		public int $typeId,
		public string $providerId,
		public int $direction,
		public string $subject,
		public string $title,
		public ?int $deadline,
		public bool $isImportant,
		public bool $isCompleted,
		public ?int $taskId,
		public ?array $owner,
	)
	{
	}

	/**
	 * @return array{
	 *     id: int,
	 *     typeId: int,
	 *     providerId: string,
	 *     direction: int,
	 *     subject: string,
	 *     title: string,
	 *     deadline: ?int,
	 *     isImportant: bool,
	 *     isCompleted: bool,
	 *     taskId: ?int,
	 *     owner: array{typeId: int, id: int, title: string}|null,
	 * }
	 */
	public function toArray(): array
	{
		return [
			'id' => $this->id,
			'typeId' => $this->typeId,
			'providerId' => $this->providerId,
			'direction' => $this->direction,
			'subject' => $this->subject,
			'title' => $this->title,
			'deadline' => $this->deadline,
			'isImportant' => $this->isImportant,
			'isCompleted' => $this->isCompleted,
			'taskId' => $this->taskId,
			'owner' => $this->owner,
		];
	}
}
