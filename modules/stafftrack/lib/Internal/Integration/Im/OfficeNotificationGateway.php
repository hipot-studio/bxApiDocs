<?php

namespace Bitrix\StaffTrack\Internal\Integration\Im;

use Bitrix\Main\Loader;

/**
 * A notification of an office in the bell of one person, under the item of the settings declared by
 * EventHandler\NotifySchemaHandler. The messages are closures: the messenger renders them in the language
 * of the recipient.
 *
 * An office notification carries no NOTIFY_TAG: the messenger keeps only the latest notification of a tag
 * in the bell of a person, and an appointment followed by a release of the same office has to stay two
 * notifications. A portal notification carries its sub tag as NOTIFY_TAG: the mobile bell resolves the tap
 * on the notification by that tag.
 */
class OfficeNotificationGateway implements
	OfficeNotificationSender,
	PortalNotificationSender,
	SelfAssignmentNotificationSender
{
	public const NOTIFY_EVENT = 'office';

	private const MODULE_ID = 'stafftrack';
	private const TAG_PREFIX = 'STAFFTRACK|OFFICE';
	private const SELF_ASSIGNED_TAG_PREFIX = 'STAFFTRACK|OFFICE|SELF_ASSIGNED';

	public function send(
		int $recipientId,
		int $officeId,
		\Closure $message,
		\Closure $plainMessage,
		?string $link,
	): bool
	{
		if (!$this->isImAvailable())
		{
			return true;
		}

		$fields = $this->buildFields(
			$recipientId,
			implode('|', [self::TAG_PREFIX, $officeId, $recipientId]),
			$message,
			$plainMessage,
			$link,
		);

		try
		{
			return $this->addNotify($fields);
		}
		catch (\Throwable $exception)
		{
			$this->logFailure($exception, $recipientId, $officeId);

			return false;
		}
	}

	public function sendToUser(
		int $recipientId,
		string $subTag,
		\Closure $message,
		\Closure $plainMessage,
		?string $link,
	): bool
	{
		if (!$this->isImAvailable())
		{
			return true;
		}

		$fields = $this->buildFields($recipientId, $subTag, $message, $plainMessage, $link, $subTag);

		try
		{
			return $this->addNotify($fields);
		}
		catch (\Throwable $exception)
		{
			$this->logPortalFailure($exception, $recipientId, $subTag);

			return false;
		}
	}

	public function sendSelfAssigned(
		int $recipientId,
		int $officeId,
		int $employeeId,
		\Closure $message,
		\Closure $plainMessage,
		?string $link,
	): bool
	{
		if (!$this->isImAvailable())
		{
			return true;
		}

		$fields = $this->buildFields(
			$recipientId,
			implode('|', [self::TAG_PREFIX, $officeId, $recipientId]),
			$message,
			$plainMessage,
			$link,
			implode('|', [self::SELF_ASSIGNED_TAG_PREFIX, $officeId, $this->getPeriod()]),
			$employeeId,
		);

		try
		{
			return $this->addNotify($fields);
		}
		catch (\Throwable $exception)
		{
			$this->logFailure($exception, $recipientId, $officeId);

			return false;
		}
	}

	protected function getPeriod(): string
	{
		return date('Y-m');
	}

	protected function isImAvailable(): bool
	{
		return Loader::includeModule('im');
	}

	protected function addNotify(array $fields): bool
	{
		return \CIMNotify::Add($fields) !== false;
	}

	protected function logFailure(\Throwable $exception, int $recipientId, int $officeId): void
	{
		AddMessage2Log(
			'OfficeNotificationGateway: im failed on office ' . $officeId . ' for user ' . $recipientId
				. ': ' . $exception->getMessage(),
			self::MODULE_ID,
		);
	}

	protected function logPortalFailure(\Throwable $exception, int $recipientId, string $subTag): void
	{
		AddMessage2Log(
			'OfficeNotificationGateway: im failed on ' . $subTag . ' for user ' . $recipientId
				. ': ' . $exception->getMessage(),
			self::MODULE_ID,
		);
	}

	private function buildFields(
		int $recipientId,
		string $subTag,
		\Closure $message,
		\Closure $plainMessage,
		?string $link,
		?string $tag = null,
		int $authorId = 0,
	): array
	{
		$fields = [
			'TO_USER_ID' => $recipientId,
			'FROM_USER_ID' => $authorId,
			'NOTIFY_TYPE' => $authorId > 0 ? IM_NOTIFY_FROM : IM_NOTIFY_SYSTEM,
			'NOTIFY_MODULE' => self::MODULE_ID,
			'NOTIFY_EVENT' => self::NOTIFY_EVENT,
			'NOTIFY_SUB_TAG' => $subTag,
			'NOTIFY_MESSAGE' => $message,
			'NOTIFY_MESSAGE_OUT' => $plainMessage,
		];

		if ($link !== null && $link !== '')
		{
			$fields['NOTIFY_LINK'] = $link;
		}

		if ($tag !== null && $tag !== '')
		{
			$fields['NOTIFY_TAG'] = $tag;
		}

		return $fields;
	}
}
