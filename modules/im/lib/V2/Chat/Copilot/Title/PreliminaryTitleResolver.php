<?php

declare(strict_types=1);

namespace Bitrix\Im\V2\Chat\Copilot\Title;

use Bitrix\Im\Model\MessageTable;
use Bitrix\Im\V2\Chat\CopilotChat;
use Bitrix\Im\V2\Integration\AI\AIHelper;
use Bitrix\Im\V2\Entity\User\UserCollection;
use Bitrix\Im\V2\Message;
use Bitrix\Im\V2\MessageCollection;
use Bitrix\Im\V2\Message\Params;
use Bitrix\Main\Application;
use Bitrix\Main\Localization\Loc;

class PreliminaryTitleResolver
{
	private const PAGE_SIZE = 50;

	public function __construct(private ?int $copilotBotId = null) {}

	public function resolve(Message $message): ?PreliminaryTitle
	{
		if (
			$message->isSystem()
			|| $message->getAuthorId() <= 0
			|| $message->getAuthor()?->isBot() !== false
			|| (int)$message->getParams()->get('SCHEDULED_TASK_RUN_ID')->getValue() > 0
			|| $message->isForward()
			|| $message->getParams()->isSet(Params::FORWARD_CONTEXT_ID)
		)
		{
			return null;
		}

		$text = $this->sanitize($message->getMessage() ?? '');
		if ($text !== '')
		{
			return new PreliminaryTitle($text, 'text', $message->getId() ?? 0);
		}

		$files = $message->getFiles();
		if ($files->count() === 0)
		{
			return null;
		}
		if ($files->count() > 1)
		{
			return $this->createFallback('files', $message);
		}

		$file = $files->getAny();
		if ($file->isVoiceNote())
		{
			$transcription = $this->sanitize($file->getCompletedTranscription()?->getPlainText() ?? '');

			return $transcription !== ''
				? new PreliminaryTitle($transcription, 'voice', $message->getId() ?? 0)
				: $this->createFallback('voice', $message);
		}

		$sourceType = $file->getContentType() === 'image' ? 'image' : 'file';
		$diskFile = $file->getDiskFile();
		$name = $this->sanitize((string)$diskFile?->getName());
		$name = trim(pathinfo($name, PATHINFO_FILENAME));
		if (preg_match('/^_+$/D', $name) === 1)
		{
			$originalName = (string)($diskFile?->getFile()['ORIGINAL_NAME'] ?? '');
			$originalTitle = trim(pathinfo($this->sanitize($originalName), PATHINFO_FILENAME));
			if ($originalName !== '' && $originalTitle === '')
			{
				return $this->createFallback($sourceType, $message);
			}
		}

		return $name !== ''
			? new PreliminaryTitle($name, $sourceType, $message->getId() ?? 0)
			: $this->createFallback($sourceType, $message);
	}

	public function resolveFirst(CopilotChat $chat): ?PreliminaryTitle
	{
		if ($chat->getChatId() <= 0)
		{
			return null;
		}
		$pool = Application::getInstance()->getConnectionPool();
		$pool->useMasterOnly(true);
		try
		{
			$lastId = 0;
			do
			{
				$messages = $this->findMessages($chat->getChatId(), $lastId);
				foreach ($messages as $message)
				{
					$lastId = $message->getId();
					$title = $this->resolve($message);
					if ($title !== null)
					{
						return $title;
					}
				}
			}
			while ($messages->count() === self::PAGE_SIZE);

			return null;
		}
		finally
		{
			$pool->useMasterOnly(false);
		}
	}

	private function findMessages(int $chatId, int $afterId): MessageCollection
	{
		$rows = MessageTable::query()
			->setSelect(['*'])
			->where('CHAT_ID', $chatId)
			->where('AUTHOR_ID', '>', 0)
			->where('ID', '>', $afterId)
			->setOrder(['ID' => 'ASC'])
			->setLimit(self::PAGE_SIZE)
			->fetchCollection()
		;
		$messages = new MessageCollection($rows);
		$messages->fillParams();
		$authorIds = [];
		foreach ($messages as $message)
		{
			$authorIds[] = $message->getAuthorId();
		}
		UserCollection::initByUserIds($authorIds);

		return $messages;
	}

	private function sanitize(string $text): string
	{
		$this->copilotBotId ??= AIHelper::getCopilotBotId();

		return TitleSanitizer::sanitize($text, $this->copilotBotId);
	}

	private function createFallback(string $sourceType, Message $message): ?PreliminaryTitle
	{
		$title = $this->getFallbackTitle($sourceType);

		return $title !== '' ? new PreliminaryTitle($title, $sourceType, $message->getId() ?? 0) : null;
	}

	protected function getFallbackTitle(string $sourceType): string
	{
		Loc::loadMessages(__FILE__);

		return (string)Loc::getMessage('IM_COPILOT_TITLE_' . strtoupper($sourceType));
	}
}
