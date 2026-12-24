<?php

namespace Bitrix\CatalogMobile\Infrastructure\Rest\Request;

use Bitrix\Main\Validation\Rule\NotEmpty;
use Bitrix\Rest\V3\Interaction\Request\Request;

/**
 * Creation of a product by the wizard.
 *
 * The fields are named the way the wizard names them - upper case with underscores - because they are
 * handed to the catalog as they came. The price of a new product arrives as the pair `PRICE` and
 * `CURRENCY`; the change of a product expects it as `PRICES` instead, and the two methods exist apart
 * so that the wrong shape can no longer lose the price without saying a word.
 */
class AddWizardProductRequest extends Request
{
	/** Fields of the product: `IBLOCK_ID` is required, `MORE_PHOTO` carries the photos. */
	#[NotEmpty]
	public array $fields;
}
