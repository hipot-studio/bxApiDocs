<?php

declare(strict_types=1);

namespace Bitrix\Rest\Internal\Exception\Integration;

use Bitrix\Main;
use Bitrix\Rest\Internal\Exception\ExceptionInterface;

class IntegrationComponentException extends Main\SystemException implements ExceptionInterface
{
	/**
	 * @param Main\Error[] $errors
	 */
	public function __construct(
		private readonly array $errors,
		private readonly ?int $entityId = null,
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

	public static function fromSystemException(Main\SystemException $exception): self
	{
		return new self([
			new Main\Error($exception->getCode() . ': ' . $exception->getMessage()),
		]);
	}

	/**
	 * @return Main\Error[]
	 */
	public function getErrors(): array
	{
		return $this->errors;
	}

	public function getEntityId(): ?int
	{
		return $this->entityId;
	}
}
