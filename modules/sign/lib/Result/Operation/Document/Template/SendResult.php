<?php

namespace Bitrix\Sign\Result\Operation\Document\Template;

use Bitrix\Sign\Item\Document;
use Bitrix\Sign\Item\Member;
use Bitrix\Sign\Result\SuccessResult;

class SendResult extends SuccessResult
{
	/**
	 * @param Member|null $assigneeMember the member of the company side, absent when the company
	 *   accepts the document of the employee without anyone taking part in it
	 */
	public function __construct(
		public Document $newDocument,
		public Member $employeeMember,
		public ?Member $assigneeMember,
	)
	{
		parent::__construct();
	}
}