<?php declare(strict_types=1);

namespace Bitrix\AiAssistant\Core\Enum;

use Bitrix\Main\Localization\Loc;

Loc::loadMessages(__FILE__);

enum ErrorMessage: string
{
	case RequestError = 'AIASSISTANT_REQUEST_FAILED';
	case AiServiceError = 'AIASSISTANT_AI_SERVICE_FAILED';
	case TimeoutError = 'AIASSISTANT_REQUEST_TIMEOUT_EXPIRED';
	case QueryLimitExceeded = 'AIASSISTANT_QUERY_LIMIT_EXCEEDED_MSGVER_2';
	case QueryLimitExceededCallAdmin = 'AIASSISTANT_QUERY_LIMIT_EXCEEDED_CALL_ADMIN_MSGVER_1';
	case QueryLimitExceededBaasMarket = 'AIASSISTANT_LIMIT_BAAS_MARKET';
	case QueryLimitExceededBaasMarketRu = 'AIASSISTANT_LIMIT_BAAS_MARKET_RU';
	case QueryLimitExceededBaas = 'AIASSISTANT_LIMIT_BAAS';
}
