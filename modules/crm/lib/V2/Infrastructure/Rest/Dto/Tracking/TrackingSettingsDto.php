<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Infrastructure\Rest\Dto\Tracking;

use Bitrix\Rest\V3\Attribute\Description;
use Bitrix\Rest\V3\Attribute\Editable;
use Bitrix\Rest\V3\Attribute\Title;
use Bitrix\Rest\V3\Dto\Dto;

/**
 * The external contract of the settings of the end-to-end analytics: the attribution window, the window for the
 * deals and the leads made outside the sites, the social networks by the referral domain and the deal field of the
 * remote orders.
 *
 * A write takes the passed settings alone; a setting that is not passed keeps its value. The answer is every
 * setting. The fields are editable by the action set: the schema of the tool of MCP and the documentation take the
 * editable fields of a method by the name of its action.
 */
#[Title('CRM tracking settings')]
final class TrackingSettingsDto extends Dto
{
	#[Editable(['set'])]
	#[Description(
		'Attribution window in days, an integer from 1 to 180: how long a visit gives its source to the deals and'
		. ' the leads after it. 28 until the settings are saved.'
	)]
	public int $attributionWindow;

	#[Editable(['set'])]
	#[Description(
		'Whether a deal or a lead made outside the sites takes the source of its contact or company registered'
		. ' within the attribution window. True until the settings are saved.'
	)]
	public bool $isOfflineAttributionUsed;

	#[Editable(['set'])]
	#[Description(
		'Whether a visit from a social network without utm_source gets its source by the referral domain. True'
		. ' until the settings are saved.'
	)]
	public bool $isSocialRefDomainUsed;

	#[Editable(['set'])]
	#[Description(
		'Code of the user field of the deal the remote orders are bound by: a field of the type string or integer'
		. ' shown in the filter of the deals. Null when no field is set: the channel of the orders is not set up.'
		. ' Null or an empty string passed resets the field.'
	)]
	public ?string $orderFieldCode;
}
