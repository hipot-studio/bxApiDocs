<?php

namespace Bitrix\Sign\Item\Api\Document;

use Bitrix\Sign\Item\Api\Response;
use Bitrix\Sign\Item\Protocol\MemberSignatureInfoCollection;

final class ProtocolSignatureInfoResponse extends Response
{
	public function __construct(
		public MemberSignatureInfoCollection $items = new MemberSignatureInfoCollection(),
	)
	{
	}
}
