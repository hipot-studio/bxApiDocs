<?php

declare(strict_types=1);

namespace Bitrix\Vibecodeconnector\Internal\Validation\AiLimits\Validator;

use Bitrix\Main\Validation\ValidationError;
use Bitrix\Main\Validation\ValidationResult;
use Bitrix\Main\Validation\Validator\NotEmptyValidator;
use Bitrix\Main\Validation\Validator\ValidatorInterface;

final class ResetParametersValidator implements ValidatorInterface
{
	public function validate(mixed $value): ValidationResult
	{
		$result = new ValidationResult();
		$required = ['requestId', 'expectedWindows', 'expectedRevision'];
		$fields = [...$required, 'requestPortalKey'];
		if (!is_array($value) || array_diff(array_keys($value), $fields) !== []
			|| array_diff($required, array_keys($value)) !== [])
		{
			return $result->addError(new ValidationError('Invalid reset parameters'));
		}

		if (!ResetOfferValidator::isValid($value['expectedWindows'], $value['expectedRevision']))
		{
			return $result->addError(new ValidationError('Invalid reset offer'));
		}
		if (array_key_exists('requestPortalKey', $value))
		{
			if (!is_string($value['requestPortalKey']))
			{
				return $result->addError(new ValidationError('Invalid request portal key'));
			}
			$portalKey = trim($value['requestPortalKey']);
			$result->addErrors((new NotEmptyValidator(allowZero: true))->validate($portalKey)->getErrors());
		}

		return $result;
	}
}
