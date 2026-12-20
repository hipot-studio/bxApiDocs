<?php

declare(strict_types=1);

namespace Bitrix\Vibecodeconnector\Internal\Validation\AiLimits\Rule;

use Attribute;
use Bitrix\Main\Validation\Rule\AbstractPropertyValidationAttribute;
use Bitrix\Vibecodeconnector\Internal\Validation\AiLimits\Validator\ResetParametersValidator;

#[Attribute(Attribute::TARGET_PROPERTY)]
final class ResetParameters extends AbstractPropertyValidationAttribute
{
	protected function getValidators(): array
	{
		return [new ResetParametersValidator()];
	}
}
