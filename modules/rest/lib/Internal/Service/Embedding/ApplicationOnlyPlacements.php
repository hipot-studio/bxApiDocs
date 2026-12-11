<?php

declare(strict_types=1);

namespace Bitrix\Rest\Internal\Service\Embedding;

use Bitrix\Rest\Api\UserFieldType;

final class ApplicationOnlyPlacements
{
	public const CODES = [
		UserFieldType::PLACEMENT_UF_TYPE,
		'PAGE_BACKGROUND_WORKER',
		'BI_ANALYTICS_MENU',
		'CONTACT_CENTER',
		'CATALOG_EXTERNAL_PRODUCT',
		'CRM_DETAIL_SEARCH',
		'CRM_REQUISITE_AUTOCOMPLETE',
		'CRM_BANK_DETAIL_AUTOCOMPLETE',
		'CRM_REQUISITE_EDIT_FORM',
		'LANDING_SETTINGS',
		'SETTING_CONNECTOR',
		'REST_APP_URI',
		'HCMLINK_SALARY_VACATION',
	];

	public function contains(string $placement): bool
	{
		return in_array(mb_strtoupper($placement), self::CODES, true);
	}
}
