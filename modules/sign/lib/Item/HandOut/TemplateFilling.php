<?php

namespace Bitrix\Sign\Item\HandOut;

use Bitrix\Sign\Item;

/**
 * What the template of a hand-out document knows that the document itself does not carry: the
 * company of the template with its requisites preset, the number and the date of the document, and
 * the representative of every recipient.
 */
final class TemplateFilling
{
	/**
	 * @param Item\Document $document the hand-out document with the company and the external fields of
	 *                                the template; never saved
	 * @param array<int, int> $representativeIds representative user identifier by recipient user
	 *                                           identifier; a recipient nobody represents is left out
	 * @param int|null $templateHcmLinkCompanyId the HCM link of the template - the blocks of 1C
	 *                                           placeholders are made in it; the copy is not filled from 1C
	 */
	public function __construct(
		public readonly Item\Document $document,
		public readonly ?int $companyPresetId,
		public readonly array $representativeIds,
		public readonly ?int $templateHcmLinkCompanyId = null,
		public readonly array $documentFields = [],
		public readonly bool $hasCompanySide = true,
	)
	{
	}
}
