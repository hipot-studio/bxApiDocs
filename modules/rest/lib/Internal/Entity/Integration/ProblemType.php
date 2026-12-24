<?php

declare(strict_types=1);

namespace Bitrix\Rest\Internal\Entity\Integration;

enum ProblemType: string
{
	case WebhookDeleted = 'WEBHOOK_DELETED';
	case WebhookExpired = 'WEBHOOK_EXPIRED';
	case WebhookInactive = 'WEBHOOK_INACTIVE';
	case ApplicationDeleted = 'APPLICATION_DELETED';
	case ApplicationInactive = 'APPLICATION_INACTIVE';
	case ApplicationNotInstalled = 'APPLICATION_NOT_INSTALLED';
}
