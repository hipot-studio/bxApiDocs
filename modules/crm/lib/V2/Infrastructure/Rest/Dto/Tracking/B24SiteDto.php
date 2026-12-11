<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Infrastructure\Rest\Dto\Tracking;

use Bitrix\Rest\V3\Attribute\Description;
use Bitrix\Rest\V3\Attribute\Editable;
use Bitrix\Rest\V3\Attribute\Required;
use Bitrix\Rest\V3\Attribute\Title;
use Bitrix\Rest\V3\Dto\Dto;

/**
 * The external contract of a site of Bitrix24 as a point of tracking: a page or a store of landing with a domain.
 *
 * An update writes the exclusion alone; the rest belongs to landing and is answered by a read.
 */
#[Title('CRM tracking site of Bitrix24')]
final class B24SiteDto extends Dto
{
	#[Description('Identifier of the site in the sites and stores of Bitrix24.')]
	public int $id;

	#[Description('Name of the site.')]
	public string $title;

	#[Description('Domain of the site.')]
	public string $domain;

	#[Description('Type of the site: page - a site, store - a store.')]
	public string $type;

	#[Description(
		'Code of the channel the visits of the site come through: site24 - a site, crm-shop - a store of the'
		. ' template store_v3, shop24 - any other store.'
	)]
	public string $channelCode;

	#[Editable(['update'])]
	#[Required(['update'])]
	#[Description('Whether the site is excluded from the call tracker of the end-to-end analytics.')]
	public bool $isExcluded;
}
