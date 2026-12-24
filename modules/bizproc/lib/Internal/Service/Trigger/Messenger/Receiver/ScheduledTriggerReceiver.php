<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\Trigger\Messenger\Receiver;

use Bitrix\Bizproc\Internal\Service\Trigger\Messenger\Entity\ScheduledTriggerMessage;
use Bitrix\Bizproc\Internal\Service\Trigger\Schedule\ScheduleSpreadAllocator;
use Bitrix\Bizproc\Internal\Service\Trigger\Schedule\ScheduleSyncService;
use Bitrix\Bizproc\Starter\Enum\Scenario;
use Bitrix\Bizproc\Starter\Starter;
use Bitrix\Main\Messenger\Entity\MessageInterface;
use Bitrix\Main\Messenger\Internals\Exception\Receiver\RecoverableMessageException;
use Bitrix\Main\Messenger\Internals\Exception\Receiver\UnprocessableMessageException;
use Bitrix\Main\Messenger\Receiver\AbstractReceiver;

class ScheduledTriggerReceiver extends AbstractReceiver
{
	public function __construct(
		private readonly ScheduleSpreadAllocator $spreadAllocator = new ScheduleSpreadAllocator(),
	)
	{
	}

	/**
	 * @param ScheduledTriggerMessage $message
	 */
	protected function process(MessageInterface $message): void
	{
		if (($message instanceof ScheduledTriggerMessage) === false)
		{
			throw new UnprocessableMessageException($message);
		}

		if ($message->spreadSlot === null)
		{
			$this->startWorkflow($message);

			return;
		}

		$admission = $this->spreadAllocator->admit();
		if ($admission->startingId === null)
		{
			$this->putOff($message, $admission->delay);

			return;
		}

		try
		{
			$this->startWorkflow($message);
		}
		finally
		{
			$this->completeSpreadStart($admission->startingId);
		}
	}

	protected function startWorkflow(ScheduledTriggerMessage $message): void
	{
		Starter::getByScenario(Scenario::onEvent)
			->setTemplateIds([$message->templateId])
			->addEvent(
				ScheduleSyncService::TRIGGER_TYPE,
				[],
				[
					'triggerName' => $message->triggerName,
					'scheduledAt' => $message->scheduledAt,
				],
			)
			->start()
		;
	}

	/**
	 * A failure to record the end of a start leaves the lease to run out by itself. It must not fail the message:
	 * the queue would hand a message already started out again.
	 */
	private function completeSpreadStart(string $startingId): void
	{
		try
		{
			$this->spreadAllocator->completeStart($startingId);
		}
		catch (\Throwable)
		{
		}
	}

	/**
	 * Hands the message back to the queue in its own record till the step is over. A copy sent instead would be
	 * a second record next to this one, and both would start if the worker stopped before this one was acknowledged.
	 */
	protected function putOff(ScheduledTriggerMessage $message, int $delay): void
	{
		throw new RecoverableMessageException('The spread start waits for the step', retryDelay: $delay);
	}
}
