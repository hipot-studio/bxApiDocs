<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Entity\Activity\TaskNode;

/**
 * The meaning of a button, given by its colour (ADR §3): green says yes, red says no, white says cancel.
 *
 * The meaning is all the legacy channels know of an answer - the status of the executor, the final status of
 * the task, the continuation of a chain - so several buttons may share one; the button itself is told apart
 * by its id. The wire values of CBPTaskUserStatus and CBPTaskStatus are declared here as plain ints to keep
 * the entity layer independent of the legacy global classes, and a unit test asserts both sides stay in step.
 */
enum ButtonDecision: string
{
	case Yes = 'yes';
	case No = 'no';
	case Cancel = 'cancel';

	public static function fromStyle(ButtonStyle $style): self
	{
		return match ($style)
		{
			ButtonStyle::Success => self::Yes,
			ButtonStyle::Danger => self::No,
			ButtonStyle::LightBorder => self::Cancel,
		};
	}

	/**
	 * The status of the executor's answer: CBPTaskUserStatus::Yes, ::No or ::Cancel.
	 */
	public function userStatus(): int
	{
		return match ($this)
		{
			self::Yes => 1,
			self::No => 2,
			self::Cancel => 4,
		};
	}

	/**
	 * The final status of a task closed by this answer: CBPTaskStatus::CompleteYes, ::CompleteNo or
	 * ::CompleteCancel.
	 */
	public function taskStatus(): int
	{
		return match ($this)
		{
			self::Yes => 1,
			self::No => 2,
			self::Cancel => 5,
		};
	}
}
