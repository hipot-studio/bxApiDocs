<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Internal\Integration\AiAssistant\Trigger\Action\Summary;

/** @internal */
final class LeadSummaryAction extends AbstractClientSummaryAction
{
	public const TRIGGER_CODE = 'crm.client-summary-lead';
	public const CHAT_ENTITY_TYPE = 'CRM_LEAD';

	public static function getCode(): string
	{
		return self::TRIGGER_CODE;
	}

	protected function chatEntityType(): string
	{
		return self::CHAT_ENTITY_TYPE;
	}
}
