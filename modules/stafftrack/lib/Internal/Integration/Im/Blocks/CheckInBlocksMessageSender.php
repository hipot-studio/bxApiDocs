<?php

namespace Bitrix\StaffTrack\Internal\Integration\Im\Blocks;

use Bitrix\Disk\File;
use Bitrix\Im\Dialog;
use Bitrix\Im\V2\Application\Features;
use Bitrix\Im\V2\Chat;
use Bitrix\Im\V2\Message;
use Bitrix\Im\V2\Message\Send\SendResult;
use Bitrix\Im\V2\Permission\Action;
use Bitrix\Im\V2\Public\Message\BlocksBuilder\Builder;
use Bitrix\Im\V2\Public\Message\BlocksBuilder\Entity\SpaceDividerSize;
use Bitrix\Im\V2\Public\Message\BlocksBuilder\Entity\TitleSize;
use Bitrix\Im\V2\Public\Message\BlocksBuilder\Field;
use Bitrix\Main\Application;
use Bitrix\Main\Engine\CurrentUser;
use Bitrix\Main\Error;
use Bitrix\Main\Loader;
use Bitrix\Main\Result;
use Bitrix\StaffTrack\Internal\Integration\Im\ExecutorChatSendOutcome;
use Bitrix\StaffTrack\Internal\Integration\Im\MessageService;
use Bitrix\StaffTrack\Internal\Service\Office\OfficesAvailability;
use Bitrix\StaffTrack\Public\Command\CheckInDto;

class CheckInBlocksMessageSender
{
	private const LOG_PREFIX = 'StaffTrack check-in blocks message: ';

	public function send(CheckInDto $checkInDto): Result
	{
		return $this->sendAs($checkInDto, (int)CurrentUser::get()->getId());
	}

	/** @param (\Closure(): bool)|null $beginSend */
	public function sendAs(CheckInDto $checkInDto, int $userId, ?\Closure $beginSend = null): Result
	{
		$result = new Result();

		if (!Loader::includeModule('im'))
		{
			return $result->addError(new Error('IM module is not available'));
		}

		if (empty($checkInDto->dialogIds))
		{
			return $result->addError(new Error('Dialog ids not found'));
		}

		$isFileBlockAvailable = self::isFileBlockAvailable();
		$attachments = $this->resolveAttachments($checkInDto->fileIds, $userId);
		$plan = CheckInAttachmentPlanner::plan($attachments, $isFileBlockAvailable);
		$messageIds = [];
		$skippedDialogIds = [];

		foreach ($checkInDto->dialogIds as $dialogId)
		{
			$outcome = $this->sendToDialog(
				$checkInDto,
				(string)$dialogId,
				$userId,
				$attachments,
				$plan,
				$isFileBlockAvailable,
				$beginSend,
			);
			if ($outcome === ExecutorChatSendOutcome::Skipped)
			{
				$skippedDialogIds[] = (string)$dialogId;
			}
			elseif (is_int($outcome) && $outcome > 0)
			{
				$messageIds[] = $outcome;
			}
		}

		$checkInDto->messageIds = $messageIds;

		return $result->setData([
			'messageIds' => $messageIds,
		] + ($beginSend !== null ? ['skippedDialogIds' => $skippedDialogIds] : []));
	}

	/**
	 * @param list<CheckInAttachment> $attachments
	 * @param (\Closure(): bool)|null $beginSend
	 */
	private function sendToDialog(
		CheckInDto $checkInDto,
		string $dialogId,
		int $userId,
		array $attachments,
		CheckInAttachmentPlan $plan,
		bool $isFileBlockAvailable,
		?\Closure $beginSend,
	): int|ExecutorChatSendOutcome|null
	{
		$context = [
			'checkInId' => $checkInDto->id,
			'userId' => $userId,
			'dialogId' => $dialogId,
		];

		$chat = $this->resolveChat($dialogId, $userId);
		if ($chat === null)
		{
			self::log('chat is not available', $context);

			return ExecutorChatSendOutcome::Skipped;
		}

		$chatId = (int)$chat->getId();

		if (!$this->canSendToChat($chat))
		{
			self::log('sending to the chat is not allowed', $context + ['chatId' => $chatId]);

			return ExecutorChatSendOutcome::Skipped;
		}

		$allowedFileIds = self::toAttachmentFileIds($attachments);
		$blockFileIds = array_merge($plan->galleryFileIds, $plan->fileBlockFileIds);
		if ($blockFileIds !== [])
		{
			$chat->getOrCreateDiskFolder();
		}

		$copies = $this->uploadAttachments($chat, $blockFileIds, $userId, self::toDiskFilesById($attachments));
		$sendResult = null;
		$sendStarted = false;
		try
		{
			$notCopiedFileIds = array_values(array_diff($blockFileIds, array_keys($copies)));
			if ($notCopiedFileIds !== [])
			{
				self::log('attachments were not copied', $context + ['fileIds' => implode('|', $notCopiedFileIds)]);
			}

			$isMapActionAvailable = $this->isMapActionAvailable();
			$hasMapActionToWrite = $isMapActionAvailable && CheckInMapAction::hasPoint($checkInDto);
			$blocks = CheckInBlocksComposer::compose(
				$checkInDto->description,
				$checkInDto->address,
				(string)$checkInDto->snapshotUrl,
				self::toChatFileIds($plan->galleryFileIds, $copies),
				self::toChatFileIds($plan->fileBlockFileIds, $copies),
				$isMapActionAvailable ? CheckInMapAction::fromCheckIn($checkInDto) : null,
				$hasMapActionToWrite ? CheckInMapAction::BLOCK_ID : null,
			);

			$builderResult = self::applyBlocks($blocks, new Builder($chat))->build();
			$blocksBuilder = $builderResult->getBlocksBuilder();
			if (!$builderResult->isSuccess() || $blocksBuilder === null)
			{
				self::log(
					'blocks were not built',
					$context + ['errorCodes' => self::toErrorCodes($builderResult), 'fallback' => 'plainMessage'],
				);
			}
			else
			{
				$message = (new Message())
					->setContextUser($userId)
					->setBlocksBuilder($blocksBuilder)
				;
				if ($beginSend !== null && !$beginSend())
				{
					return null;
				}

				$sendStarted = true;
				$sendResult = $chat->sendMessage($message);
			}
		}
		finally
		{
			if (!$sendStarted && $copies !== [])
			{
				$this->discardAttachmentCopies($chat, array_values($copies), $userId);
			}
		}

		if ($sendResult === null)
		{
			return $this->sendPlainMessage($checkInDto, $dialogId, $userId, $allowedFileIds, $beginSend);
		}

		if (!$sendResult->isSuccess())
		{
			self::log(
				'message was not sent',
				$context + ['errorCodes' => self::toErrorCodes($sendResult), 'fallback' => 'plainMessage'],
			);
			$this->discardAttachmentCopies($chat, array_values($copies), $userId);

			return $this->sendPlainMessage($checkInDto, $dialogId, $userId, $allowedFileIds);
		}

		if ($hasMapActionToWrite)
		{
			$this->completeSending($sendResult, $context + ['chatId' => $chatId]);
		}

		$fallbackFileIds = array_merge($plan->fallbackFileIds, $notCopiedFileIds);
		if ($fallbackFileIds !== [])
		{
			self::log(
				'attachments went the fallback way',
				$context + self::fallbackReasons($attachments, $plan, $notCopiedFileIds, $isFileBlockAvailable),
			);
			$this->sendAttachments($chatId, $fallbackFileIds, $userId, $context);
		}

		return $sendResult->getMessageId();
	}

	/**
	 * @param array<string, int|string> $context
	 */
	private function completeSending(SendResult $sendResult, array $context): void
	{
		try
		{
			$sendResult->getPromise()?->wait();
		}
		catch (\Throwable $exception)
		{
			self::log('sending was not completed', $context + ['errorCodes' => $exception::class]);
			$this->logException($exception);
		}
	}

	protected function logException(\Throwable $exception): void
	{
		Application::getInstance()->getExceptionHandler()->writeToLog($exception);
	}

	protected function resolveChat(string $dialogId, int $userId): ?Chat
	{
		$chatId = (int)Dialog::getChatId($dialogId, $userId);
		if ($chatId <= 0)
		{
			return null;
		}

		$chat = Chat::getInstance($chatId)->withContextUser($userId);

		return empty($chat->getId()) ? null : $chat;
	}

	/**
	 * @param list<int> $fileIds
	 * @param (\Closure(): bool)|null $beginSend
	 */
	protected function sendPlainMessage(
		CheckInDto $checkInDto,
		string $dialogId,
		int $userId,
		array $fileIds,
		?\Closure $beginSend = null,
	): ?int
	{
		$messageId = MessageService::sendPlainToDialog($checkInDto, $dialogId, $userId, $fileIds, $beginSend);

		return $messageId > 0 ? $messageId : null;
	}

	protected function isMapActionAvailable(): bool
	{
		return class_exists(Field\Action::class) && $this->areOfficesAvailable();
	}

	protected function areOfficesAvailable(): bool
	{
		return (new OfficesAvailability())->isAvailable();
	}

	protected function canSendToChat(Chat $chat): bool
	{
		return $chat->canDo(Action::Send);
	}

	/**
	 * @param array $fileIds
	 * @return list<CheckInAttachment>
	 */
	protected function resolveAttachments(array $fileIds, int $userId): array
	{
		return CheckInAttachmentTypeResolver::resolve($fileIds, $userId);
	}

	/**
	 * @param list<int> $fileIds
	 * @param array<int, File> $diskFilesById
	 * @return array<int, int>
	 */
	protected function uploadAttachments(Chat $chat, array $fileIds, int $userId, array $diskFilesById): array
	{
		return (new ChatFileUploader($chat))->upload($fileIds, $userId, $diskFilesById);
	}

	/**
	 * @param list<int> $copyIds
	 */
	protected function discardAttachmentCopies(Chat $chat, array $copyIds, int $userId): void
	{
		(new ChatFileUploader($chat))->discard($copyIds, $userId);
	}

	private static function isFileBlockAvailable(): bool
	{
		// @phpstan-ignore function.alreadyNarrowedType (the im of the portal may predate the method)
		return method_exists(Builder::class, 'addFileBlock')
			// @phpstan-ignore function.alreadyNarrowedType (the im of the portal may predate the method)
			&& method_exists(Features::class, 'isMessageFileAudioBlockAvailable')
			&& Features::isMessageFileAudioBlockAvailable();
	}

	/**
	 * @param list<CheckInAttachment> $attachments
	 * @return array<int, File>
	 */
	private static function toDiskFilesById(array $attachments): array
	{
		$indexed = [];

		foreach ($attachments as $attachment)
		{
			if ($attachment->diskFile !== null)
			{
				$indexed[$attachment->diskFileId] = $attachment->diskFile;
			}
		}

		return $indexed;
	}

	/**
	 * @param list<CheckInAttachment> $attachments
	 * @return list<int>
	 */
	private static function toAttachmentFileIds(array $attachments): array
	{
		return array_map(static fn (CheckInAttachment $attachment): int => $attachment->diskFileId, $attachments);
	}

	/**
	 * @param list<int> $fileIds
	 * @param array<string, int|string> $context
	 */
	protected function sendAttachments(int $chatId, array $fileIds, int $userId, array $context): void
	{
		if ($fileIds === [])
		{
			return;
		}

		$diskFileIds = array_map(static fn ($fileId): string => 'disk' . (int)$fileId, $fileIds);
		$context['fileCount'] = count($fileIds);

		try
		{
			if (\CIMDisk::UploadFileFromDisk($chatId, $diskFileIds, '', ['USER_ID' => $userId]) !== false)
			{
				return;
			}
		}
		catch (\Throwable $exception)
		{
			$context['errorCodes'] = $exception::class;
		}

		self::log('attachments message was not sent', $context);
	}

	/**
	 * @param list<CheckInAttachment> $attachments
	 * @param list<int> $notCopiedFileIds
	 * @return array<string, int>
	 */
	private static function fallbackReasons(
		array $attachments,
		CheckInAttachmentPlan $plan,
		array $notCopiedFileIds,
		bool $isFileBlockAvailable,
	): array
	{
		$mediaFileIds = [];
		foreach ($attachments as $attachment)
		{
			if ($attachment->isMedia)
			{
				$mediaFileIds[] = $attachment->diskFileId;
			}
		}

		$mediaOverflow = count(array_intersect($plan->fallbackFileIds, $mediaFileIds));
		$otherOverflow = count($plan->fallbackFileIds) - $mediaOverflow;

		$reasons = [];

		if ($mediaOverflow > 0)
		{
			$reasons['galleryLimit'] = $mediaOverflow;
		}

		if ($otherOverflow > 0)
		{
			$reasons[$isFileBlockAvailable ? 'fileBlockLimit' : 'fileBlockUnavailable'] = $otherOverflow;
		}

		if ($notCopiedFileIds !== [])
		{
			$reasons['copyFailed'] = count($notCopiedFileIds);
		}

		return $reasons;
	}

	private static function toErrorCodes(Result $result): string
	{
		$codes = array_map(static fn (Error $error): string => (string)$error->getCode(), $result->getErrors());

		return implode('|', $codes);
	}

	/**
	 * @param array<string, int|string> $context
	 */
	private static function log(string $event, array $context): void
	{
		$pairs = [];
		foreach ($context as $key => $value)
		{
			$pairs[] = $key . '=' . preg_replace('/[\x00-\x1F\x7F]+/', ' ', (string)$value);
		}

		\AddMessage2Log(self::LOG_PREFIX . $event . ': ' . implode(', ', $pairs));
	}

	/**
	 * @param list<CheckInBlock> $blocks
	 */
	private static function applyBlocks(array $blocks, Builder $builder): Builder
	{
		foreach ($blocks as $block)
		{
			match ($block->type)
			{
				CheckInBlockType::Title => $builder->addTitleBlock(
					$block->data['text'],
					self::toTitleSize($block->data['size']),
				),
				CheckInBlockType::Text => $builder->addTextBlock($block->data['text']),
				CheckInBlockType::SpaceDivider => $builder->addSpaceDividerBlock(
					self::toSpaceDividerSize($block->data['size']),
				),
				CheckInBlockType::Gallery => $builder->addGalleryBlock($block->data['fileIds']),
				CheckInBlockType::File => $builder->addFileBlock($block->data['fileIds']),
				CheckInBlockType::LineDivider => $builder->addLineDividerBlock(),
				CheckInBlockType::Map => self::addMapBlock($builder, $block),
			};
		}

		return $builder;
	}

	private static function addMapBlock(Builder $builder, CheckInBlock $block): Builder
	{
		$action = $block->data['action'] ?? null;
		$id = $block->data['id'] ?? null;
		if (!$action instanceof CheckInMapAction)
		{
			if ($id === null)
			{
				return $builder->addMapBlock($block->data['imageUrl'], $block->data['text']);
			}

			return $builder->addMapBlock(
				imageUrl: $block->data['imageUrl'],
				text: $block->data['text'],
				id: $id,
			);
		}

		return $builder->addMapBlock(
			imageUrl: $block->data['imageUrl'],
			text: $block->data['text'],
			id: CheckInMapAction::BLOCK_ID,
			action: Field\Action::createLink($action->getUrl()),
		);
	}

	private static function toTitleSize(string $size): TitleSize
	{
		return match ($size)
		{
			CheckInBlock::TITLE_SIZE_MEDIUM => TitleSize::Medium,
			default => TitleSize::Small,
		};
	}

	private static function toSpaceDividerSize(string $size): SpaceDividerSize
	{
		return match ($size)
		{
			CheckInBlock::SPACE_DIVIDER_SIZE_SMALL => SpaceDividerSize::Small,
			default => SpaceDividerSize::Medium,
		};
	}

	/**
	 * @param list<int> $fileIds
	 * @param array<int, int> $copies
	 * @return list<int>
	 */
	private static function toChatFileIds(array $fileIds, array $copies): array
	{
		$chatFileIds = [];

		foreach ($fileIds as $fileId)
		{
			if (isset($copies[$fileId]))
			{
				$chatFileIds[] = $copies[$fileId];
			}
		}

		return $chatFileIds;
	}
}
