<?php

declare(strict_types=1);

namespace Bitrix\Sign\Rest\V3\Service\B2e;

use Bitrix\Main;
use Bitrix\Sign\Rest\V3\DomainErrorRegistry;
use Bitrix\Sign\Rest\V3\Exception\ErrorCode;
use Bitrix\Sign\Rest\V3\Exception\SignRestException;
use Bitrix\Sign\Type\B2e\LegalInfo\UpdateErrorCode;

/**
 * Refusals of the write of the legal data. An internal error is not the registry's: the mapper answers
 * it without details.
 */
final class LegalErrorRegistry implements DomainErrorRegistry
{
	public function map(Main\Error $error): ?SignRestException
	{
		return match (UpdateErrorCode::tryFrom((string)$error->getCode()))
		{
			UpdateErrorCode::USER_NOT_FOUND => SignRestException::fromCode(ErrorCode::LegalUserNotFound),
			UpdateErrorCode::USER_INACTIVE => SignRestException::fromCode(ErrorCode::LegalUserInactive),
			UpdateErrorCode::USER_NOT_SUPPORTED => SignRestException::fromCode(ErrorCode::LegalUserNotSupported),
			UpdateErrorCode::FIELDS_INVALID => SignRestException::fromCode(
				ErrorCode::LegalFieldsInvalid,
				validation: $this->readFieldErrors($error),
			),
			default => null,
		};
	}

	/**
	 * @return list<array{field: string, code: string}>
	 */
	private function readFieldErrors(Main\Error $error): array
	{
		$fieldErrors = $error->getCustomData()['fields'] ?? [];

		return is_array($fieldErrors) ? array_values($fieldErrors) : [];
	}
}
