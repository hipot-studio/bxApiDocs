<?php

declare(strict_types=1);

namespace Bitrix\Landing\Markup\Editor;

use Bitrix\Im\V2\Public\Provider\Copilot\AnswerProvider;
use Bitrix\ImBot\Bot\CopilotChatBot;
use Bitrix\Landing\Markup\MarkupPage;
use Bitrix\Landing\Rights;
use Bitrix\Main\Error;
use Bitrix\Main\Loader;
use Bitrix\Main\Result;

/**
 * The status of the answer to the question of a Retouch turn (ADR 3, "Server"): the turn controller of
 * the editor asks whether the agent has answered the question the user sent to the chat of the site.
 *
 * The answer is read only for a page the user may edit in the Retouch mode: the mode is available,
 * the user may edit the page and the page is a custom markup page. The answer itself is read by the
 * provider of the messenger, which gives it only to the author of the question. The result is the
 * status alone, `['status' => 'pending'|'completed'|'failed'|'stopped']`: the text and the id of the
 * answer are not given out.
 */
class AiTurnAnswer
{
	public const ERROR_ACCESS_DENIED = 'access-denied';
	public const ERROR_UNAVAILABLE = 'unavailable';

	private const STATUSES = ['pending', 'completed', 'failed', 'stopped'];

	/**
	 * @param int $userId The author of the question; the edit right is checked for the context user of the rights.
	 * @param int $landingId The page of the turn.
	 * @param int $questionId The message the user sent to the chat of the site.
	 */
	public function getStatus(int $userId, int $landingId, int $questionId): Result
	{
		if (!$this->isAvailable())
		{
			return $this->createError(self::ERROR_UNAVAILABLE, 'The Retouch mode is not available.');
		}

		if (
			$userId <= 0
			|| $landingId <= 0
			|| $questionId <= 0
			|| !$this->canEdit($landingId)
			|| !$this->isMarkupPage($landingId)
		)
		{
			return $this->createAccessDenied();
		}

		$answer = $this->readAnswer($userId, $questionId);
		if ($answer === null)
		{
			return $this->createError(self::ERROR_UNAVAILABLE, 'The chat of the site is not available.');
		}
		if (!$answer->isSuccess())
		{
			return $this->createAccessDenied();
		}

		$status = $answer->getData()['status'] ?? null;
		if (!in_array($status, self::STATUSES, true))
		{
			return $this->createError(self::ERROR_UNAVAILABLE, 'The status of the answer is unknown.');
		}

		return (new Result())->setData(['status' => $status]);
	}

	protected function isAvailable(): bool
	{
		return RetouchEditor::isAvailable();
	}

	/**
	 * The edit right of the page for the context user of the rights.
	 */
	protected function canEdit(int $landingId): bool
	{
		return Rights::hasAccessForLanding($landingId, Rights::ACCESS_TYPES['edit']);
	}

	protected function isMarkupPage(int $landingId): bool
	{
		return MarkupPage::isMarkupLanding($landingId);
	}

	/**
	 * The answer to the question of the user by the provider of the messenger; null when the messenger
	 * is not available.
	 */
	protected function readAnswer(int $userId, int $questionId): ?Result
	{
		if (!Loader::includeModule('im') || !Loader::includeModule('imbot'))
		{
			return null;
		}

		$providerClass = $this->getAnswerProviderClass();
		if (!class_exists($providerClass))
		{
			return null;
		}

		return (new $providerClass((int)CopilotChatBot::getBotId()))->get($userId, $questionId);
	}

	/**
	 * @return class-string<AnswerProvider> The provider of answers; im has it since 26.1400.0.
	 */
	protected function getAnswerProviderClass(): string
	{
		return AnswerProvider::class;
	}

	private function createAccessDenied(): Result
	{
		return $this->createError(self::ERROR_ACCESS_DENIED, 'The answer is not available.');
	}

	private function createError(string $code, string $message): Result
	{
		return (new Result())->addError(new Error($message, $code));
	}
}
