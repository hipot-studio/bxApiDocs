<?php

declare(strict_types=1);

namespace Bitrix\Sign\Rest\V3;

use Bitrix\Main;
use Bitrix\Rest\V3\Exception\Internal\InternalException;
use Bitrix\Rest\V3\Exception\RestException;
use Bitrix\Sign\Rest\V3\Exception\SignRestException;
use Bitrix\Sign\Service\Container;
use Psr\Log\LoggerAwareInterface;
use Psr\Log\LoggerAwareTrait;
use Psr\Log\LoggerInterface;

/**
 * Turns a failed domain result into a refusal of the REST contract.
 *
 * An error no registry knows is answered as a bare internal error: texts of domain errors may carry
 * personal data and are written to the log instead of the answer.
 */
final class DomainExceptionMapper implements LoggerAwareInterface
{
	use LoggerAwareTrait;

	/** @var list<DomainErrorRegistry> */
	private readonly array $registries;

	public function __construct(DomainErrorRegistry ...$registries)
	{
		$this->registries = array_values($registries);
	}

	public function map(Main\Result $result): ?SignRestException
	{
		foreach ($result->getErrors() as $error)
		{
			foreach ($this->registries as $registry)
			{
				$exception = $registry->map($error);
				if ($exception !== null)
				{
					return $exception;
				}
			}
		}

		return null;
	}

	public function toRestException(Main\Result $result): RestException
	{
		$exception = $this->map($result);
		if ($exception !== null)
		{
			return $exception;
		}

		$errors = [];
		$codes = [];
		foreach ($result->getErrors() as $error)
		{
			$errors[] = ['code' => $error->getCode(), 'message' => $error->getMessage()];
			$codes[] = (string)$error->getCode();
		}

		$this->getLogger()->error('Unmapped domain errors of a REST v3 call: {errors}', ['errors' => $errors]);

		return new InternalException(
			new Main\SystemException('Unmapped domain errors of a REST v3 call: ' . implode(', ', $codes)),
		);
	}

	private function getLogger(): LoggerInterface
	{
		return $this->logger ??= Container::instance()->getLogger('Rest');
	}
}
