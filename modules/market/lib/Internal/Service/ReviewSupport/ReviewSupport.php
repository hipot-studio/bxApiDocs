<?php

namespace Bitrix\Market\Internal\Service\ReviewSupport;

use Bitrix\Im\V2\Message;
use Bitrix\Main\Loader;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\Web\Uri;
use Bitrix\Market\Internal\Integration\ImBot\Support24Adapter;

class ReviewSupport
{
	public function __construct(
		private ?Support24Adapter $adapter = null,
		private ?ReviewSupportContext $reviewContext = null,
	)
	{
		$this->adapter ??= new Support24Adapter();
		$this->reviewContext ??= new ReviewSupportContext();
	}

	public function sendReviewToSupport(
		int $userId, string $appCode, mixed $rating, string $text,
	): array
	{
		try
		{
			$rating = $this->reviewContext->normalizeReviewRating($rating);
			if ($rating === null || $appCode === '' || !$this->adapter->isCurrentUser($userId))
			{
				return $this->createNegativeResult('failed');
			}
			$resolved = $this->reviewContext->resolveReviewContext($appCode);
			if ($resolved['status'] !== 'ready')
			{
				return $this->createNegativeResult('failed');
			}
			$message = $this->buildMessage([
				'appCode' => $appCode,
				'rating' => $rating,
				'text' => $text,
				'appName' => $resolved['appName'],
				'cardUrl' => $resolved['cardUrl'],
			]);
			$target = $this->adapter->selectOrCreateSupportTarget($userId);
			if ($target === null)
			{
				return $this->createNegativeResult('failed');
			}
		}
		catch (\Throwable)
		{
			return $this->createNegativeResult('failed');
		}

		try
		{
			$status = $this->adapter->sendMessage($userId, $target, $message);

			return [
				'status' => $status,
				'target' => $status === 'completed' ? ['type' => 'chat', 'dialogId' => $target['dialogId']] : null,
			];
		}
		catch (\Throwable)
		{
			return $this->createNegativeResult();
		}
	}

	private function createNegativeResult(string $status = 'unknown'): array
	{
		return ['status' => $status, 'target' => null];
	}

	/**
	 * @param array{appCode:string,appName:string,cardUrl:string,rating:int,text:string} $context
	 * @throws \InvalidArgumentException
	 */
	public function buildMessage(array $context): string
	{
		foreach (['appCode', 'appName', 'cardUrl', 'text'] as $field)
		{
			if (!isset($context[$field]) || !is_string($context[$field]))
			{
				throw new \InvalidArgumentException('Invalid review context');
			}
		}
		$uri = new Uri($context['cardUrl']);
		// Check the original authority too: Uri normalizes the scheme and drops empty userinfo.
		if ($context['appCode'] === '' || $context['appName'] === ''
			|| !isset($context['rating']) || !is_int($context['rating'])
			|| $context['rating'] < 1 || $context['rating'] > 3
			|| !in_array($uri->getScheme(), ['https', 'http'], true)
			|| !str_starts_with($context['cardUrl'], $uri->getScheme() . '://')
			|| empty($uri->getHost()) || preg_match('~^https?://[^/?#]*@~', $context['cardUrl']) === 1
			|| preg_match('/[\r\n\x00]/', $context['cardUrl']) === 1)
		{
			throw new \InvalidArgumentException('Invalid review context');
		}

		$message = Loc::getMessage('MARKET_REVIEW_SUPPORT_MESSAGE', [
			'#APP_NAME#' => $this->escapeMessageText($context['appName']),
			'#RATING#' => $context['rating'],
			'#CARD_URL#' => $this->escapeMessageText($context['cardUrl']),
		]);
		if ($message === null || $message === '')
		{
			throw new \InvalidArgumentException('Review message is unavailable');
		}
		if ($context['text'] !== '')
		{
			$text = Loc::getMessage('MARKET_REVIEW_SUPPORT_TEXT', ['#TEXT#' => $this->escapeMessageText($context['text'])]);
			if ($text === null)
			{
				throw new \InvalidArgumentException('Review message is unavailable');
			}
			$message .= "\n" . $text;
		}
		if (!Loader::includeModule('im') || mb_strlen($message) > Message::MESSAGE_MAX_LENGTH)
		{
			throw new \InvalidArgumentException('Review message exceeds the IM limit');
		}

		return $message;
	}

	private function escapeMessageText(string $value): string
	{
		return str_replace(['[', ']'], ['&#91;', '&#93;'], htmlspecialcharsbx($value));
	}
}
