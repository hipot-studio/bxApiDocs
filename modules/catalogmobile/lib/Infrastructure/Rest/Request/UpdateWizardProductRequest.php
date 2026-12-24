<?php

namespace Bitrix\CatalogMobile\Infrastructure\Rest\Request;

use Bitrix\Main\Validation\Rule\NotEmpty;
use Bitrix\Main\Validation\Rule\PositiveNumber;
use Bitrix\Rest\V3\Interaction\Request\Request;

/**
 * Change of a product by the wizard.
 *
 * The identifier is the one of the trade offer, not of the parent product, and it has to name an
 * existing one: the old layer read zero as "create instead" and a negative number as a refusal with no
 * error at all.
 */
class UpdateWizardProductRequest extends Request
{
	/** Id of the trade offer the wizard has already saved. */
	#[PositiveNumber]
	public int $id;

	/** Fields of the product: the price arrives as `PRICES` by group, `MORE_PHOTO` carries the photos. */
	#[NotEmpty]
	public array $fields;
}
