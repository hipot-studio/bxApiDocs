<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Infrastructure\Rest\Dto\Tracking;

use Bitrix\Crm\V2\Infrastructure\Rest\Validation\Rule\ElementsType;
use Bitrix\Main\Validation\Rule\Enum\Type;
use Bitrix\Rest\V3\Attribute\Description;
use Bitrix\Rest\V3\Attribute\Editable;
use Bitrix\Rest\V3\Attribute\ElementType;
use Bitrix\Rest\V3\Attribute\Required;
use Bitrix\Rest\V3\Attribute\Title;
use Bitrix\Rest\V3\Dto\Dto;

/**
 * The external contract of an external site as a point of tracking: a site the call tracker of the end-to-end
 * analytics serves.
 *
 * A write takes the address, the flags and the two lists; a field that is not passed keeps its value, and a new
 * site gets the values the form of the editor offers. The host comes from the address, and whether the code of the
 * tracker was found on the site is answered by a read and never written.
 */
#[Title('CRM tracking site')]
final class SiteDto extends Dto
{
	#[Description('Identifier of the site.')]
	public int $id;

	#[Description('Host of the address of the site, unique among the sites.')]
	public string $host;

	#[Editable(['add', 'update'])]
	#[Required(['add'])]
	#[Description(
		'Address of the site: only an http or https URL with a host is taken, for example https://example.com/. The'
		. ' host must not belong to another site, active or not; a fragment is dropped. The stored address, with the'
		. ' scheme and the host and without the fragment, is at most 255 characters; a longer one is refused and'
		. ' nothing is written. A new host or address makes the site not installed.'
	)]
	public string $address;

	#[Editable(['add', 'update'])]
	#[Description('Whether the site is active. A new site is active unless false is passed.')]
	public bool $isActive;

	#[Description(
		'Whether the code of the call tracker was found on the site. False for a new site and after a change of'
		. ' the address.'
	)]
	public bool $isInstalled;

	#[Editable(['add', 'update'])]
	#[ElementType('string')]
	#[ElementsType(Type::String)]
	#[Description(
		'Phone numbers on the pages of the site that the call tracker replaces. A write replaces the whole list:'
		. ' values are trimmed, an empty one is kept, the format is not checked; a value longer than 30 characters'
		. ' before trim is refused.'
	)]
	public array $phones;

	#[Editable(['add', 'update'])]
	#[ElementType('string')]
	#[ElementsType(Type::String)]
	#[Description(
		'Emails on the pages of the site that the call tracker replaces. A write replaces the whole list: values'
		. ' are trimmed; a value that is not an email is refused.'
	)]
	public array $emails;

	#[Editable(['add', 'update'])]
	#[Description(
		'Whether the numbers written as plain text on the pages are replaced as well as the links. True for a new'
		. ' site unless false is passed.'
	)]
	public bool $replaceText;

	#[Editable(['add', 'update'])]
	#[Description(
		'Whether the numbers and the emails found in the text of the pages become links. True for a new site'
		. ' unless false is passed.'
	)]
	public bool $enrichText;

	#[Editable(['add', 'update'])]
	#[Description(
		'Whether duplicates are hidden: when two numbers next to each other are replaced with the same one, the'
		. ' second is hidden. True for a new site unless false is passed.'
	)]
	public bool $resolveDuplicates;
}
