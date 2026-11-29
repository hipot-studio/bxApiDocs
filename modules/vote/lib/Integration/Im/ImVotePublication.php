<?php

namespace Bitrix\Vote\Integration\Im;

use Bitrix\Main\Application;
use Bitrix\Main\Diag\ExceptionHandlerLog;
use Bitrix\Main\Type\DateTime;
use Bitrix\Vote\Attachment\ImMessageConnector;
use Bitrix\Vote\AttachTable;
use Bitrix\Vote\Integration\Im\Autoclose\PollAutocloseService;
use Bitrix\Vote\Integration\Pull\VoteChangesSender;
use Bitrix\Vote\Vote;

/**
 * The outcome of one chat poll publication: without a message the poll and the reservation are removed,
 * with a message the publication is finished, with an unknown outcome the poll is kept.
 */
class ImVotePublication
{
	private int $voteId = 0;
	private ?DateTime $deadline = null;
	private bool $compensated = false;
	private bool $kept = false;
	private bool $finished = false;

	public function __construct(
		private readonly ImVoteTemplateClaim $claim,
		private readonly int $ownerUserId,
	)
	{
	}

	/**
	 * Remembers the poll saved for the publication.
	 *
	 * @param int $voteId
	 * @param DateTime|null $deadline
	 * @return void
	 */
	public function setVote(int $voteId, ?DateTime $deadline): void
	{
		$this->voteId = $voteId;
		$this->deadline = $deadline;
	}

	/**
	 * Finds the message of the publication after CIMMessenger::Add has thrown.
	 *
	 * @return int|null
	 */
	public function resolveMessageId(): ?int
	{
		try
		{
			if ($this->claim->isTracked())
			{
				return $this->claim->getMessageId();
			}

			return $this->findAttachedMessageId();
		}
		catch (\Throwable $exception)
		{
			$this->writeToLog($exception);

			return null;
		}
	}

	/**
	 * Keeps the poll when CIMMessenger::Add has thrown and its message is not found without a tracked reservation:
	 * im saves the message before its handlers, so a missing attachment does not prove a missing message.
	 *
	 * @param \Throwable $exception the failure of CIMMessenger::Add
	 * @return void
	 */
	public function keepUnresolved(\Throwable $exception): void
	{
		if ($this->claim->isTracked())
		{
			return;
		}

		$this->kept = true;
		$this->writeToLog($exception);
	}

	/**
	 * Removes the poll of a publication left without a message and releases the reservation.
	 *
	 * @return void
	 */
	public function compensate(): void
	{
		if ($this->compensated || $this->kept)
		{
			return;
		}
		$this->compensated = true;

		try
		{
			if ($this->voteId > 0)
			{
				Vote::delete($this->voteId);
			}
		}
		finally
		{
			$this->claim->release();
		}
	}

	/**
	 * Finishes a publication that has its message; a failed step is logged and does not stop the next ones.
	 *
	 * @param int $messageId
	 * @return void
	 */
	public function finish(int $messageId): void
	{
		if ($this->finished)
		{
			return;
		}
		$this->finished = true;

		$steps = [
			fn() => $this->bindAttach($messageId),
			fn() => $this->watch(),
			fn() => $this->schedule($messageId),
		];
		foreach ($steps as $step)
		{
			try
			{
				$step();
			}
			catch (\Throwable $exception)
			{
				$this->writeToLog($exception);
			}
		}
	}

	protected function bindAttach(int $messageId): void
	{
		$attach = AttachTable::query()
			->setSelect(['ID'])
			->where('MODULE_ID', 'im')
			->where('ENTITY_TYPE', ImMessageConnector::className())
			->where('ENTITY_ID', $messageId)
			->where('OBJECT_ID', $this->voteId)
			->setLimit(1)
			->fetch()
		;
		if ($attach)
		{
			return;
		}

		ImVoteEventHandler::onImMessageAdd($messageId, [
			'AUTHOR_ID' => $this->ownerUserId,
			'PARAMS' => [
				'COMPONENT_ID' => ImVote::MESSAGE_COMPONENT_ID,
				'COMPONENT_PARAMS' => [
					ImVote::MESSAGE_COMPONENT_PARAM_VOTE_ID => $this->voteId,
				],
			],
		]);
	}

	protected function watch(): void
	{
		(new VoteChangesSender())->addUserWatch($this->ownerUserId, $this->voteId);
	}

	protected function schedule(int $messageId): void
	{
		if ($this->deadline !== null)
		{
			(new PollAutocloseService())->scheduleInitial($this->voteId, $messageId, $this->deadline);
		}
	}

	protected function findAttachedMessageId(): ?int
	{
		if ($this->voteId <= 0)
		{
			return null;
		}

		$attach = AttachTable::query()
			->setSelect(['ENTITY_ID'])
			->where('MODULE_ID', 'im')
			->where('ENTITY_TYPE', ImMessageConnector::className())
			->where('OBJECT_ID', $this->voteId)
			->setLimit(1)
			->fetch()
		;

		return $attach ? (int)$attach['ENTITY_ID'] : null;
	}

	private function writeToLog(\Throwable $exception): void
	{
		Application::getInstance()->getExceptionHandler()->writeToLog(
			$exception,
			ExceptionHandlerLog::CAUGHT_EXCEPTION,
		);
	}
}
