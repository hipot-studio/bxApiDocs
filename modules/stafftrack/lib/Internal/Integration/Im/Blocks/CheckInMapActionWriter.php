<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Internal\Integration\Im\Blocks;

use Bitrix\Im\V2\Message;
use Bitrix\Im\V2\Message\BlocksBuilder\Entity\Blocks\Map;
use Bitrix\Im\V2\Public\Message\BlocksBuilder\BlockItem;
use Bitrix\Im\V2\Public\Message\BlocksBuilder\BlockService;
use Bitrix\Im\V2\Public\Message\BlocksBuilder\Field;
use Bitrix\Main\Error;
use Bitrix\Main\Result;
use Bitrix\StaffTrack\Internal\Service\Office\OfficesAvailability;
use Bitrix\StaffTrack\Public\Command\CheckInDto;

class CheckInMapActionWriter
{
	private const LOG_PREFIX = 'StaffTrack check-in map action: ';

	public function write(CheckInDto $checkInDto): void
	{
		if (!$this->isMapActionAvailable())
		{
			return;
		}

		$mapAction = CheckInMapAction::fromCheckIn($checkInDto);
		if ($mapAction === null)
		{
			return;
		}

		$action = Field\Action::createLink($mapAction->getUrl());

		foreach ($checkInDto->messageIds as $messageId)
		{
			$messageId = (int)$messageId;
			if ($messageId <= 0)
			{
				continue;
			}

			$context = [
				'checkInId' => $checkInDto->id,
				'messageId' => $messageId,
			];

			try
			{
				$this->writeToMessage($checkInDto, $messageId, $action, $context);
			}
			catch (\Throwable $exception)
			{
				self::log('action was not written', $context + ['errorCodes' => $exception::class]);
			}
		}
	}

	protected function isMapActionAvailable(): bool
	{
		return class_exists(Field\Action::class) && $this->areOfficesAvailable();
	}

	protected function areOfficesAvailable(): bool
	{
		return (new OfficesAvailability())->isAvailable();
	}

	protected function loadMessage(int $messageId): ?Message
	{
		$message = new Message($messageId);

		return empty($message->getMessageId()) ? null : $message;
	}

	protected function updateBlock(Message $message, BlockItem $block): Result
	{
		return (new BlockService())->updateBlock($message, CheckInMapAction::BLOCK_ID, $block);
	}

	/**
	 * @param array<string, int|string> $context
	 */
	private function writeToMessage(
		CheckInDto $checkInDto,
		int $messageId,
		Field\Action $action,
		array $context,
	): void
	{
		$message = $this->loadMessage($messageId);
		if ($message === null || $message->getAuthorId() !== $checkInDto->userId)
		{
			self::log('message of the check-in author is not found', $context);

			return;
		}

		$mapBlock = $message->getBlocksBuilder()?->getBlockById(CheckInMapAction::BLOCK_ID);
		if (!$mapBlock instanceof Map || $mapBlock->getAction() == $action->jsonSerialize())
		{
			return;
		}

		$message->setContextUser($checkInDto->userId);
		$block = BlockItem::createMapBlock(
			imageUrl: (string)$checkInDto->snapshotUrl,
			text: $checkInDto->address ?: null,
			id: CheckInMapAction::BLOCK_ID,
			action: $action,
		);

		$result = $this->updateBlock($message, $block);
		if (!$result->isSuccess())
		{
			self::log('action was not written', $context + ['errorCodes' => self::toErrorCodes($result)]);
		}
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
}
