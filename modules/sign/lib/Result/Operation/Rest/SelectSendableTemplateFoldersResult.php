<?php

namespace Bitrix\Sign\Result\Operation\Rest;

use Bitrix\Sign\Result\SuccessResult;

final class SelectSendableTemplateFoldersResult extends SuccessResult
{
	/**
	 * @param list<array{
	 *     id: int,
	 *     title: string,
	 *     companyId: int,
	 *     companyName: string,
	 *     templates: list<array{
	 *         uid: string,
	 *         title: string,
	 *         companyId: ?int,
	 *         companyName: ?string,
	 *         regionDocumentType: ?string,
	 *     }>,
	 * }> $folders sendable bundles in the order of their ids
	 * @param bool $hasMore candidates are left after the last examined one
	 * @param int|null $lastExaminedId the last candidate examined, a dropped one included; null when there was none
	 */
	public function __construct(
		public readonly array $folders,
		public readonly bool $hasMore,
		public readonly ?int $lastExaminedId,
	)
	{
		parent::__construct();
	}
}
