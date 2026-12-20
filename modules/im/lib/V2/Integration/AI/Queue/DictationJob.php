<?php

declare(strict_types=1);

namespace Bitrix\Im\V2\Integration\AI\Queue;

use Bitrix\AI\Engine\IEngine;
use Bitrix\AI\Result;
use Bitrix\Im\V2\Chat;
use Bitrix\Im\V2\Integration\AI\CopilotError;
use Bitrix\Im\V2\Integration\AI\Dictation\DictationManager;
use Bitrix\Im\V2\Integration\AI\Dictation\DictationStatus;
use Bitrix\Im\V2\Integration\AI\Dictation\DictationStorage;
use Bitrix\Im\V2\Integration\AI\Transcription\Util\EmotionParser;
use Bitrix\Im\V2\Pull\Event\DictationEvent;
use Bitrix\Main\Error;
use Bitrix\Main\Event;

/**
 * The answer of the engine to a dictation: the text goes to the author of the record and the record
 * itself leaves the portal. Nothing reaches b_im_file_transcription and the queue of chat file
 * recognition - a dictation belongs to no message and nobody will ever look it up by its file.
 */
class DictationJob extends QueueJob
{
	private DictationStorage $storage;

	public function __construct(Event $event, ?DictationStorage $storage = null)
	{
		parent::__construct($event);
		$this->storage = $storage ?? new DictationStorage();
	}

	/**
	 * The marker detectEmotions never goes to the engine with a dictation, but an answer carrying
	 * the emotion blocks anyway would reach the input field of the author as raw BBCode.
	 */
	public function processQueueJob(): void
	{
		$result = $this->event->getParameter('result');
		$text = $result instanceof Result
			? EmotionParser::stripEmotionBlocks((string)$result->getPrettifiedData())
			: ''
		;

		$errorCode = $this->findTextError($text);

		$this->finish($errorCode === null ? $text : null, $errorCode);
	}

	public function processFailedJob(): void
	{
		$error = $this->event->getParameter('error');
		$customData = $error instanceof Error ? $error->getCustomData() : null;

		$this->finish(
			null,
			$this->resolveErrorCode($error),
			is_array($customData) ? $customData : null,
		);
	}

	/**
	 * Whatever the outcome, the record goes from the portal right here: nothing else is going to
	 * answer for it, and the sweep by age is only the net under this.
	 */
	private function finish(?string $text, ?string $errorCode, ?array $customData = null): void
	{
		$parameters = $this->getContextParameters();

		$this->storage->drop((int)($parameters['diskFileId'] ?? 0));
		$this->sendResult($parameters, $text, $errorCode, $customData);
	}

	/**
	 * @param array $parameters the context the job was queued with, @see DictationManager::start()
	 */
	protected function sendResult(
		array $parameters,
		?string $text,
		?string $errorCode,
		?array $customData = null,
	): void
	{
		$chatId = (int)($parameters['chatId'] ?? 0);
		$userId = (int)($parameters['userId'] ?? 0);
		$dictationId = (string)($parameters['dictationId'] ?? '');

		if ($chatId <= 0 || $userId <= 0 || $dictationId === '')
		{
			return;
		}

		$event = new DictationEvent(
			Chat::getInstance($chatId),
			$userId,
			$dictationId,
			$errorCode === null ? DictationStatus::Success : DictationStatus::Error,
			$text,
			$errorCode,
			$customData,
		);

		$event->send();
	}

	private function findTextError(string $text): ?string
	{
		if ($text === '')
		{
			return CopilotError::TRANSCRIPTION_TEXT_ERROR;
		}

		if (mb_strlen($text) > DictationManager::MAX_DICTATION_CHARS)
		{
			return CopilotError::MAX_TRANSCRIPTION_CHARS;
		}

		return null;
	}

	/**
	 * The engine names its refusals by codes the clients already know; a failure that carries no
	 * code of its own says nothing to them and becomes the service error.
	 */
	private function resolveErrorCode(mixed $error): string
	{
		if (!$error instanceof Error)
		{
			return CopilotError::TRANSCRIPTION_SERVICE_ERROR;
		}

		$code = (string)$error->getCode();

		return $code === '' || $code === '0' ? CopilotError::TRANSCRIPTION_SERVICE_ERROR : $code;
	}

	private function getContextParameters(): array
	{
		$engine = $this->event->getParameter('engine');
		if (!$engine instanceof IEngine)
		{
			return [];
		}

		$parameters = $engine->getContext()->getParameters();

		return is_array($parameters) ? $parameters : [];
	}
}
