<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Public\Service\TestRun\Dto;

/**
 * A task the process of a test run waits for. The owner of the run answers his own inline task by its buttons;
 * a task of other test executors names who it waits for and is not answered from the run.
 *
 * @phpstan-type Button array{NAME: string, VALUE: string, TEXT: string, TARGET_USER_STATUS: int, STYLE: ?string}
 */
final class PendingTask
{
	/** @var list<Button> the controls of the standard answer, without the fields of the task form */
	public readonly array $buttons;

	/**
	 * @param string|null $blockId The block of the canvas that created the task; null for an action inside a block
	 * @param array[] $buttons The buttons of the task controls; only the keys of the answer are kept
	 * @param string[] $waitingUserNames The first executors the task of another test user waits for
	 * @param int $waitingUserCount All the executors the task of another test user waits for; 0 for an own task
	 */
	public function __construct(
		public readonly int $taskId,
		public readonly ?string $blockId,
		public readonly string $title,
		public readonly bool $isInline,
		public readonly bool $isOwnTask,
		array $buttons = [],
		public readonly array $waitingUserNames = [],
		public readonly int $waitingUserCount = 0,
	)
	{
		$this->buttons = array_map(self::buttonOf(...), array_values(array_filter($buttons, 'is_array')));
	}

	public function toArray(): array
	{
		return [
			'taskId' => $this->taskId,
			'blockId' => $this->blockId,
			'title' => $this->title,
			'isInline' => $this->isInline,
			'isOwnTask' => $this->isOwnTask,
			'buttons' => $this->buttons,
			'waitingUserNames' => $this->waitingUserNames,
			'waitingUserCount' => $this->waitingUserCount,
		];
	}

	/** @return Button */
	private static function buttonOf(array $control): array
	{
		$style = $control['STYLE'] ?? null;

		return [
			'NAME' => (string)($control['NAME'] ?? ''),
			'VALUE' => (string)($control['VALUE'] ?? ''),
			'TEXT' => (string)($control['TEXT'] ?? ''),
			'TARGET_USER_STATUS' => (int)($control['TARGET_USER_STATUS'] ?? 0),
			'STYLE' => is_string($style) ? $style : null,
		];
	}
}
