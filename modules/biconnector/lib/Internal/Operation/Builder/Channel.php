<?php

namespace Bitrix\BIConnector\Internal\Operation\Builder;

enum Channel: string
{
	case Web = 'web';
	case Mcp = 'mcp';
	case Rest = 'rest';
}
