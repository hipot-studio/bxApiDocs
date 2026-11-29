<?php

namespace Bitrix\Sign\Contract\Chat\Message;

use Bitrix\Sign\Contract\Chat\Message;

interface HasReason extends Message
{
	// why the company side ended the document, as it was entered
	public function getReason(): string;
}
