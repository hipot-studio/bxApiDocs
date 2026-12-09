<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Entity\Activity\TaskNode;

use Bitrix\Main\Type\Contract\Arrayable;

/**
 * The whole configuration of the task node (DTO-01) as one typed value.
 *
 * toArray() returns the activity properties in their wire shape, so the round trip
 * properties -> Configuration -> properties keeps what the settings panel saved. Parsing and
 * validation live in CBPTaskNode::validateAndParseConfig(): only a valid configuration becomes an
 * instance of this class.
 */
final readonly class Configuration implements Arrayable
{
	/**
	 * Wire values of CBPTaskDelegationType available in the settings panel: subordinates, all
	 * employees, delegation forbidden. ExactlyNone (3) is not a public type and is not offered.
	 */
	public const ALLOWED_DELEGATION_TYPES = [0, 1, 2];

	public function __construct(
		public string $taskName,
		/** @var list<string> */
		public array $users,
		public ButtonCollection $buttons,
		public CompletionRule $completionRule = CompletionRule::Any,
		public FieldsMode $fieldsMode = FieldsMode::None,
		public ?ResponseFieldCollection $responseFields = null,
		public string $taskDescription = '',
		public int $delegationType = 0,
		public bool $deadlineEnabled = false,
		public ?Deadline $deadline = null,
		public ?OverdueAction $overdueAction = null,
		public ?ReminderPlan $reminders = null,
		public bool $sequential = false,
		/** @var list<string> steps of the chain in the wire shape of C1, one string per step */
		public array $chainSource = [],
		public ?ChainRules $chainRules = null,
	) {}

	public function toArray(): array
	{
		return [
			'TaskName' => $this->taskName,
			'TaskDescription' => $this->taskDescription,
			'Users' => $this->users,
			'Sequential' => $this->sequential,
			'ChainSource' => $this->chainSource,
			'ChainRules' => $this->chainRules?->toArray(),
			'CompletionRule' => $this->completionRule->value,
			'Buttons' => $this->buttons->toArray(),
			'FieldsMode' => $this->fieldsMode->value,
			'ResponseFields' => $this->responseFields?->toArray() ?? [],
			'DelegationType' => $this->delegationType,
			'DeadlineEnabled' => $this->deadlineEnabled,
			'Deadline' => $this->deadline?->toArray(),
			'OverdueAction' => $this->overdueAction?->toArray(),
			'Reminders' => $this->reminders?->toArray() ?? [],
		];
	}
}
