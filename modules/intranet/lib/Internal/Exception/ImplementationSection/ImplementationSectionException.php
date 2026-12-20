<?php

declare(strict_types=1);

namespace Bitrix\Intranet\Internal\Exception\ImplementationSection;

use Bitrix\Main\SystemException;

abstract class ImplementationSectionException extends SystemException
{
	public const ERROR_CODE = '';

	public function __construct(string $message = '')
	{
		parent::__construct($message !== '' ? $message : $this->getLocalizedMessage());
	}

	abstract public function getLocalizedMessage(): string;

	public function getErrorCode(): string
	{
		return static::ERROR_CODE;
	}
}
