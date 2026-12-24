<?php

namespace Bitrix\CatalogMobile\Infrastructure\Rest\Request;

use Bitrix\CatalogMobile\Infrastructure\Rest\WizardType;
use Bitrix\Main\Validation\Rule\InArray;
use Bitrix\Rest\V3\Interaction\Request\Request;

/**
 * Configuration of the product wizard for one of its modes.
 */
class GetWizardConfigRequest extends Request
{
	/** Mode of the wizard: the dictionaries of the answer are chosen by it. */
	#[InArray(WizardType::ALL, strict: true, showValues: true)]
	public string $wizardType;
}
