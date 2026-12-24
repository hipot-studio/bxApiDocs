<?php

namespace Bitrix\Disk\Document\Flipchart\Messenger;

use Bitrix\Main\Config\ConfigurationException;
use Bitrix\Main\Messenger\Entity\AbstractMessage;
use Bitrix\Main\Messenger\Entity\ProcessingParam\DelayParam;
use Bitrix\Main\Messenger\Internals\Exception\Broker\SendFailedException;

class DownloadBoardMessage extends AbstractMessage
{

	public const DELAY = 30;
	public const MAX_ATTEMPTS = 10;
	public int $attempt;

	public function __construct(
		// Legacy payloads contain a board ID here and must remain decodable before validation.
		public readonly mixed $sessionId,
		public readonly mixed $userId,
		public readonly ?bool $isNewBoard,
		// Number of this delivery: the producer advances it, so decoding a queued payload keeps it as is.
		?int $attempt = 1,
		public readonly mixed $objectId = null,
		public readonly ?int $authorId = null,
		// External board key fixed by the producer; absent in payloads queued before it was carried.
		public readonly mixed $documentId = null,
	)
	{
		$this->attempt = $attempt ?? 1;
	}

	/**
	 * @throws ConfigurationException
	 * @throws SendFailedException
	 */
	public function schedule(): void
	{
		if ($this->attempt > self::MAX_ATTEMPTS)
		{
			return;
		}

		$delay = new DelayParam(self::DELAY);
		$this->send('download_board', [$delay]);
	}

}
