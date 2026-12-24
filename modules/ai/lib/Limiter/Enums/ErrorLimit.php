<?php declare(strict_types=1);

namespace Bitrix\AI\Limiter\Enums;

enum ErrorLimit: string
{
	case PROMO_LIMIT = 'PROMO_LIMIT';
	case BAAS_LIMIT = 'BAAS_LIMIT';
	case BAAS_RATE_LIMIT = 'BAAS_RATE_LIMIT';
	case RATE_LIMIT = 'RATE_LIMIT';
	/** The limit could not be checked or charged; not a limit that is exceeded. */
	case ACCOUNTING_UNAVAILABLE = 'ACCOUNTING_UNAVAILABLE';
}
