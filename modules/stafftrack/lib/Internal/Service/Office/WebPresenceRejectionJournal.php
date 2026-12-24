<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Internal\Service\Office;

use Bitrix\Main\Diag\LoggerFactory;
use Bitrix\StaffTrack\Dictionary\WebPresenceRejection;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

class WebPresenceRejectionJournal
{
	public const LOGGER_ID = 'stafftrack.webPresence';
	public const MESSAGE = "{date} stafftrack.webPresence rejected reason={reason} userId={userId}\n";
	public const ACCEPTED_MESSAGE =
		"{date} stafftrack.webPresence accepted method={method} userId={userId} officeId={officeId}\n"
	;
	public const NETWORK_MISS_MESSAGE =
		"{date} stafftrack.webPresence network-miss seen={seen} userId={userId} officeId={officeId}\n"
	;
	public const METHOD_GEO = 'geo';
	public const METHOD_NETWORK = 'network';

	public function __construct(private ?LoggerInterface $logger = null)
	{
	}

	public function record(WebPresenceRejection $reason, int $userId): void
	{
		try
		{
			$this->getLogger()->info(self::MESSAGE, ['reason' => $reason->value, 'userId' => $userId]);
		}
		catch (\Throwable)
		{
		}
	}

	public function recordAccepted(string $method, int $userId, int $officeId): void
	{
		$this->write(self::ACCEPTED_MESSAGE, ['method' => $method, 'userId' => $userId, 'officeId' => $officeId]);
	}

	public function recordNetworkMiss(bool $isPrivateAddress, int $userId, int $officeId): void
	{
		$this->write(
			self::NETWORK_MISS_MESSAGE,
			['seen' => $isPrivateAddress ? 'private' : 'public', 'userId' => $userId, 'officeId' => $officeId],
		);
	}

	private function write(string $message, array $context): void
	{
		try
		{
			$this->getLogger()->info($message, $context);
		}
		catch (\Throwable)
		{
		}
	}

	private function getLogger(): LoggerInterface
	{
		$this->logger ??= (new LoggerFactory())->createById(self::LOGGER_ID) ?? new NullLogger();

		return $this->logger;
	}
}
