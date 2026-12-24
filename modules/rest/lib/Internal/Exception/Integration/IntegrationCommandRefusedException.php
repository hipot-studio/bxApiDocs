<?php

declare(strict_types=1);

namespace Bitrix\Rest\Internal\Exception\Integration;

use Bitrix\Main;
use Bitrix\Rest\Internal\Exception\ExceptionInterface;

class IntegrationCommandRefusedException extends Main\SystemException implements ExceptionInterface
{
	/**
	 * @param Main\Error[] $errors
	 */
	public function __construct(
		private readonly array $errors,
	)
	{
		parent::__construct(
			implode(
				'; ',
				array_map(
					static fn(Main\Error $error): string => $error->getMessage(),
					$errors,
				),
			),
		);
	}

	/**
	 * @return Main\Error[]
	 */
	public function getErrors(): array
	{
		return $this->errors;
	}
}
