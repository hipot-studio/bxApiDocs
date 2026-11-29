<?php

namespace Bitrix\Sign\Type\HandOut;

enum ArchiveStatus: string
{
	case Pending = 'pending';
	case Building = 'building';
	case Ready = 'ready';
	case Failed = 'failed';
}
