<?php

declare(strict_types=1);

namespace Bitrix\Sign\Rest\V3\Controller\B2e\Legal;

use Bitrix\Rest\V3\Attribute\Description;
use Bitrix\Rest\V3\Attribute\DtoType;
use Bitrix\Rest\V3\Attribute\McpTool;
use Bitrix\Rest\V3\Attribute\Title;
use Bitrix\Rest\V3\Dto\DtoCollection;
use Bitrix\Rest\V3\Interaction\Response\ListResponse;
use Bitrix\Sign\Config\LegalInfo;
use Bitrix\Sign\Config\Storage;
use Bitrix\Sign\Rest\V3\Dto\B2e\LegalFieldDto;
use Bitrix\Sign\Rest\V3\Exception\ErrorCode;
use Bitrix\Sign\Rest\V3\Exception\SignRestException;
use Bitrix\Sign\Rest\V3\SignRestController;
use Bitrix\Sign\Service\B2e\LegalInfo\LegalFieldCatalog;

#[DtoType(LegalFieldDto::class)]
final class Field extends SignRestController
{
	#[Title('List the legal fields of employee profiles')]
	#[Description(
		'Returns the legal fields of the portal in the order of the fields list of the template editor: '
		. 'the format of the value, the caption, whether the value can be written and the placeholders '
		. 'of the field for the employee and for the company representative in docx templates. '
		. 'Fields are added and removed by HR at any time, so do not cache the list for long.'
	)]
	// An assistant gets no scenario from the list without the write, and the write is not exported.
	#[McpTool(export: false)]
	public function listAction(): ListResponse
	{
		$items = new DtoCollection(LegalFieldDto::class);
		foreach ((new LegalFieldCatalog())->list() as $descriptor)
		{
			$items->add(LegalFieldDto::fromDescriptor($descriptor));
		}

		return new ListResponse($items);
	}

	protected function checkAvailability(): void
	{
		if (!Storage::instance()->isB2eAvailable())
		{
			throw SignRestException::fromCode(ErrorCode::B2eUnavailable);
		}
	}

	/**
	 * The key owner must be a person: the system account of REST takes over the webhook of a fired employee
	 * together with the groups, and so the rights, of the former owner.
	 */
	protected function checkActionRights(string $action): void
	{
		$keyOwnerId = (int)$this->getCurrentUser()?->getId();
		if (!$this->isPerson($keyOwnerId) || !LegalInfo::canView($keyOwnerId))
		{
			throw SignRestException::fromCode(ErrorCode::LegalAccessDenied);
		}
	}
}
