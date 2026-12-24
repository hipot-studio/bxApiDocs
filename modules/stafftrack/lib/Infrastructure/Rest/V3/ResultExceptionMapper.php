<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Infrastructure\Rest\V3;

use Bitrix\Main\Error;
use Bitrix\Main\Result;
use Bitrix\Main\SystemException;
use Bitrix\Rest\V3\Exception\Internal\InternalException;
use Bitrix\Rest\V3\Exception\RestException;
use Bitrix\Rest\V3\Exception\Validation\RequestValidationException;
use Bitrix\StaffTrack\Infrastructure\Rest\V3\Exception\RestAccessDeniedException;
use Bitrix\StaffTrack\Infrastructure\Rest\V3\Exception\RestConflictException;
use Bitrix\StaffTrack\Infrastructure\Rest\V3\Exception\RestNotFoundException;

final class ResultExceptionMapper
{
	/**
	 * @throws RestException
	 */
	public function throwIfFailed(Result $result, ResultErrorMap $map, string $denyReason, int $entityId = 0): void
	{
		if ($result->isSuccess())
		{
			return;
		}

		$errors = $result->getErrors();

		if ($this->findCode($errors, $map->notFoundCodes) !== null)
		{
			throw new RestNotFoundException($entityId);
		}

		if ($this->findCode($errors, $map->accessDeniedCodes) !== null)
		{
			throw new RestAccessDeniedException($denyReason);
		}

		$validationErrors = $this->toValidationErrors($errors, $map->validationFieldByCode);
		if ($validationErrors !== [])
		{
			throw new RequestValidationException($validationErrors);
		}

		$conflictCode = $this->findCode($errors, $map->conflictCodes);
		if ($conflictCode !== null)
		{
			throw new RestConflictException($conflictCode);
		}

		throw new InternalException(new SystemException($this->describe($errors)));
	}

	/**
	 * @param Error[] $errors
	 * @param string[] $codes
	 */
	private function findCode(array $errors, array $codes): ?string
	{
		foreach ($errors as $error)
		{
			$code = (string)$error->getCode();
			if (in_array($code, $codes, true))
			{
				return $code;
			}
		}

		return null;
	}

	/**
	 * @param Error[] $errors
	 * @param array<string, string> $fieldByCode
	 * @return Error[]
	 */
	private function toValidationErrors(array $errors, array $fieldByCode): array
	{
		$validationErrors = [];
		foreach ($errors as $error)
		{
			$code = (string)$error->getCode();
			if (!array_key_exists($code, $fieldByCode))
			{
				continue;
			}

			$validationErrors[] = new Error($error->getMessage(), $fieldByCode[$code]);
		}

		return $validationErrors;
	}

	/**
	 * @param Error[] $errors
	 */
	private function describe(array $errors): string
	{
		$parts = [];
		foreach ($errors as $error)
		{
			$parts[] = $error->getCode() . ': ' . $error->getMessage();
		}

		return implode('; ', $parts);
	}
}
