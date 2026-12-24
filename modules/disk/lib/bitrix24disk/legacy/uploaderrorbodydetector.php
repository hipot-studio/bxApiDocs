<?php

namespace Bitrix\Disk\Bitrix24Disk\Legacy;

use Bitrix\Disk\Bitrix24Disk\TmpFile;
use Bitrix\Main\Web\HttpClient;
use Bitrix\Main\Web\Json;

/**
 * Tells an upload that is the body of an error answer of the server, not content. A desktop client that does
 * not check the status of a download writes such a body into the file (the JSON of a limiter of the cloud, or
 * of the old API itself) and sends it back as the new content of the file.
 */
class UploadErrorBodyDetector
{
	/** An error answer is small: a larger upload is content. */
	public const MAX_SIZE = 4096;

	private const ERROR_STATUSES = [
		'error',
		'denied',
		'access_denied',
		'not_found',
		'old_version',
		'non_unique_name',
		'too_big',
		'no_space',
		'try_later',
		'locked',
		'chunk_error',
		'error_token_sid',
		'format_restricted',
	];

	private const STATUS_ANSWER_FIELDS = [
		'status',
		'message',
		'errors',
		'error',
		'error_description',
		'code',
		'detail',
		'file',
	];

	private const READ_TIMEOUT_SECONDS = 5;

	private const ERROR_CODE_PATTERN = '/^[A-Z][A-Z0-9]*(?:_[A-Z0-9]+)+$/';

	/**
	 * @param TmpFile $tmpFile The upload.
	 * @param string $fileName The name of the file the upload is written to.
	 * @param string ...$otherNames Other names the file has around the save (before a rename).
	 * @return bool
	 */
	public function isErrorBody(TmpFile $tmpFile, string $fileName, string ...$otherNames): bool
	{
		// A file that is JSON by name may hold such a text for its own sake.
		foreach ([$fileName, ...$otherNames] as $name)
		{
			if (mb_strtolower((string)pathinfo($name, PATHINFO_EXTENSION)) === 'json')
			{
				return false;
			}
		}

		$size = $tmpFile->getSize();
		if ($size !== null && $size !== '' && (int)$size > self::MAX_SIZE)
		{
			return false;
		}

		$bytes = $this->readSmallUpload($tmpFile);
		if ($bytes === null || $bytes === '' || strlen($bytes) > self::MAX_SIZE)
		{
			return false;
		}

		try
		{
			$answer = Json::decode($bytes);
		}
		catch (\Throwable)
		{
			return false;
		}

		if (!is_array($answer) || $answer === [] || array_is_list($answer))
		{
			return false;
		}

		// The shapes of real answers: an error code of the server (QUERY_LIMIT_EXCEEDED) or an error with its
		// description, an error object with its code or message.
		$error = $answer['error'] ?? null;
		if (
			is_string($error)
			&& (preg_match(self::ERROR_CODE_PATTERN, $error) || is_string($answer['error_description'] ?? null))
		)
		{
			return true;
		}
		if (is_array($error) && (isset($error['code']) || isset($error['message'])))
		{
			return true;
		}

		// An answer of the old API holds only its own fields: a record of a log with a status holds others.
		$status = $answer['status'] ?? null;

		return
			is_string($status)
			&& in_array($status, self::ERROR_STATUSES, true)
			&& array_diff(array_keys($answer), self::STATUS_ANSWER_FIELDS) === []
			&& $this->hasShapesOfAnswerFields($answer)
		;
	}

	/**
	 * The fields of an answer of the API have their own shapes (JSON decodes objects and lists alike into
	 * arrays): the card of a file is an object with its id, the errors and the detail are lists of objects with
	 * a message, the message is a text.
	 */
	private function hasShapesOfAnswerFields(array $answer): bool
	{
		if (array_key_exists('message', $answer) && !is_string($answer['message']))
		{
			return false;
		}
		if (array_key_exists('file', $answer) && !$this->isObjectWith($answer['file'], 'id'))
		{
			return false;
		}
		foreach (['errors', 'detail'] as $listField)
		{
			if (array_key_exists($listField, $answer) && !$this->isListOfErrors($answer[$listField]))
			{
				return false;
			}
		}

		return true;
	}

	private function isObjectWith(mixed $value, string $key): bool
	{
		return is_array($value) && $value !== [] && !array_is_list($value) && array_key_exists($key, $value);
	}

	private function isListOfErrors(mixed $value): bool
	{
		if (!is_array($value) || !array_is_list($value))
		{
			return false;
		}
		foreach ($value as $error)
		{
			if (!$this->isObjectWith($error, 'message') || !is_string($error['message']))
			{
				return false;
			}
		}

		return true;
	}

	/**
	 * Returns the bytes of an upload no larger than MAX_SIZE, or null if they cannot be read.
	 */
	protected function readSmallUpload(TmpFile $tmpFile): ?string
	{
		$path = (string)$tmpFile->getAbsolutePath();
		if ($path === '')
		{
			return null;
		}

		if (!$tmpFile->isCloud())
		{
			if (!is_file($path) || filesize($path) > self::MAX_SIZE)
			{
				return null;
			}
			$bytes = file_get_contents($path, false, null, 0, self::MAX_SIZE + 1);

			return is_string($bytes) ? $bytes : null;
		}

		$httpClient = $this->makeHttpClient();
		// The size of an upload without Content-Range is not known: the body is not read past the limit.
		$httpClient->setBodyLengthMax(self::MAX_SIZE + 1);
		$bytes = $httpClient->get($path);
		if ($httpClient->getStatus() !== 200 || !is_string($bytes))
		{
			return null;
		}

		return $bytes;
	}

	protected function makeHttpClient(): HttpClient
	{
		return new HttpClient([
			'socketTimeout' => self::READ_TIMEOUT_SECONDS,
			'streamTimeout' => self::READ_TIMEOUT_SECONDS,
		]);
	}
}
