<?php

namespace Bitrix\StaffTrack\Internal\Service\Office;

use Bitrix\Main\Localization\Loc;
use Bitrix\StaffTrack\Access\OfficeStewardship;
use Bitrix\StaffTrack\Internal\Integration\Im\OfficeNotificationGateway;
use Bitrix\StaffTrack\Internal\Integration\Im\OfficeNotificationSender;
use Bitrix\StaffTrack\Internal\Integration\Im\SelfAssignmentNotificationSender;

/**
 * Who hears of a change of the office manager of an office and what. Call it after the write is committed:
 * the second line of a release tells what is left to the previous office manager by the office as saved.
 *
 * Nobody is told what he did himself, and a person who is no active employee is told nothing. A failure of
 * the bell is logged and stays here: the write it follows is done.
 */
class OfficeManagerNotifier
{
	private const PAGE_PATH = 'stafftrack/offices/';
	private const LINE_BREAK = '[br]';
	private const PLAIN_LINE_BREAK = "\n";

	private OfficeNotificationSender $sender;
	private SelfAssignmentNotificationSender $selfAssignmentSender;

	public function __construct(
		?OfficeNotificationSender $sender = null,
		?SelfAssignmentNotificationSender $selfAssignmentSender = null,
	)
	{
		$this->sender = $sender ?? new OfficeNotificationGateway();
		$this->selfAssignmentSender = $selfAssignmentSender
			?? ($this->sender instanceof SelfAssignmentNotificationSender
				? $this->sender
				: throw new \InvalidArgumentException('A sender of self-assignments is required')
			)
		;
	}

	public function notifyChange(int $officeId, string $title, int $previousId, int $nextId, int $actorId): void
	{
		if ($officeId <= 0 || $previousId === $nextId)
		{
			return;
		}

		$link = $this->getOfficeLink($officeId);

		if ($this->shouldTell($nextId, $actorId))
		{
			$this->send($nextId, $officeId, $title, $link, [
				'STAFFTRACK_OFFICE_MANAGER_NOTIFY_APPOINTED',
				'STAFFTRACK_OFFICE_MANAGER_NOTIFY_APPOINTED_RIGHTS',
			]);
		}

		if ($this->shouldTell($previousId, $actorId))
		{
			$lineKeys = ['STAFFTRACK_OFFICE_MANAGER_NOTIFY_RELEASED'];

			$rightsKey = $this->getReleasedRightsKey($previousId, $officeId, $nextId);
			if ($rightsKey !== null)
			{
				$lineKeys[] = $rightsKey;
			}

			$this->send($previousId, $officeId, $title, $link, $lineKeys);
		}
	}

	public function notifyRemoval(int $officeId, string $title, int $officeManagerId, int $actorId): void
	{
		if ($officeId <= 0 || !$this->shouldTell($officeManagerId, $actorId))
		{
			return;
		}

		$this->send($officeManagerId, $officeId, $title, null, ['STAFFTRACK_OFFICE_MANAGER_NOTIFY_OFFICE_REMOVED']);
	}

	public function notifySelfAssigned(int $officeId, string $title, ?int $officeManagerId, int $employeeId): void
	{
		$officeManagerId = (int)$officeManagerId;
		if ($officeId <= 0 || $employeeId <= 0 || !$this->shouldTell($officeManagerId, $employeeId))
		{
			return;
		}

		$link = $this->getOfficeLink($officeId);

		$this->deliver(
			$officeManagerId,
			$officeId,
			$title,
			$link,
			['STAFFTRACK_OFFICE_MANAGER_NOTIFY_SELF_ASSIGNED'],
			fn (\Closure $message, \Closure $plainMessage): bool => $this->selfAssignmentSender->sendSelfAssigned(
				$officeManagerId,
				$officeId,
				$employeeId,
				$message,
				$plainMessage,
				$link,
			),
		);
	}

	protected function isEligible(int $userId): bool
	{
		return OfficeStewardship::getInstance()->isEligible($userId);
	}

	/**
	 * @param int $officeManagerId the office manager of the office as saved, 0 for none
	 */
	protected function keepsTheEdit(int $userId, int $officeId, int $officeManagerId): bool
	{
		return OfficeStewardship::getInstance()->canManage($userId, $officeId, $officeManagerId);
	}

	protected function keepsTheList(int $userId, int $officeId): bool
	{
		return (new EmployeeListVisibility())->isVisibleTo($officeId, $userId);
	}

	protected function getSiteDir(): string
	{
		return defined('SITE_DIR') ? SITE_DIR : '/';
	}

	protected function logFailure(\Throwable $exception, int $recipientId, int $officeId): void
	{
		AddMessage2Log(
			'OfficeManagerNotifier: the notification of office ' . $officeId . ' for user ' . $recipientId
				. ' failed: ' . $exception->getMessage(),
			'stafftrack',
		);
	}

	private function getOfficeLink(int $officeId): string
	{
		return $this->getSiteDir() . self::PAGE_PATH . '?office_id=' . $officeId;
	}

	private function shouldTell(int $userId, int $actorId): bool
	{
		return $userId > 0 && $userId !== $actorId && $this->isEligible($userId);
	}

	private function getReleasedRightsKey(int $userId, int $officeId, int $officeManagerId): ?string
	{
		if ($this->keepsTheEdit($userId, $officeId, $officeManagerId))
		{
			return null;
		}

		return $this->keepsTheList($userId, $officeId)
			? 'STAFFTRACK_OFFICE_MANAGER_NOTIFY_RELEASED_RIGHTS_LIST_KEPT'
			: 'STAFFTRACK_OFFICE_MANAGER_NOTIFY_RELEASED_RIGHTS'
		;
	}

	/**
	 * @param string[] $lineKeys
	 */
	private function send(int $recipientId, int $officeId, string $title, ?string $link, array $lineKeys): void
	{
		$this->deliver(
			$recipientId,
			$officeId,
			$title,
			$link,
			$lineKeys,
			fn (\Closure $message, \Closure $plainMessage): bool
				=> $this->sender->send($recipientId, $officeId, $message, $plainMessage, $link),
		);
	}

	/**
	 * @param string[] $lineKeys
	 * @param \Closure(\Closure(?string): string, \Closure(?string): string): bool $transport
	 */
	private function deliver(
		int $recipientId,
		int $officeId,
		string $title,
		?string $link,
		array $lineKeys,
		\Closure $transport,
	): void
	{
		$title = self::neutralize($title);
		$replacements = ['#TITLE#' => $link === null ? $title : '[url=' . $link . ']' . $title . '[/url]'];
		$plainReplacements = ['#TITLE#' => $title];

		try
		{
			$transport(
				static fn (?string $languageId = null): string
					=> self::render($lineKeys, $replacements, self::LINE_BREAK, $languageId),
				static fn (?string $languageId = null): string
					=> self::render($lineKeys, $plainReplacements, self::PLAIN_LINE_BREAK, $languageId),
			);
		}
		catch (\Throwable $exception)
		{
			$this->logFailure($exception, $recipientId, $officeId);
		}
	}

	private static function neutralize(string $text): string
	{
		// a bracket of the title would close the link early and open whatever BB-code its author typed next;
		// an HTML tag would be turned into one by the messenger itself (Text::convertHtmlToBbCode)
		return str_replace(['[', ']', '<', '>'], ['(', ')', '‹', '›'], $text);
	}

	/**
	 * @param string[] $lineKeys
	 * @param array<string, string> $replacements
	 */
	private static function render(array $lineKeys, array $replacements, string $lineBreak, ?string $languageId): string
	{
		$lines = array_map(
			static fn (string $key): string => (string)Loc::getMessage($key, $replacements, $languageId),
			$lineKeys,
		);

		return implode($lineBreak, $lines);
	}
}
