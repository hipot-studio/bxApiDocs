<?php

namespace Bitrix\Sign\Result\Operation\Rest;

use Bitrix\Sign\Item\Document\Template;
use Bitrix\Sign\Result\SuccessResult;

final class TemplateSendRequestResult extends SuccessResult
{
	public function __construct(
		public readonly Template $template,
		public readonly int $signerUserId,
		public readonly int $responsibleUserId,
	)
	{
		parent::__construct();
	}
}
