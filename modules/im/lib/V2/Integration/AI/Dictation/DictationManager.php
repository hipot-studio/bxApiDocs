<?php

declare(strict_types=1);

namespace Bitrix\Im\V2\Integration\AI\Dictation;

use Bitrix\AI\Config;
use Bitrix\AI\Context;
use Bitrix\AI\Engine;
use Bitrix\AI\Payload\Audio;
use Bitrix\AI\Tuning\Manager;
use Bitrix\Im\V2\Chat;
use Bitrix\Im\V2\Integration\AI\CopilotError;
use Bitrix\Im\V2\Integration\AI\Restriction;
use Bitrix\Im\V2\Result;
use Bitrix\Main\Engine\UrlManager;
use Bitrix\Main\Error;
use Bitrix\Main\Loader;
use Bitrix\Main\UuidGenerator;
use Bitrix\Main\Web\Uri;

/**
 * Dictation goes to the same engine as the recognition of a chat file, but by a path of its own:
 * its own context id, its own storage and its own answer. Nothing of it reaches the chat - the text
 * comes back to the author alone, @see \Bitrix\Im\V2\Integration\AI\Queue\DictationJob
 */
class DictationManager
{
	public const CONTEXT_ID = 'chat_dictation';
	public const MAX_RECORD_SIZE = 26214400;
	public const MAX_DICTATION_CHARS = 20000;

	private const MODULE_ID = 'im';
	private const LIMIT_ERROR_CODE_PREFIX = 'LIMIT_IS_EXCEEDED';
	// every client records m4a, while the stored file is typed as application/octet-stream
	private const RECORD_CONTENT_TYPE = 'audio/mp4';

	private DictationAvailability $availability;
	private DictationStorage $storage;

	public function __construct(?DictationAvailability $availability = null, ?DictationStorage $storage = null)
	{
		$this->availability = $availability ?? new DictationAvailability();
		$this->storage = $storage ?? new DictationStorage();
	}

	/**
	 * @param string $content the record as the client sends it: the m4a in base64.
	 * @return Result result: ['dictationId' => string] - the name the answer of the engine comes
	 *         back under.
	 */
	public function start(Chat $chat, int $userId, string $content): Result
	{
		$result = new Result();

		$availabilityResult = $this->availability->check($chat, $userId);
		if (!$availabilityResult->isSuccess())
		{
			return $result->addErrors($availabilityResult->getErrors());
		}

		// the encoded string is measured before decoding it: an oversized request costs no memory
		if (strlen($content) > self::getMaxEncodedRecordSize())
		{
			return $result->addError(new DictationError(DictationError::RECORD_TOO_LARGE));
		}

		$record = base64_decode($content, true);
		if ($record === false || $record === '')
		{
			return $result->addError(new DictationError(DictationError::EMPTY_RECORD));
		}

		if (strlen($record) > self::MAX_RECORD_SIZE)
		{
			return $result->addError(new DictationError(DictationError::RECORD_TOO_LARGE));
		}

		$storeResult = $this->storage->store($userId, $record);
		if (!$storeResult->isSuccess())
		{
			return $result->addErrors($storeResult->getErrors());
		}

		$storedRecord = $storeResult->getResult();
		$diskFileId = (int)($storedRecord['diskFileId'] ?? 0);
		$dictationId = UuidGenerator::generateV4();

		$queueResult = $this->queue(
			$chat,
			$userId,
			$dictationId,
			$diskFileId,
			(int)($storedRecord['fileId'] ?? 0),
		);

		if (!$queueResult->isSuccess())
		{
			// nothing will ever answer for this record, so it goes now and not with the sweep
			$this->storage->drop($diskFileId);

			return $result->addErrors($queueResult->getErrors());
		}

		return $result->setResult(['dictationId' => $dictationId]);
	}

	private function queue(Chat $chat, int $userId, string $dictationId, int $diskFileId, int $fileId): Result
	{
		$result = new Result();

		if (!Loader::includeModule('ai'))
		{
			return $result->addError(new CopilotError(CopilotError::AI_NOT_INSTALLED));
		}

		$file = $this->getFileData($fileId);
		if ($file === null)
		{
			return $result->addError(new DictationError(DictationError::QUEUE_FAILED));
		}

		$context = new Context(self::MODULE_ID, self::CONTEXT_ID);
		$context->setParameters([
			'dictationId' => $dictationId,
			'userId' => $userId,
			'chatId' => (int)$chat->getId(),
			'diskFileId' => $diskFileId,
			'fileId' => $fileId,
		]);

		$engine = $this->getEngine($context);
		if ($engine === null)
		{
			return $result->addError(new CopilotError(CopilotError::TRANSCRIPTION_SERVICE_ERROR));
		}

		$payload = (new Audio($this->buildFileUri($file)))
			->setMarkers(['type' => self::RECORD_CONTENT_TYPE])
		;

		$engine
			->setPayload($payload)
			->onError(function (Error $engineError) use ($result) {
				$result->addError($this->convertEngineError($engineError));
			})
			->completionsInQueue()
		;

		return $result;
	}

	/**
	 * The provider is portal-wide and is the one recognition of a chat file uses,
	 * @see \Bitrix\Im\V2\Integration\AI\Transcription\TranscribeManager::getEngine()
	 */
	protected function getEngine(Context $context): ?Engine
	{
		$engineName = (string)((new Manager())->getItem(Restriction::SETTING_TRANSCRIPTION_PROVIDER)?->getValue() ?? '');

		return $engineName === '' ? null : Engine::getByCode($engineName, $context);
	}

	/**
	 * @return array{SRC: string}|null the portal file the engine is sent to,
	 *         null when it has no address to be downloaded by.
	 */
	protected function getFileData(int $fileId): ?array
	{
		$file = \CFile::GetFileArray($fileId);

		return empty($file['SRC']) ? null : $file;
	}

	/**
	 * The engine downloads the record on its own, so a portal-relative path gets the public address
	 * of the portal in front of it.
	 */
	private function buildFileUri(array $file): string
	{
		$fileUri = new Uri($file['SRC']);

		if (empty($fileUri->getHost()))
		{
			$host = Config::getValue('public_url') ?: UrlManager::getInstance()->getHostUrl();
			$fileUri = (new Uri($host))->setPath($file['SRC']);
		}

		return $fileUri->getUri();
	}

	/**
	 * An exhausted AI resource is named by the engine with one of several codes of a single family,
	 * @see \Bitrix\AI\Engine::throwErrorLimit() - all of them keep the code of the engine and the
	 * custom data behind it, where the message and the code of the subscription slider come from.
	 * Every other refusal of the engine is the same service error recognition answers with.
	 */
	private function convertEngineError(Error $engineError): CopilotError
	{
		$code = (string)$engineError->getCode();

		if (!str_starts_with($code, self::LIMIT_ERROR_CODE_PREFIX))
		{
			return new CopilotError(CopilotError::TRANSCRIPTION_SERVICE_ERROR);
		}

		$customData = $engineError->getCustomData();

		return new CopilotError($code, $engineError->getMessage(), is_array($customData) ? $customData : []);
	}

	private static function getMaxEncodedRecordSize(): int
	{
		return (int)ceil(self::MAX_RECORD_SIZE * 4 / 3);
	}
}
