<?php

declare(strict_types=1);

namespace Bitrix\Mail\Public\Service\Draft;

use Bitrix\Mail\Internal\Repository\DraftRepository;
use Bitrix\Mail\Internal\Entity\Draft\DraftView;
use Bitrix\Mail\Helper\Message as MessageHelper;
use Bitrix\Mail\MailMessageTable;
use Bitrix\Mail\Service\Compose\MessageQuoteBuilder;
use Bitrix\Mail\Public\Service\Draft\Dto\DraftSendClaim;
use Bitrix\Main\Error;
use Bitrix\Main\Result;
use Bitrix\Main\Type\DateTime;
use Bitrix\Mail\Repository\ScheduledMessageRepository;
use Bitrix\Mail\Service\ScheduledMessage\ScheduledMessageService;

/** Resolves a saved mobile composition to the Disk objects its draft owns. */
class DraftSchedulingSnapshotService
{
	public function prepare(DraftSendClaim $claim, int $mailboxId): Result
	{
		if (!$this->isAvailable())
		{
			return $this->error('feature_unavailable');
		}

		$draftId = $this->positiveId($claim->draftId);
		$revision = $this->positiveId($claim->expectedRevision);
		if ($claim->userId <= 0 || $draftId <= 0 || $revision <= 0
			|| $claim->contextType !== 'mail')
		{
			return $this->error('DRAFT_NOT_AVAILABLE');
		}

		return $this->getRepository()->withLockedActiveDraft(
			$claim->userId, $draftId, $revision, (string)$claim->expectedClientId,
			fn(?DraftView $draft): Result => $this->buildSnapshot($claim, $mailboxId, $draft),
		);
	}

	public function schedule(DraftSendClaim $claim, int $mailboxId, string $scheduledAt, string $timezoneId): Result
	{
		if (!$this->isAvailable())
		{
			return $this->error('feature_unavailable');
		}
		$draftId = $this->positiveId($claim->draftId);
		$revision = $this->positiveId($claim->expectedRevision);
		if ($claim->userId <= 0 || $draftId <= 0 || $revision <= 0 || $claim->contextType !== 'mail'
			|| !is_string($claim->expectedClientId) || $claim->expectedClientId === '')
		{
			return $this->error('DRAFT_NOT_AVAILABLE');
		}
		try
		{
			if (!preg_match('/(?:Z|[+-]\d{2}:\d{2})$/', $scheduledAt))
			{
				return $this->error('invalid_scheduled_time');
			}
			$time = DateTime::createFromPhp(new \DateTime($scheduledAt));
		}
		catch (\Exception)
		{
			return $this->error('invalid_scheduled_time');
		}
		$key = hash('sha256', implode(':', [
			'mobile-schedule', $claim->userId, $draftId, $revision, $claim->expectedClientId,
		]));
		$repository = new ScheduledMessageRepository();
		$existing = $repository->getByIdempotencyKey($claim->userId, $key);
		if ($existing !== null)
		{
			return $this->getScheduledService()->get($claim->userId, (int)$existing['ID']);
		}
		$result = $this->getRepository()->withLockedActiveDraft(
			$claim->userId, $draftId, $revision, $claim->expectedClientId,
			function (?DraftView $draft) use ($claim, $mailboxId, $time, $timezoneId, $key): Result {
				$prepared = $this->buildSnapshot($claim, $mailboxId, $draft);
				if (!$prepared->isSuccess())
				{
					return $prepared;
				}
				$snapshot = $prepared->getData();

				return $this->getScheduledService()->create($claim->userId, [
					'MAILBOX_ID' => $snapshot['mailboxId'], 'SENDER' => $snapshot['sender'],
					'RECIPIENTS' => $snapshot['recipients'], 'SUBJECT' => $snapshot['subject'],
					'BODY' => $snapshot['body'], 'IN_REPLY_TO' => $snapshot['inReplyTo'],
					'SOURCE_CONTEXT' => [
						'version' => 2, 'draftId' => $draft->id, 'draftRevision' => $draft->revision,
						'mode' => $draft->snapshot->mode, 'parentMessageId' => $draft->snapshot->parentMessageId,
					],
					'ATTACHMENTS' => array_map(static fn(array $file): array => [
						'OBJECT_ID' => $file['objectId'], 'FILE_NAME' => $file['fileName'],
						'CONTENT_ID' => $file['contentId'], 'IS_INLINE' => $file['isInline'],
					], $snapshot['attachments']),
					'LARGE_ATTACHMENTS' => $snapshot['largeAttachments'],
					'SCHEDULED_AT' => $time, 'AUTHOR_TIMEZONE_ID' => $timezoneId, 'IDEMPOTENCY_KEY' => $key,
				], $draft->id, $draft->revision);
			},
		);
		// Another request may have completed this exact claim while this request waited for the row lock.
		if (!$result->isSuccess())
		{
			$existing = $repository->getByIdempotencyKey($claim->userId, $key);
			if ($existing !== null)
			{
				return $this->getScheduledService()->get($claim->userId, (int)$existing['ID']);
			}
		}

		return $result;
	}

	public function update(
		DraftSendClaim $claim,
		int $id,
		int $revision,
		int $mailboxId,
		string $body,
		string $scheduledAt,
		string $timezoneId,
		array $existingAttachmentIds,
	): Result
	{
		if (!$this->isAvailable())
		{
			return $this->error('feature_unavailable');
		}
		$draftId = $this->positiveId($claim->draftId);
		$draftRevision = $this->positiveId($claim->expectedRevision);
		if ($claim->userId <= 0 || $draftId <= 0 || $draftRevision <= 0 || $claim->contextType !== 'mail'
			|| !is_string($claim->expectedClientId) || $claim->expectedClientId === '')
		{
			return $this->error('DRAFT_NOT_AVAILABLE');
		}
		try
		{
			if (!preg_match('/(?:Z|[+-]\d{2}:\d{2})$/', $scheduledAt))
			{
				return $this->error('invalid_scheduled_time');
			}
			$time = DateTime::createFromPhp(new \DateTime($scheduledAt));
		}
		catch (\Exception)
		{
			return $this->error('invalid_scheduled_time');
		}

		return $this->getRepository()->withLockedActiveDraft(
			$claim->userId, $draftId, $draftRevision, $claim->expectedClientId,
			function (?DraftView $draft) use (
				$claim, $id, $revision, $mailboxId, $body, $time, $timezoneId, $existingAttachmentIds,
			): Result {
				$prepared = $this->buildSnapshot($claim, $mailboxId, $draft);
				if (!$prepared->isSuccess())
				{
					return $prepared;
				}
				$snapshot = $prepared->getData();

				$data = [
					'SENDER' => $snapshot['sender'], 'RECIPIENTS' => $snapshot['recipients'],
					'SUBJECT' => $snapshot['subject'], 'BODY' => $body,
					'ATTACHMENTS' => array_map(static fn(array $file): array => [
						'OBJECT_ID' => $file['objectId'], 'FILE_NAME' => $file['fileName'],
						'CONTENT_ID' => $file['contentId'], 'IS_INLINE' => $file['isInline'],
					], $snapshot['attachments']),
					'LARGE_ATTACHMENTS' => $snapshot['largeAttachments'],
					'SCHEDULED_AT' => $time, 'AUTHOR_TIMEZONE_ID' => $timezoneId,
					'EXISTING_ATTACHMENT_IDS' => $existingAttachmentIds,
					'DRAFT_ID' => $draft->id, 'DRAFT_REVISION' => $draft->revision,
				];
				if ($draft->snapshot->mode !== 'new' && $draft->snapshot->parentMessageId !== null)
				{
					$data['SOURCE_CONTEXT'] = [
						'version' => 2, 'draftId' => $draft->id, 'draftRevision' => $draft->revision,
						'mode' => $draft->snapshot->mode, 'parentMessageId' => $draft->snapshot->parentMessageId,
					];
				}

				return $this->getScheduledService()->update($claim->userId, $id, $revision, $data);
			},
		);
	}

	protected function getScheduledService(): ScheduledMessageService
	{
		return new ScheduledMessageService();
	}

	private function buildSnapshot(DraftSendClaim $claim, int $mailboxId, ?DraftView $draft): Result
	{
		$revision = $this->positiveId($claim->expectedRevision);
		if ($draft === null)
		{
			return $this->error('DRAFT_NOT_AVAILABLE');
		}
		if ($draft->revision !== $revision || $draft->snapshot->clientId !== $claim->expectedClientId)
		{
			return $this->error('DRAFT_REVISION_CONFLICT');
		}
		if (count($draft->attachments) !== count($draft->snapshot->attachments))
		{
			return $this->error('attachment_invalid');
		}

		$parent = null;
		if ($mailboxId <= 0 && $draft->snapshot->parentMessageId !== null)
		{
			$parent = $this->loadParentMessage($claim->userId, $draft->snapshot->parentMessageId);
			if ($parent === null)
			{
				return $this->error('PARENT_MESSAGE_NOT_AVAILABLE');
			}
			$mailboxId = (int)($parent['MAILBOX_ID'] ?? 0);
		}
		if ($mailboxId <= 0)
		{
			$mailboxId = $this->resolveSenderMailbox($claim->userId, $draft->snapshot->sender['email'] ?? '');
		}
		if ($mailboxId <= 0)
		{
			return $this->error('mailbox_not_available');
		}

		$attachments = [];
		foreach ($draft->attachments as $attachment)
		{
			$objectId = (int)($attachment['id'] ?? 0);
			if ($objectId <= 0)
			{
				return $this->error('attachment_invalid');
			}

			$attachments[] = [
				'objectId' => $objectId,
				'fileName' => (string)($attachment['name'] ?? ''),
				'contentId' => $attachment['contentId'] ?? null,
				'isInline' => ($attachment['isInline'] ?? false) === true,
			];
		}

		$largeAttachments = [];
		foreach ($draft->snapshot->largeAttachments as $set)
		{
			$objectIds = $draft->mapSourceObjectIds($set['sourceFileIds']);
			if ($objectIds === null)
			{
				return $this->error('attachment_invalid');
			}

			$largeAttachments[] = [
				'token' => $set['token'],
				'publicUrl' => $set['publicUrl'],
				'fileIds' => $objectIds,
				'sourceFileIds' => $objectIds,
				'tokenFileIds' => $set['tokenFileIds'],
			];
		}

		$snapshot = $draft->snapshot;
		$body = $snapshot->body;
		$inReplyTo = null;
		if ($snapshot->parentMessageId !== null)
		{
			$parent ??= $this->loadParentMessage($claim->userId, $snapshot->parentMessageId);
			if ($parent === null)
			{
				return $this->error('PARENT_MESSAGE_NOT_AVAILABLE');
			}

			if (!preg_match('/\bid\s*=\s*["\']srvb24mqsm["\']/i', $body))
			{
				$quote = $this->createQuoteBuilder()->build($parent, $snapshot->parentMessageId, $snapshot->mode);
				$quoteBody = $quote['quote'];
				$quoteFiles = [];
				foreach ($quote['files'] as $file)
				{
					$quoteFiles[(string)$file['id']] = $file;
				}
				foreach ($draft->attachments as $attachment)
				{
					$sourceId = (int)($attachment['sourceObjectId'] ?? 0);
					if ($sourceId > 0 && preg_match(
						'/(?:\?|&(?:amp;)?)__bxacid=n?' . $sourceId . '(?:[&#"\']|$)/i', $quoteBody,
					))
					{
						$quoteFiles['n' . $sourceId] ??= ['id' => 'n' . $sourceId, 'name' => $attachment['name'] ?? ''];
					}
				}
				foreach ($quoteFiles as $file)
				{
					$sourceId = (int)preg_replace('/^n/i', '', (string)$file['id']);
					if ($sourceId <= 0)
					{
						return $this->error('attachment_invalid');
					}
					$isInline = preg_match('/(?:\?|&(?:amp;)?)__bxacid=n?' . $sourceId . '(?:[&#"\']|$)/i', $quoteBody) === 1;
					$objectIds = $draft->mapSourceObjectIds([$sourceId]);
					if (!$isInline || $objectIds === null)
					{
						if ($isInline)
						{
							$quoteBody = preg_replace(
								'/<img\b[^>]*[?&](?:amp;)?__bxacid=n?' . $sourceId . '(?:[&#"\'])[^>]*>/i',
								'',
								$quoteBody,
							) ?? $quoteBody;
						}

						continue;
					}
					$objectId = $objectIds[0];
					if ($isInline)
					{
						foreach ($attachments as $index => $scheduledAttachment)
						{
							if ($scheduledAttachment['objectId'] === $objectId)
							{
								$attachments[$index]['isInline'] = true;
							}
						}
						$pattern = '/(\bsrc\s*=\s*)(["\'])[^"\']*[?&](?:amp;)?__bxacid=n?'
							. $sourceId . '(?:[&#][^"\']*)?\2/i';
						$quoteBody = preg_replace_callback(
							$pattern,
							static fn(array $match): string => $match[1] . $match[2] . 'bxacid:n' . $objectId . $match[2],
							$quoteBody,
						) ?? $quoteBody;
					}
				}
				$body .= $quoteBody;
			}
			if ($snapshot->mode === 'reply')
			{
				$inReplyTo = trim((string)($parent['MSG_ID'] ?? ''), '<>') ?: null;
			}
		}

		return (new Result())->setData([
			'mailboxId' => $mailboxId,
			'sender' => $snapshot->sender,
			'recipients' => ['to' => $snapshot->to, 'cc' => $snapshot->cc, 'bcc' => $snapshot->bcc],
			'subject' => $snapshot->subject,
			'body' => $body,
			'inReplyTo' => $inReplyTo,
			'attachments' => $attachments,
			'largeAttachments' => $largeAttachments,
			'draftId' => $draft->id,
			'draftRevision' => $draft->revision,
			'draftClientId' => $claim->expectedClientId,
		]);
	}

	protected function resolveSenderMailbox(int $userId, string $email): int
	{
		foreach (\Bitrix\Mail\MailboxTable::getUserMailboxes($userId) as $mailbox)
		{
			if (strcasecmp((string)$mailbox['EMAIL'], $email) === 0)
			{
				return (int)$mailbox['ID'];
			}
		}

		return 0;
	}

	protected function loadParentMessage(int $userId, int $messageId): ?array
	{
		$message = MailMessageTable::getById($messageId)->fetch();
		if (!$message || !MessageHelper::hasAccess($message, $userId))
		{
			return null;
		}

		MessageHelper::prepare($message);

		return $message;
	}

	protected function createQuoteBuilder(): MessageQuoteBuilder
	{
		return new MessageQuoteBuilder();
	}

	protected function getRepository(): DraftRepository
	{
		return new DraftRepository();
	}

	protected function isAvailable(): bool
	{
		return DraftFeature::isAvailable();
	}

	private function positiveId(mixed $value): int
	{
		if ((!is_int($value) && !is_string($value)) || (string)(int)$value !== (string)$value)
		{
			return 0;
		}

		return max(0, (int)$value);
	}

	private function error(string $code): Result
	{
		return (new Result())->addError(new Error('The saved composition is not available.', $code));
	}
}
