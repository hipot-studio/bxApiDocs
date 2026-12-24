<?php

namespace Bitrix\Sender\Integration\Bitrix24\Limitation;

use Bitrix\Main\Diag\LoggerFactory;
use Bitrix\Main\Error;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\Mail\Address;
use Bitrix\Main\Mail\SenderSendCounter;
use Bitrix\Main\Result;
use Bitrix\Main\Type\Date;
use Bitrix\Sender\PostingTable;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Throwable;

Loc::loadMessages(__FILE__);

class GmailSenderLimit
{
	public const LIMIT = 500;

	public const STATUS_NOT_APPLICABLE = 'NOT_APPLICABLE';
	public const STATUS_ALLOWED = 'ALLOWED';
	public const STATUS_ALLOWED_WITH_COUNTER_FALLBACK = 'ALLOWED_WITH_COUNTER_FALLBACK';
	public const STATUS_BLOCKED_AUDIENCE = 'BLOCKED_AUDIENCE';
	public const STATUS_BLOCKED_DAILY = 'BLOCKED_DAILY';

	public const ERROR_AUDIENCE_LIMIT = 'GMAIL_SENDER_LIMIT_AUDIENCE';
	public const ERROR_DAILY_LIMIT = 'GMAIL_SENDER_LIMIT_DAILY';
	public const ERROR_LIMIT = 'GMAIL_SENDER_LIMIT';

	private const LOGGER_ID = 'sender.gmail_sender_limit';
	private const GMAIL_DOMAINS = ['gmail.com', 'googlemail.com'];
	private const SAVED_ERROR_PREFIX = '[GMAIL_SENDER_LIMIT] ';

	private SenderSendCounter $counter;
	private LoggerInterface $logger;

	public function __construct(
		?SenderSendCounter $counter = null,
		?LoggerInterface $logger = null
	)
	{
		$this->counter = $counter ?? new SenderSendCounter();
		$this->logger = $logger ?? self::createLogger();
	}

	private static function createLogger(): LoggerInterface
	{
		// The module is released apart from main, whose logger factory may be older than this code.
		if (!class_exists(LoggerFactory::class))
		{
			return new NullLogger();
		}

		// The counter fallback lets a mailing through unchecked, so its warning must reach the portal log
		// without enabling the logger in the registry first; a configured logger still takes precedence.
		return
			(new LoggerFactory())->createById(self::LOGGER_ID, isCheckEnabledFromRegistry: false)
			?? new NullLogger()
		;
	}

	/**
	 * Checks whether a mass mailing can start with the specified Gmail sender.
	 *
	 * @param string $emailFrom Sender address, optionally with a display name.
	 * @param int $audience Final number of available recipients.
	 * @param bool $isCloud Whether the current installation is a cloud portal.
	 * @return Result
	 */
	public function check(
		string $emailFrom,
		int $audience,
		bool $isCloud
	): Result
	{
		if (!self::isApplicable($emailFrom, $isCloud))
		{
			return $this->createResult(self::STATUS_NOT_APPLICABLE);
		}

		$email = (new Address($emailFrom))->getEmail();
		if ($audience > self::LIMIT)
		{
			return $this->createBlockedAudienceResult($audience);
		}

		$sentLast24Hours = $this->readSentLast24Hours($email);
		if ($sentLast24Hours === null)
		{
			return $this->createResult(
				self::STATUS_ALLOWED_WITH_COUNTER_FALLBACK,
				[
					'audience' => $audience,
					'limit' => self::LIMIT,
				]
			);
		}

		$remaining = max(0, self::LIMIT - $sentLast24Hours);
		if ($sentLast24Hours + $audience > self::LIMIT)
		{
			return $this->createBlockedDailyResult($audience, $sentLast24Hours, $remaining);
		}

		return $this->createResult(
			self::STATUS_ALLOWED,
			[
				'audience' => $audience,
				'sentLast24Hours' => $sentLast24Hours,
				'remaining' => $remaining,
				'limit' => self::LIMIT,
			]
		);
	}

	public function checkPosting(string $emailFrom, int $postingId, bool $isCloud): Result
	{
		if (!self::isApplicable($emailFrom, $isCloud))
		{
			return $this->createResult(self::STATUS_NOT_APPLICABLE);
		}

		$posting = PostingTable::getRow([
			'select' => ['STATUS', 'COUNT_SEND_ALL'],
			'filter' => ['=ID' => $postingId],
		]);
		if (!$posting || $posting['STATUS'] !== PostingTable::STATUS_NEW)
		{
			return $this->createResult(self::STATUS_NOT_APPLICABLE);
		}

		return $this->check($emailFrom, (int)$posting['COUNT_SEND_ALL'], $isCloud);
	}

	/**
	 * Checks a launch before the recipients of a posting that has not started are rebuilt.
	 * Until the builder runs the audience of the posting is stale, so only a daily quota that is already
	 * used up is known here; the audience is checked on the rebuilt posting before the first portion.
	 */
	public function checkLaunch(string $emailFrom, int $postingId, bool $isCloud): Result
	{
		if (!self::isApplicable($emailFrom, $isCloud) || !PostingTable::isNotStarted($postingId))
		{
			return $this->createResult(self::STATUS_NOT_APPLICABLE);
		}

		$sentLast24Hours = $this->readSentLast24Hours((new Address($emailFrom))->getEmail());
		if ($sentLast24Hours === null)
		{
			return $this->createResult(self::STATUS_ALLOWED_WITH_COUNTER_FALLBACK, ['limit' => self::LIMIT]);
		}

		if ($sentLast24Hours >= self::LIMIT)
		{
			return $this->createDailyQuotaUsedUpResult($sentLast24Hours);
		}

		return $this->createResult(
			self::STATUS_ALLOWED,
			[
				'sentLast24Hours' => $sentLast24Hours,
				'remaining' => self::LIMIT - $sentLast24Hours,
				'limit' => self::LIMIT,
			]
		);
	}

	public static function isApplicable(string $emailFrom, bool $isCloud): bool
	{
		if (!$isCloud)
		{
			return false;
		}

		return self::isGmailAddress($emailFrom);
	}

	/**
	 * Kept in the module instead of a call to main: the module is released apart from main.
	 */
	private static function isGmailAddress(string $address): bool
	{
		$email = (new Address($address))->getEmail();
		if (!is_string($email))
		{
			return false;
		}

		$domain = mb_strtolower(substr($email, strrpos($email, '@') + 1));

		return in_array($domain, self::GMAIL_DOMAINS, true);
	}

	public static function encodeSavedError(string $message): string
	{
		return self::SAVED_ERROR_PREFIX . $message;
	}

	public static function decodeSavedError(string $message): ?string
	{
		if (!str_starts_with($message, self::SAVED_ERROR_PREFIX))
		{
			return null;
		}

		return substr($message, strlen(self::SAVED_ERROR_PREFIX));
	}

	private function createBlockedAudienceResult(int $audience): Result
	{
		$errorData = [
			'audience' => $audience,
			'limit' => self::LIMIT,
		];
		$result = $this->createResult(self::STATUS_BLOCKED_AUDIENCE, $errorData);
		$result->addError(new Error(
			(string)Loc::getMessage(
				'SENDER_GMAIL_SENDER_LIMIT_AUDIENCE_ERROR',
				[
					'#AUDIENCE#' => $audience,
					'#LIMIT#' => self::LIMIT,
				]
			),
			self::ERROR_AUDIENCE_LIMIT,
			$errorData
		));

		return $result;
	}

	private function createBlockedDailyResult(int $audience, int $sentLast24Hours, int $remaining): Result
	{
		$errorData = [
			'audience' => $audience,
			'sentLast24Hours' => $sentLast24Hours,
			'remaining' => $remaining,
			'limit' => self::LIMIT,
		];
		$result = $this->createResult(self::STATUS_BLOCKED_DAILY, $errorData);
		$result->addError(new Error(
			(string)Loc::getMessage(
				'SENDER_GMAIL_SENDER_LIMIT_DAILY_ERROR',
				[
					'#AUDIENCE#' => $audience,
					'#SENT#' => $sentLast24Hours,
					'#REMAINING#' => $remaining,
					'#LIMIT#' => self::LIMIT,
				]
			),
			self::ERROR_DAILY_LIMIT,
			$errorData
		));

		return $result;
	}

	private function createDailyQuotaUsedUpResult(int $sentLast24Hours): Result
	{
		$errorData = [
			'sentLast24Hours' => $sentLast24Hours,
			'remaining' => 0,
			'limit' => self::LIMIT,
		];
		$result = $this->createResult(self::STATUS_BLOCKED_DAILY, $errorData);
		$result->addError(new Error(
			(string)Loc::getMessage(
				'SENDER_GMAIL_SENDER_LIMIT_DAILY_USED_UP_ERROR',
				[
					'#SENT#' => $sentLast24Hours,
					'#LIMIT#' => self::LIMIT,
				]
			),
			self::ERROR_DAILY_LIMIT,
			$errorData
		));

		return $result;
	}

	/**
	 * Gmail limits the last 24 hours, while the counter of main keeps calendar days only, so yesterday and today
	 * are summed: the sum always covers the last 24 hours. Main older than getSince() gives today only.
	 */
	private function readSentLast24Hours(?string $email): ?int
	{
		try
		{
			if (!method_exists($this->counter, 'getSince'))
			{
				return (int)$this->counter->get($email);
			}

			return (int)$this->counter->getSince((string)$email, (new Date())->add('-1 day'));
		}
		catch (Throwable $exception)
		{
			$this->logger->warning(
				'Gmail sender counter is unavailable.',
				[
					'exceptionClass' => get_class($exception),
					'exceptionCode' => $exception->getCode(),
				]
			);

			return null;
		}
	}

	private function createResult(string $status, array $data = []): Result
	{
		$result = new Result();
		$result->setData(['status' => $status] + $data);

		return $result;
	}
}
