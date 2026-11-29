<?php

namespace Bitrix\Sign\Result\Operation\Rest;

use Bitrix\Sign\Result\SuccessResult;

final class ListSendableTemplatesResult extends SuccessResult
{
	/**
	 * @param list<array{
	 *     uid: string,
	 *     title: string,
	 *     companyId: ?int,
	 *     companyName: ?string,
	 *     regionDocumentType: ?string,
	 * }> $items
	 */
	public function __construct(
		public readonly array $items,
	)
	{
		parent::__construct();
	}
}
