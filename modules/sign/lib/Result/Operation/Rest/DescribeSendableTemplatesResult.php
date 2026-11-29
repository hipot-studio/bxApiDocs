<?php

namespace Bitrix\Sign\Result\Operation\Rest;

use Bitrix\Sign\Result\SuccessResult;

final class DescribeSendableTemplatesResult extends SuccessResult
{
	/**
	 * @param array<int, array{
	 *     uid: string,
	 *     title: string,
	 *     companyId: ?int,
	 *     companyName: ?string,
	 *     regionDocumentType: ?string,
	 * }> $itemsByTemplateId in the order of the templates given
	 * @param list<int> $droppedIds templates that failed the access check
	 */
	public function __construct(
		public readonly array $itemsByTemplateId,
		public readonly array $droppedIds,
	)
	{
		parent::__construct();
	}
}
