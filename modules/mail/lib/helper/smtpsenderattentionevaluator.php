<?php

namespace Bitrix\Mail\Helper;

class SmtpSenderAttentionEvaluator
{
	public function evaluate(array $sender, ?array $owner, ?array $mailbox, ?array $authState = null): array
	{
		$reasons = [];
		if ($owner === null)
		{
			$reasons[] = 'OWNER_MISSING';
		}
		elseif (($owner['ACTIVE'] ?? '') !== 'Y')
		{
			$reasons[] = 'OWNER_INACTIVE';
		}
		$linked = ($sender['parentModuleId'] ?? '') === 'mail' && (int)($sender['parentId'] ?? 0) > 0;
		if ($linked)
		{
			if ($mailbox === null)
			{
				$reasons[] = 'MAILBOX_MISSING';
			}
			elseif (($mailbox['ACTIVE'] ?? '') !== 'Y')
			{
				$reasons[] = 'MAILBOX_INACTIVE';
			}
		}
		$authEvidence = [
			'status' => 'unknown',
			'source' => null,
			'checkedAt' => null,
		];
		if (in_array($authState['status'] ?? null, ['failed', 'pending'], true))
		{
			$authEvidence['status'] = $authState['status'];
			$authEvidence['source'] = ($authState['source'] ?? null) === 'settings_check'
				? 'settings_check'
				: null;
			$authEvidence['checkedAt'] = is_string($authState['checkedAt'] ?? null)
				? $authState['checkedAt']
				: null;
			$reasons[] = $authState['status'] === 'failed' ? 'SMTP_AUTH_FAILED' : 'SMTP_AUTH_PENDING';
		}
		$restrictions = $linked && $mailbox !== null ? $reasons : [];
		if (($sender['authType'] ?? 'unknown') !== 'password')
		{
			$restrictions[] = ($sender['authType'] ?? '') === 'oauth'
				? 'OAUTH_RECONNECT_REQUIRED' : 'UNKNOWN_AUTH_TYPE';
		}

		return [
			'states' => $reasons === [] ? ['NORMAL'] : ['ATTENTION'],
			'reasons' => $reasons,
			'editability' => [
				'allowedOperations' => $restrictions === [] && (!$linked || $mailbox === null)
					? ['form', 'save', 'delete']
					: ['form', 'delete'],
				'restrictionCodes' => $restrictions,
			],
			'authEvidence' => $authEvidence,
		];
	}
}
