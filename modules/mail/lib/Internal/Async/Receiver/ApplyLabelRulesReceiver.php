<?php

declare(strict_types=1);

namespace Bitrix\Mail\Internal\Async\Receiver;

use Bitrix\Mail\Internal\Async\Message\ApplyLabelRulesMessage;
use Bitrix\Mail\Internal\Service\Label\LabelCountersService;
use Bitrix\Mail\Internal\Service\Label\LabelService;
use Bitrix\Mail\Internal\Service\Label\MessageNotLinkedException;
use Bitrix\Mail\Internal\Service\Label\RuleApplier;
use Bitrix\Main\Messenger\Entity\MessageInterface;
use Bitrix\Main\Messenger\Entity\MessageBox;
use Bitrix\Main\Messenger\Internals\Exception\Receiver\NoLoggableException;
use Bitrix\Main\Messenger\Internals\Exception\Receiver\UnprocessableMessageException;
use Bitrix\Main\Messenger\Receiver\AbstractReceiver;

class ApplyLabelRulesReceiver extends AbstractReceiver
{
	private ?RuleApplier $applier = null;
	private ?LabelService $batchLabelService = null;
	private bool $deferAcknowledgements = false;
	/** @var MessageBox[] */
	private array $pendingAcknowledgements = [];

	/**
	 * The ServiceLocator reuses this receiver across runs. Only counters are deferred for one bounded
	 * batch; each job still reads the current message, generation, readers and rules. Acknowledgements
	 * follow the counter flush so an interrupted batch can be retried authoritatively.
	 */
	public function run(): void
	{
		$labelService = $this->createLabelService();
		$labelService->beginRuleCounterBatch();
		$this->batchLabelService = $labelService;
		$this->applier = new RuleApplier(null, $labelService);
		$this->deferAcknowledgements = true;
		$this->pendingAcknowledgements = [];

		try
		{
			try
			{
				parent::run();
				$labelService->flushRuleCounterBatch();
			}
			catch (\Throwable $exception)
			{
				foreach ($this->pendingAcknowledgements as $messageBox)
				{
					parent::reject($messageBox);
				}

				throw $exception;
			}

			foreach ($this->pendingAcknowledgements as $messageBox)
			{
				parent::ack($messageBox);
			}
		}
		finally
		{
			if (PHP_SAPI === 'cli')
			{
				(new LabelCountersService())->flushPendingPushes();
			}
			$this->applier = null;
			$this->batchLabelService = null;
			$this->deferAcknowledgements = false;
			$this->pendingAcknowledgements = [];
		}
	}

	protected function ack(MessageBox $messageBox): void
	{
		if ($this->deferAcknowledgements)
		{
			$this->pendingAcknowledgements[] = $messageBox;

			return;
		}

		parent::ack($messageBox);
	}

	protected function createLabelService(): LabelService
	{
		return new LabelService();
	}

	protected function process(MessageInterface $message): void
	{
		if (!$message instanceof ApplyLabelRulesMessage)
		{
			throw new UnprocessableMessageException($message);
		}

		try
		{
			$this->batchLabelService?->includeMessageInRuleCounterBatch($message->mailboxId, $message->messageId);
			$this->getApplier()->apply(
				$message->mailboxId,
				$message->messageId,
				$message->maxRuleId,
				$message->ruleIds,
				$message->ruleVersions,
				$message->ruleGeneration,
			);
		}
		catch (MessageNotLinkedException $exception)
		{
			// What the queue makes of it: another attempt, and no line in the log. The tick links the
			// copy right after storing the message, so the message is normally there by the next one,
			// and the ttl of the queue message keeps the attempts of a copy that never arrives finite.
			throw new NoLoggableException($exception->getMessage(), previous: $exception);
		}
	}

	private function getApplier(): RuleApplier
	{
		return $this->applier ??= new RuleApplier();
	}
}
