<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Public\Service\WorkflowTemplate;

use Bitrix\Bizproc\Internal\Service\ProcessControl\SubscriptionRegistry;
use Bitrix\Bizproc\Public\Activity\Trigger\ContextFields\ProcessPublishedTrigger;
use Bitrix\Bizproc\Public\Entity\ProcessControl\ProcessControlEvent;
use Bitrix\Bizproc\Public\Entity\ProcessControl\ProcessControlEventKind;
use Bitrix\Bizproc\Public\Entity\WorkflowTemplate\TemplatePublication;
use Bitrix\Bizproc\Public\Event\WorkflowTemplate\WorkflowTemplatePublishedEvent;
use Bitrix\Bizproc\Public\Service\ProcessControl\ProcessControlEventService;
use Bitrix\Main\Application;
use Bitrix\Main\Diag\ExceptionHandlerLog;

/**
 * Tells about a committed publication of the common version of a template: the subscribers of the core first,
 * then the process control nodes. The owner of the transaction of the publication calls it once the transaction
 * is committed and the caches of the template are dropped. Whatever a step throws is logged and never reaches the
 * publication, and the next step is made anyway.
 */
class TemplatePublicationNotifier
{
	public function notify(TemplatePublication $publication): void
	{
		$this->sendEvent($publication);
		if ($publication->registryTouched)
		{
			$this->invalidateSubscriptions();
		}
		$this->dispatch($publication);
	}

	private function sendEvent(TemplatePublication $publication): void
	{
		try
		{
			(new WorkflowTemplatePublishedEvent($publication))->send();
		}
		catch (\Throwable $exception)
		{
			self::log($exception);
		}
	}

	/**
	 * The registry was dropped inside the transaction of the write, and a parallel hit may have cached the rows
	 * before the commit: a node added by this very publication must be heard by it. A write that did not drop it
	 * changed no row of a process control node, and the cache is kept.
	 */
	private function invalidateSubscriptions(): void
	{
		try
		{
			SubscriptionRegistry::invalidate();
		}
		catch (\Throwable $exception)
		{
			self::log($exception);
		}
	}

	private function dispatch(TemplatePublication $publication): void
	{
		try
		{
			(new ProcessControlEventService())->dispatch(
				new ProcessControlEvent(
					kind: ProcessControlEventKind::TemplatePublished,
					sourceTemplateId: $publication->templateId,
					run: null,
					payload: [ProcessPublishedTrigger::PAYLOAD_PUBLICATION => $publication->toArray()],
					occurredAt: $publication->publishedAt,
				),
			);
		}
		catch (\Throwable $exception)
		{
			self::log($exception);
		}
	}

	private static function log(\Throwable $exception): void
	{
		try
		{
			Application::getInstance()->getExceptionHandler()->writeToLog(
				$exception,
				ExceptionHandlerLog::CAUGHT_EXCEPTION,
			);
		}
		catch (\Throwable)
		{
			// the log is best effort: the publication is committed whatever happens to it
		}
	}
}
