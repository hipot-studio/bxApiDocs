<?php

namespace Bitrix\Im\V2\Link\Url;

use Bitrix\Im\Model\LinkUrlTable;
use Bitrix\Im\Model\MessageTable;
use Bitrix\Im\V2\Chat\CopilotChat;
use Bitrix\Im\V2\Common\ContextCustomer;
use Bitrix\Im\V2\Entity;
use Bitrix\Im\V2\Integration\AI\AIHelper;
use Bitrix\Im\V2\Link\Push;
use Bitrix\Im\V2\Message;
use Bitrix\Im\V2\MessageCollection;
use Bitrix\Im\V2\Result;
use Bitrix\Main\Application;
use Bitrix\Main\ORM\Query\Query;

class UrlService
{
	use ContextCustomer;

	protected const ADD_URL_EVENT = 'urlAdd';
	protected const DELETE_URL_EVENT = 'urlDelete';

	private bool $isBackgroundMode = true;
	private int $quotaOfFetchMetadata = 5;

	public function getCount(int $chatId, ?int $startId = null): int
	{
		$filter = Query::filter()->where('CHAT_ID', $chatId);

		if (isset($startId) && $startId > 0)
		{
			$filter->where('MESSAGE_ID', '>=', $startId);
		}

		return LinkUrlTable::getCount($filter);
	}

	/**
	 * @param Message $message
	 * @return Result
	 */
	public function saveUrlsFromMessage(Message $message): Result
	{
		if ($this->isBackgroundMode)
		{
			Application::getInstance()->addBackgroundJob(fn () => $this->saveUrlsFromMessageInternal($message));

			return new Result();
		}

		return $this->saveUrlsFromMessageInternal($message);
	}

	/**
	 * @param Message $message
	 * @return Result
	 */
	public function updateUrlsFromMessage(Message $message): Result
	{
		$result = new Result();

		$deleteResult = $this->deleteUrlsByMessage($message);

		if (!$deleteResult->isSuccess())
		{
			return $result->addErrors($deleteResult->getErrors());
		}

		$saveResult = $this->saveUrlsFromMessage($message);

		if (!$saveResult->isSuccess())
		{
			return $result->addErrors($saveResult->getErrors());
		}

		return $result;
	}

	public function deleteUrlsByMessage(Message $message): Result
	{
		$result = new Result();

		$urls = $this->getUrlsByMessage($message);

		if (count($urls) === 0)
		{
			return $result;
		}

		return $this->deleteUrls($urls);
	}

	public function deleteUrlsByMessages(MessageCollection $messages): Result
	{
		$result = new Result();

		$urls = $this->getUrlsByMessages($messages);

		if (count($urls) === 0)
		{
			return $result;
		}

		return $this->deleteUrls($urls);
	}

	public function deleteUrls(UrlCollection $urls): Result
	{
		$deleteResult = $urls->delete();

		if (!$deleteResult->isSuccess())
		{
			return $deleteResult;
		}

		foreach ($urls as $url)
		{
			Push::getInstance()
				->setContext($this->context)
				->sendIdOnly($url, UrlService::DELETE_URL_EVENT, ['CHAT_ID' => $url->getChatId()])
			;
		}

		return $deleteResult;
	}

	public function setBackgroundMode(bool $isBackgroundMode): self
	{
		$this->isBackgroundMode = $isBackgroundMode;

		return $this;
	}

	public function setQuotaOfFetchMetadata(int $quota): self
	{
		$this->quotaOfFetchMetadata = $quota;

		return $this;
	}

	protected function saveUrlsFromMessageInternal(Message $message): Result
	{
		$result = new Result();
		$isUrlPreviewDisabled = $message->isUrlPreviewDisabled();
		if ($isUrlPreviewDisabled && !$this->isBitrixGptAnswer($message))
		{
			return $result;
		}

		$urls = $this->extractUrls($message);
		if ($urls === [])
		{
			return $result;
		}

		// the sender of a BitrixGPT answer may delete it before this deferred save runs
		if ($isUrlPreviewDisabled && !$this->isMessageStored($message))
		{
			return $result;
		}

		$urlCollection = $this->initUrlsByMessage($message, $urls, $this->quotaOfFetchMetadata);

		if ($urlCollection->hasUnsaved())
		{
			$saveResult = $this->saveUrls($urlCollection);
			if ($saveResult->isSuccess())
			{
				$this->sendAddPush($urlCollection);
			}
			else
			{
				$result->addErrors($saveResult->getErrors());
			}
		}

		return $result;
	}

	protected function saveUrls(UrlCollection $urls): Result
	{
		return $urls->save();
	}

	protected function getUrlsByMessage(Message $message): UrlCollection
	{
		$urlEntities = LinkUrlTable::query()
			->setSelect(['*'])
			->where('MESSAGE_ID', $message->getMessageId())
			->fetchCollection();

		return (new UrlCollection($urlEntities))->fillMetadata();
	}

	protected function getUrlsByMessages(MessageCollection $messages): UrlCollection
	{
		$urlEntities = LinkUrlTable::query()
			->setSelect(['*'])
			->whereIn('MESSAGE_ID', $messages->getIds())
			->fetchCollection();
		return (new UrlCollection($urlEntities));
	}

	/**
	 * Links of a BitrixGPT answer are kept even though the blocks of the answer switch its URL preview off.
	 */
	protected function isBitrixGptAnswer(Message $message): bool
	{
		$copilotBotId = AIHelper::getExistingCopilotBotId();

		return
			$copilotBotId > 0
			&& $copilotBotId === $message->getAuthorId()
			&& $message->getChat() instanceof CopilotChat
		;
	}

	private function isMessageStored(Message $message): bool
	{
		$messageId = (int)$message->getMessageId();
		if ($messageId <= 0)
		{
			return false;
		}

		$row = MessageTable::getRow([
			'select' => ['ID'],
			'filter' => ['=ID' => $messageId],
		]);

		return $row !== null;
	}

	/**
	 * @param string[] $urls
	 */
	protected function initUrlsByMessage(Message $message, array $urls, int $quotaOfFetchMetadata): UrlCollection
	{
		$urlCollection = new Entity\Url\UrlCollection();
		$countUrlsWithMetadata = 0;

		foreach ($urls as $url)
		{
			$withFetchMetadata = $countUrlsWithMetadata < $quotaOfFetchMetadata;
			$urlCollection[] = new Entity\Url\UrlItem($url, $withFetchMetadata);
			$countUrlsWithMetadata++;
		}

		return UrlCollection::linkEntityToMessage($urlCollection, $message);
	}

	/**
	 * @return string[]
	 */
	protected function extractUrls(Message $message): array
	{
		$builder = $message->getBlocksBuilder();
		if ($builder === null)
		{
			return Entity\Url\UrlItem::getUrlsFromText($message->getMessage());
		}

		$rawSourceUrls = $builder->getSourceUrls();
		$sourceUrls = Entity\Url\UrlItem::normalizeUrls($rawSourceUrls);
		$text = self::removeParenSourceUrlsFromText(
			$builder->getTextWithoutSources(),
			array_unique([...$rawSourceUrls, ...$sourceUrls]),
		);
		$textUrls = Entity\Url\UrlItem::getUrlsFromText($text);

		return array_values(array_unique([...$textUrls, ...$sourceUrls]));
	}

	/**
	 * Remove full source occurrences before the parser clips closing parentheses.
	 * Separate shorter links and source prefixes inside other URLs must remain in the text.
	 *
	 * @param string[] $sourceUrls
	 */
	private static function removeParenSourceUrlsFromText(string $text, array $sourceUrls): string
	{
		foreach ($sourceUrls as $sourceUrl)
		{
			if (!str_contains($sourceUrl, ')') || !self::hasBalancedParentheses($sourceUrl))
			{
				continue;
			}

			$urlPattern = preg_quote($sourceUrl, '~');
			$boundary = '(?:$|[\s<>"\'])';
			$parenthesisEnd = '(?=\)[.,;!?]*' . $boundary . ')';
			$pattern = '~(?<=\]\()' . $urlPattern . $parenthesisEnd
				. '|(?<![^\s<>"\'])\(' . $urlPattern . $parenthesisEnd
				. '|(?<![^\s<>"\'])' . $urlPattern . '(?=[.,;!?]*' . $boundary . ')~u';
			$text = preg_replace($pattern, ' ', $text) ?? $text;
		}

		return $text;
	}

	private static function hasBalancedParentheses(string $url): bool
	{
		$depth = 0;
		$length = strlen($url);
		for ($i = 0; $i < $length; $i++)
		{
			if ($url[$i] === '\\')
			{
				$i++;

				continue;
			}

			if ($url[$i] === '(')
			{
				$depth++;
			}
			elseif ($url[$i] === ')')
			{
				if ($depth === 0)
				{
					return false;
				}

				$depth--;
			}
		}

		return $depth === 0;
	}

	protected function sendAddPush(UrlCollection $urls): void
	{
		foreach ($urls as $url)
		{
			$recipient = $url->getEntity()->getRichData()->getAllowedUsers();
			if ($recipient === null)
			{
				Push::getInstance()
					->setContext($this->context)
					->sendFull($url, self::ADD_URL_EVENT, ['CHAT_ID' => $url->getChatId()])
				;
			}
			else
			{
				Push::getInstance()
					->setContext($this->context)
					->sendFull($url, self::ADD_URL_EVENT, ['RECIPIENT' => $recipient])
				;
			}
		}
	}
}
