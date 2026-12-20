<?php
declare(strict_types=1);

namespace Bitrix\Disk\Internal\Service\Thumbnail;

use Bitrix\Disk\Internal\Enum\Thumbnail\SendOutcome;
use Bitrix\Disk\Internal\Model\ThumbnailQueueTable;
use Bitrix\Disk\Internal\Repository\Thumbnail\FilePreviewRepository;
use Bitrix\Disk\Internal\Repository\Thumbnail\ThumbnailQueueRepository;
use Bitrix\Disk\Internal\Service\Logger\LoggerFactory;
use Bitrix\Main\Application;
use Bitrix\Transformer\Command;
use Bitrix\Transformer\InterfaceCallback;
use Psr\Log\LoggerInterface;

/**
 * The callback of a thumbnail command: once main has saved the picture into b_file_preview, the queue row is closed
 * and the open folders are told. A refusal of a sent row is retried or made final like a refusal of the send itself.
 *
 * The transformer keeps the callbacks of a command sorted by class name, so this one is called before the one
 * of main that saves the picture: a result is read in a background job, after all the callbacks of the command.
 *
 * A refusal of the send comes here too, synchronously and while the row is still pending: the dispatcher records
 * that one, so only sent rows take refusals here. The answer is always true, so the transformer never repeats
 * the callbacks of the others because of the queue.
 */
final class ThumbnailTransformerCallback implements InterfaceCallback
{
	public function __construct(
		private readonly ThumbnailQueueRepository $repository = new ThumbnailQueueRepository(),
		private readonly ThumbnailOutcomeRecorder $recorder = new ThumbnailOutcomeRecorder(),
		private readonly ThumbnailReadyNotifier $notifier = new ThumbnailReadyNotifier(),
		private readonly FilePreviewRepository $previews = new FilePreviewRepository(),
		private readonly ?LoggerInterface $logger = null,
	)
	{
	}

	public static function call($status, $command, $params, $result = [])
	{
		$status = (int)$status;
		$params = is_array($params) ? $params : [];
		$result = is_array($result) ? $result : [];
		$callback = new self();

		if ($status === Command::STATUS_ERROR)
		{
			$callback->handle($status, $params, $result);
		}
		else
		{
			Application::getInstance()->addBackgroundJob(
				static fn() => $callback->handle($status, $params, $result),
			);
		}

		return true;
	}

	public function handle(int $status, array $params, array $result): void
	{
		$fileId = (int)($params['fileId'] ?? 0);

		try
		{
			$item = $fileId > 0 ? $this->repository->findByFileId($fileId) : null;
			if ($item === null)
			{
				return;
			}

			if ($status !== Command::STATUS_ERROR)
			{
				// An older main puts the pdf and the picture of one command into separate rows, the viewer reads the first.
				$this->previews->mergeRows($fileId);

				if ($this->previews->hasPreviewImage($fileId))
				{
					if (!in_array($item->getStatus(), ThumbnailQueueTable::DONE_STATUSES, true))
					{
						$this->recorder->recordDone($item);
					}
					$this->notifier->notify($fileId, (int)$item->getObjectId());
				}
				elseif (in_array($item->getStatus(), ThumbnailQueueTable::SENT_STATUSES, true))
				{
					$this->recorder->record($item, SendOutcome::Fail);
				}

				return;
			}

			if (!in_array($item->getStatus(), ThumbnailQueueTable::SENT_STATUSES, true))
			{
				return;
			}

			$command = $result['command'] ?? null;
			$error = $command instanceof Command ? $command->getError() : null;
			$errorCode = (int)$error?->getCode();

			$outcome = TransformerSender::classifyErrorCode($errorCode);
			$item->setErrorCode($errorCode);
			$this->recorder->record($item, $outcome);
		}
		catch (\Throwable $exception)
		{
			($this->logger ?? LoggerFactory::create(id: 'thumbnail', feature: 'thumbnail'))->error(
				'Thumbnail callback failed: {message}',
				['message' => $exception->getMessage(), 'fileId' => $fileId],
			);
		}
	}
}
