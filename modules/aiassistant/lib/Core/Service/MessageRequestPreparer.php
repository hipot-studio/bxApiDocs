<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\Core\Service;

use Bitrix\AiAssistant\Core\Dto\MessageDto;
use Bitrix\AiAssistant\Core\Helper\AttachmentHelper;
use Bitrix\AiAssistant\Core\Im\ImBot;
use Bitrix\Disk\File as DiskFile;
use Bitrix\Disk\Security\DiskSecurityContext;
use Bitrix\Disk\Security\SecurityContext;
use Bitrix\Im\V2;
use Bitrix\Main\Loader;
use Throwable;

final class MessageRequestPreparer
{
	public function __construct(
		private readonly MessageParser $messageParser,
	)
	{
	}

	public function prepare(MessageDto $messageDto): MessageDto
	{
		return $this->prepareWithDirectAttachments($messageDto)[0];
	}

	/**
	 * @return array{0: MessageDto, 1: array}
	 */
	public function prepareWithDirectAttachments(MessageDto $messageDto): array
	{
		[$enrichedMessageDto, $directAttachments] = $this->enrichAttachmentsWithDirectAttachments($messageDto);

		return [$this->messageParser->parseMessage($enrichedMessageDto), $directAttachments];
	}

	/**
	 * @return array{0: MessageDto, 1: array}
	 */
	private function enrichAttachmentsWithDirectAttachments(MessageDto $messageDto): array
	{
		$attachments = $messageDto->attachments;
		if ($messageDto->id <= 0 || $messageDto->chatId <= 0)
		{
			return [$messageDto, $attachments];
		}

		if (!Loader::includeModule('im'))
		{
			return [$messageDto, $attachments];
		}

		$chat = V2\Chat::getInstance($messageDto->chatId);
		$message = $this->getChatMessage($chat, $messageDto->id);
		if ($message === null)
		{
			return [$messageDto, $attachments];
		}

		// The reply link belongs to the saved message, so request params cannot redirect enrichment.
		$replyId = (int)$message->getReplyId();
		if ($replyId <= 0 && !empty($attachments))
		{
			return [$messageDto, $attachments];
		}

		if (empty($attachments))
		{
			$message->getFiles()->fillTranscriptions();
			$attachments = ImBot::buildAttachments($message);
		}
		$directAttachments = $attachments;

		if ($replyId > 0)
		{
			$replyMessage = $this->getChatMessage($chat, $replyId);
			if ($replyMessage !== null)
			{
				$replyMessage->getFiles()->fillTranscriptions();
				$attachments = AttachmentHelper::merge(
					$attachments,
					$this->keepReadableAttachments(
						ImBot::buildAttachments($replyMessage),
						$replyMessage,
						$messageDto->authorId,
					),
				);
			}
		}

		if (empty($attachments))
		{
			return [$messageDto, $directAttachments];
		}

		return [new MessageDto(
			id: $messageDto->id,
			chatId: $messageDto->chatId,
			authorId: $messageDto->authorId,
			type: $messageDto->type,
			content: $messageDto->content,
			params: $messageDto->params,
			dateCreate: $messageDto->dateCreate,
			attachments: $attachments,
		), $directAttachments];
	}

	private function keepReadableAttachments(array $attachments, V2\Message $replyMessage, int $authorId): array
	{
		if (empty($attachments))
		{
			return [];
		}

		if ($authorId <= 0 || !Loader::includeModule('disk'))
		{
			return [];
		}

		$readableIds = $this->collectReadableDiskFileIds($replyMessage, $authorId);

		$readable = [];
		foreach ($attachments as $attachment)
		{
			if (isset($readableIds[(int)($attachment['disk_file_id'] ?? 0)]))
			{
				$readable[] = $attachment;
			}
		}

		return $readable;
	}

	/**
	 * @return array<int, true>
	 */
	private function collectReadableDiskFileIds(V2\Message $replyMessage, int $userId): array
	{
		try
		{
			$diskFiles = $replyMessage->getFiles()->getDiskFiles();
		}
		catch (Throwable)
		{
			return [];
		}

		$filesByStorage = [];
		foreach ($diskFiles as $diskFile)
		{
			$storageId = $diskFile instanceof DiskFile ? (int)$diskFile->getStorageId() : 0;
			if ($storageId > 0)
			{
				$filesByStorage[$storageId][] = $diskFile;
			}
		}

		$readable = [];
		foreach ($filesByStorage as $storageFiles)
		{
			try
			{
				$securityContext = $storageFiles[0]->getStorage()?->getSecurityContext($userId);
				if (!$securityContext instanceof SecurityContext)
				{
					continue;
				}

				if ($securityContext instanceof DiskSecurityContext)
				{
					$securityContext->preloadOperationsForObjects($storageFiles);
				}

				foreach ($storageFiles as $diskFile)
				{
					if ($diskFile->canRead($securityContext))
					{
						$readable[(int)$diskFile->getId()] = true;
					}
				}
			}
			catch (Throwable)
			{
				continue;
			}
		}

		return $readable;
	}

	private function getChatMessage(V2\Chat $chat, int $messageId): ?V2\Message
	{
		$chatId = $chat->getId();
		if ($chatId === null)
		{
			return null;
		}

		$message = $chat->getMessage($messageId);

		return $message?->getChatId() === $chatId ? $message : null;
	}
}
