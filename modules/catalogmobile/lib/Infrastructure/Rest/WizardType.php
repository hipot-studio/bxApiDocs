<?php

namespace Bitrix\CatalogMobile\Infrastructure\Rest;

/**
 * Mode of the product wizard: it chooses the dictionaries the wizard is answered with.
 *
 * The two values are the whole of the contract. The old layer took any value and answered it with
 * permissions alone, so a typo in the mode looked like a working call with half the answer missing.
 */
final class WizardType
{
	public const STORE = 'store';

	public const CRM = 'crm';

	public const ALL = [self::STORE, self::CRM];
}
