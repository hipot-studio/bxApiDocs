<?php

declare(strict_types=1);

namespace Bitrix\Vibecodeconnector\Internal\Validation\AiLimits\Validator;

use Bitrix\Main\Validation\ValidationError;
use Bitrix\Main\Validation\ValidationResult;
use Bitrix\Main\Validation\Validator\NotEmptyValidator;
use Bitrix\Main\Validation\Validator\ValidatorInterface;

final class OperationSelectorValidator implements ValidatorInterface
{
	public function validate(mixed $value): ValidationResult
	{
		$result = new ValidationResult();
		if (!is_array($value)
			|| array_diff(array_keys($value), ['operationId', 'requestId', 'requestPortalKey']) !== [])
		{
			return $result->addError(new ValidationError('Invalid operation selector'));
		}
		$operation = array_key_exists('operationId', $value);
		$request = array_key_exists('requestId', $value);
		if ($operation === $request || ($operation && array_key_exists('requestPortalKey', $value)))
		{
			return $result->addError(new ValidationError('Invalid operation selector'));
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
