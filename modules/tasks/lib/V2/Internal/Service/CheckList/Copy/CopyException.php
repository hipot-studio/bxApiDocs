<?php

declare(strict_types=1);

namespace Bitrix\Tasks\V2\Internal\Service\CheckList\Copy;

use Bitrix\Main\Localization\Loc;
use Bitrix\Tasks\CheckList\Exception\CheckListException;
use Throwable;

class CopyException extends CheckListException
{
	public const CODE_INVALID_REQUEST = 'INVALID_REQUEST';
	public const CODE_INVALID_DRAFT = 'INVALID_DRAFT';
	public const CODE_SOURCE_NOT_FOUND = 'SOURCE_NOT_FOUND';
	public const CODE_SOURCE_CHANGED = 'SOURCE_CHANGED';
	public const CODE_COPY_FAILED = 'COPY_FAILED';

	private function __construct(
		private readonly string $errorCode,
		string $message,
		?Throwable $previous = null,
	)
	{
		parent::__construct($message, 0, $previous);
	}

	public static function invalidRequest(): self
	{
		return new self(
			self::CODE_INVALID_REQUEST,
			(string)Loc::getMessage('TASKS_CHECKLIST_COPY_ERROR_INVALID_REQUEST'),
		);
	}

	public static function invalidDraft(): self
	{
		return new self(
			self::CODE_INVALID_DRAFT,
			(string)Loc::getMessage('TASKS_CHECKLIST_COPY_ERROR_INVALID_DRAFT'),
		);
	}

	public static function sourceNotFound(): self
	{
		return new self(
			self::CODE_SOURCE_NOT_FOUND,
			(string)Loc::getMessage('TASKS_CHECKLIST_COPY_ERROR_SOURCE_NOT_FOUND'),
		);
	}

	public static function sourceChanged(): self
	{
		return new self(
			self::CODE_SOURCE_CHANGED,
			(string)Loc::getMessage('TASKS_CHECKLIST_COPY_ERROR_SOURCE_CHANGED'),
		);
	}

	public static function copyFailed(?Throwable $previous = null): self
	{
		return new self(
			self::CODE_COPY_FAILED,
			(string)Loc::getMessage('TASKS_CHECKLIST_COPY_ERROR_COPY_FAILED'),
			$previous,
		);
	}

	public function getErrorCode(): string
	{
		return $this->errorCode;
	}
}
