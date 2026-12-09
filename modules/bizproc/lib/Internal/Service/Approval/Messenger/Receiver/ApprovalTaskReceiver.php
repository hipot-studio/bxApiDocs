<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\Approval\Messenger\Receiver;

use Bitrix\Bizproc\Internal\Service\Approval\StageRunner;
use Bitrix\Main\Messenger\Entity\MessageInterface;
use Bitrix\Main\Messenger\Internals\Exception\Receiver\UnprocessableMessageException;
use Bitrix\Main\Messenger\Receiver\AbstractReceiver;

/**
 * The receiver of the queue of the automatic approval: it says which stage a message belongs to and
 * nothing more.
 *
 * Three kinds of message travel by this queue - a task handed to the automation, the continuation of a
 * run whose question got its answer, and the deadline of a run that never did - and all three are stages
 * of the same analysis ({@see StageRunner}). A message of any other class belongs to nobody here and is
 * rejected.
 *
 * A message is handled once. Nothing that can go wrong inside a stage leaves it, so the broker
 * acknowledges the message instead of bringing it back: an approval is irreversible, and a failed stage
 * leaves the task with the person it belongs to.
 *
 * Every message gets a stage of its own. The receiver is one per process, and a process may be a worker
 * of the queue living for days, while a stage remembers what it read - the subordination and the rights of
 * a head, the switches of the employees. What the stage of one task remembered must not decide the next
 * one: a head who lost an employee or an employee who switched the automation off in between is read anew.
 */
class ApprovalTaskReceiver extends AbstractReceiver
{
	protected function process(MessageInterface $message): void
	{
		if (!StageRunner::handles($message))
		{
			throw new UnprocessableMessageException($message);
		}

		$this->createStages()->run($message);
	}

	protected function createStages(): StageRunner
	{
		return new StageRunner();
	}
}
