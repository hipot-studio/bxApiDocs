<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\ProcessControl;

use Bitrix\Bizproc\Public\Activity\Trigger\ContextFields\ProcessCompletedTrigger;
use Bitrix\Bizproc\Public\Activity\Trigger\ContextFields\ProcessErrorTrigger;
use Bitrix\Bizproc\Public\Activity\Trigger\ContextFields\ProcessPublishedTrigger;
use Bitrix\Bizproc\Public\Activity\Trigger\ContextFields\ProcessRunTooLongTrigger;
use Bitrix\Bizproc\Public\Activity\Trigger\ContextFields\ProcessStartedTrigger;
use Bitrix\Bizproc\Public\Activity\Trigger\ContextFields\ProcessStallTrigger;
use Bitrix\Bizproc\Public\Activity\Trigger\ContextFields\ProcessStoppedTrigger;
use Bitrix\Bizproc\Public\Activity\Trigger\ContextFields\ProcessTaskUnansweredTrigger;
use Bitrix\Bizproc\Public\Entity\ProcessControl\ProcessControlEventKind;

/**
 * The process control trigger nodes by their type and the kind of event each of them reacts to.
 * A task bringing a node adds its row here; the kinds are declared by the enum all at once. The kind of a row is
 * the one the node itself names
 * ({@see \Bitrix\Bizproc\Public\Activity\Trigger\ProcessControl\BaseProcessControlTrigger::getEventKind()}).
 */
final class ProcessControlTriggerCatalog
{
	/** @var array<string, ProcessControlEventKind> */
	public const TRIGGERS = [
		ProcessErrorTrigger::TYPE => ProcessControlEventKind::RunFaulted,
		ProcessStoppedTrigger::TYPE => ProcessControlEventKind::RunFinished,
		ProcessCompletedTrigger::TYPE => ProcessControlEventKind::RunFinished,
		ProcessPublishedTrigger::TYPE => ProcessControlEventKind::TemplatePublished,
		ProcessStartedTrigger::TYPE => ProcessControlEventKind::RunStarted,
		ProcessStallTrigger::TYPE => ProcessControlEventKind::RunStalled,
		ProcessRunTooLongTrigger::TYPE => ProcessControlEventKind::RunTooLong,
		ProcessTaskUnansweredTrigger::TYPE => ProcessControlEventKind::TaskUnanswered,
	];

	public static function getKind(string $type): ?ProcessControlEventKind
	{
		return self::TRIGGERS[$type] ?? null;
	}
}
