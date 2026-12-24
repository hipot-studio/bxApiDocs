<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\Rest;

use Bitrix\Main\Application;
use CEventLog;

class SignedUserAuthAuditor
{
	private const AUDIT_TYPE_PREFIX = 'AIASSISTANT_SIGNED_USER_AUTH_';
	private const MODULE_ID = 'aiassistant';

	public function logFailure(
		string $reason,
		?int $userId,
		?string $method,
	): void
	{
		CEventLog::Add([
			'SEVERITY' => 'SECURITY',
			'AUDIT_TYPE_ID' => self::AUDIT_TYPE_PREFIX . $reason,
			'MODULE_ID' => self::MODULE_ID,
			'ITEM_ID' => $userId !== null ? (string)$userId : '',
			'DESCRIPTION' => $this->encodeDescription([
				'reason' => $reason,
				'method' => $method,
				'remoteAddr' => $this->getRemoteAddr(),
			]),
		]);
	}

	private function getRemoteAddr(): string
	{
		$request = Application::getInstance()->getContext()->getRequest();

		return (string)($request->getRemoteAddress() ?? '');
	}

	private function encodeDescription(array $context): string
	{
		try
		{
			return json_encode($context, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
		}
		catch (\JsonException)
		{
			return '';
		}
	}
}
