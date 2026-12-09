<?php

declare(strict_types=1);

namespace Bitrix\Tasks\V2\Internal\Entity\Task;

use Bitrix\Main\Validation\Rule\PositiveNumber;
use Bitrix\Tasks\V2\Internal\Entity\AbstractEntity;
use Bitrix\Tasks\V2\Internal\Entity\Task\Reminder\Recipient;
use Bitrix\Tasks\V2\Internal\Entity\Task\Reminder\RemindBy;
use Bitrix\Tasks\V2\Internal\Entity\Task\Reminder\RemindVia;
use Bitrix\Tasks\V2\Internal\Entity\Trait\MapTypeTrait;

class Reminder extends AbstractEntity
{
	use MapTypeTrait;

	public function __construct(
		public readonly ?int $id = null,
		#[PositiveNumber]
		public readonly ?int $userId = null,
		#[PositiveNumber]
		public readonly ?int $taskId = null,
		// #[PositiveNumber]
		public readonly ?int $nextRemindTs = null,
		public readonly ?RemindBy $remindBy = null,
		public readonly ?RemindVia $remindVia = null,
		public readonly ?Recipient $recipient = null,
		/** @var Recipient[]|null */
		public readonly ?array $recipients = null,
		public readonly ?array $rrule = null,
		public readonly ?int $before = null,
		public readonly ?array $recurrence = null,
		public readonly ?array $series = null,
		public readonly ?array $seriesState = null,
		public readonly ?string $compatibilityMode = null,
	)
	{

	}

	public function getId(): ?int
	{
		return $this->id;
	}

	public function cloneWith(array $props): static
	{
		return static::mapFromArray([
			...$this->toArray(),
			'seriesState' => $this->seriesState,
			...$props,
		]);
	}

	public static function mapFromArray(array $props): static
	{
		return new static(
			id: static::mapInteger($props, 'id'),
			userId: static::mapInteger($props, 'userId'),
			taskId: static::mapInteger($props, 'taskId'),
			nextRemindTs: static::mapInteger($props, 'nextRemindTs'),
			remindBy: static::mapBackedEnum($props, 'remindBy', RemindBy::class),
			remindVia: static::mapBackedEnum($props, 'remindVia', RemindVia::class),
			recipient: static::mapBackedEnum($props, 'recipient', Recipient::class),
			recipients: static::mapRecipients($props),
			rrule: static::mapArray($props, 'rrule'),
			before: static::mapInteger($props, 'before'),
			recurrence: static::mapArray($props, 'recurrence'),
			series: static::mapArray($props, 'series'),
			seriesState: static::mapArray($props, 'seriesState'),
			compatibilityMode: static::mapString($props, 'compatibilityMode'),
		);
	}

	public function toArray(): array
	{
		return [
			'id' => $this->id,
			'userId' => $this->userId,
			'taskId' => $this->taskId,
			'nextRemindTs' => $this->nextRemindTs,
			'remindBy' => $this->remindBy?->value,
			'remindVia' => $this->remindVia?->value,
			'recipient' => $this->recipient?->value,
			'recipients' => $this->recipients === null
				? null
				: array_map(static fn (Recipient $recipient): string => $recipient->value, $this->recipients),
			'rrule' => $this->rrule,
			'before' => $this->before,
			'recurrence' => $this->recurrence,
			'series' => $this->series,
			'compatibilityMode' => $this->compatibilityMode,
		];
	}

	private static function mapRecipients(array $props): ?array
	{
		if (!array_key_exists('recipients', $props) || $props['recipients'] === null)
		{
			return null;
		}

		$recipients = [];
		foreach ((array)$props['recipients'] as $recipient)
		{
			$recipient = $recipient instanceof Recipient ? $recipient : Recipient::tryFrom((string)$recipient);
			if ($recipient !== null)
			{
				$recipients[$recipient->value] = $recipient;
			}
		}

		return array_values($recipients);
	}
}
