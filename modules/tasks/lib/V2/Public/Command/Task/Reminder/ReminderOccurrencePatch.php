<?php

declare(strict_types=1);

namespace Bitrix\Tasks\V2\Public\Command\Task\Reminder;

use Bitrix\Tasks\V2\Internal\Entity\Task\Reminder\Recipient;
use Bitrix\Tasks\V2\Internal\Entity\Task\Reminder\RemindVia;
use Bitrix\Tasks\V2\Internal\Exception\Task\ReminderException;
use Bitrix\Tasks\V2\Internal\Service\Reminder\ReminderError;

final class ReminderOccurrencePatch
{
	private const FIELDS = ['occurrenceId', 'nextRemindTs', 'recipients', 'remindVia'];

	private function __construct(
		private readonly array $values,
	)
	{
	}

	public static function fromArray(array $data): self
	{
		if (array_diff(array_keys($data), self::FIELDS) !== [])
		{
			throw ReminderException::fromReminderError(ReminderError::INVALID_RULE, 'occurrencePatch');
		}
		if (
			!is_string($data['occurrenceId'] ?? null)
			|| trim($data['occurrenceId']) === ''
		)
		{
			throw ReminderException::fromReminderError(ReminderError::OCCURRENCE_NOT_FOUND, 'occurrencePatch.occurrenceId');
		}
		if (count($data) < 2)
		{
			throw ReminderException::fromReminderError(ReminderError::INVALID_RULE, 'occurrencePatch');
		}

		$values = ['occurrenceId' => $data['occurrenceId']];
		if (array_key_exists('nextRemindTs', $data))
		{
			if (!is_int($data['nextRemindTs']))
			{
				throw ReminderException::fromReminderError(
					ReminderError::INVALID_RULE,
					'occurrencePatch.nextRemindTs',
				);
			}
			$values['nextRemindTs'] = $data['nextRemindTs'];
		}

		if (array_key_exists('recipients', $data))
		{
			$values['recipients'] = self::normalizeRecipients($data['recipients']);
		}

		if (array_key_exists('remindVia', $data))
		{
			if (!$data['remindVia'] instanceof RemindVia && !is_string($data['remindVia']))
			{
				throw ReminderException::fromReminderError(ReminderError::INVALID_RULE, 'occurrencePatch.remindVia');
			}
			$remindVia = $data['remindVia'] instanceof RemindVia
				? $data['remindVia']
				: RemindVia::tryFrom((string)$data['remindVia']);
			if ($remindVia === null)
			{
				throw ReminderException::fromReminderError(ReminderError::INVALID_RULE, 'occurrencePatch.remindVia');
			}
			$values['remindVia'] = $remindVia;
		}

		return new self($values);
	}

	public function has(string $field): bool
	{
		return array_key_exists($field, $this->values);
	}

	public function get(string $field): mixed
	{
		return $this->values[$field] ?? null;
	}

	public function getOccurrenceId(): string
	{
		return $this->values['occurrenceId'];
	}

	public function toArray(): array
	{
		return $this->values;
	}

	private static function normalizeRecipients(mixed $recipients): array
	{
		if (!is_array($recipients) || $recipients === [])
		{
			throw ReminderException::fromReminderError(ReminderError::RECIPIENTS_REQUIRED, 'occurrencePatch.recipients');
		}
		if (!array_is_list($recipients))
		{
			throw ReminderException::fromReminderError(
				ReminderError::RECIPIENT_NOT_ALLOWED,
				'occurrencePatch.recipients',
			);
		}

		$normalized = [];
		foreach ($recipients as $recipient)
		{
			if (!$recipient instanceof Recipient && !is_string($recipient))
			{
				throw ReminderException::fromReminderError(
					ReminderError::RECIPIENT_NOT_ALLOWED,
					'occurrencePatch.recipients',
				);
			}
			$recipient = $recipient instanceof Recipient ? $recipient : Recipient::tryFrom((string)$recipient);
			if ($recipient === null)
			{
				throw ReminderException::fromReminderError(
					ReminderError::RECIPIENT_NOT_ALLOWED,
					'occurrencePatch.recipients',
				);
			}
			$normalized[$recipient->value] = $recipient;
		}

		return array_values($normalized);
	}
}
