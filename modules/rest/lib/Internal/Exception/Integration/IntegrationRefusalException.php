<?php

declare(strict_types=1);

namespace Bitrix\Rest\Internal\Exception\Integration;

use Bitrix\Main;
use Bitrix\Rest\Internal\Exception\ExceptionInterface;

class IntegrationRefusalException extends Main\SystemException implements ExceptionInterface
{
	public function __construct(private readonly Main\Error $error)
	{
		parent::__construct($error->getMessage());
	}

	public function getError(): Main\Error
	{
		return $this->error;
	}
}
