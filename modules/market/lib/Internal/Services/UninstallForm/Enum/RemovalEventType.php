<?php

declare(strict_types=1);

namespace Bitrix\Market\Internal\Services\UninstallForm\Enum;

enum RemovalEventType: string
{
	case SimilarBlockShown = 'similar_block_shown';
	case SimilarAppClicked = 'similar_app_clicked';
	case AppRemovalReason = 'app_removal_reason';
}
