<?php

namespace Bitrix\Sign\Type\HandOut;

/**
 * How the documents of a hand-out operation reach their recipient. The values are the ones the run
 * request carries (API-01), so what the client sends is stored as it came.
 */
enum DeliveryMethod: string
{
	case Chat = 'chat';
	case Archive = 'archive';
}
