<?php

namespace Bitrix\Sign\Item\B2e\LegalInfo;

use Bitrix\Sign\Contract;
use Bitrix\Sign\Type\B2e\LegalInfo\FieldErrorCode;

final class LegalValueCheckResult implements Contract\Item
{
	/**
	 * @param array<string, mixed> $normalized
	 * @param array<string, FieldErrorCode> $errors
	 */
	public function __construct(
		public readonly array $normalized,
		public readonly array $errors,
	) {}

	public function isValid(): bool
	{
		return $this->errors === [];
	}

	/**
	 * Codes of the fields and of their errors only, in the order the fields were passed.
	 *
	 * @return list<array{field: string, code: string}>
	 */
	public function toErrorList(): array
	{
		$errorList = [];
		foreach ($this->errors as $fieldCode => $errorCode)
		{
			$errorList[] = [
				'field' => (string)$fieldCode,
				'code' => $errorCode->value,
			];
		}

		return $errorList;
	}
}
