<?php

namespace Bitrix\Mail\Grid\MailboxSettingsGrid\Row\Assembler\Field\JsFields;

use Bitrix\Main\Localization\Loc;

class EmailWithCounterFieldAssembler extends JsExtensionFieldAssembler
{
	private const EXTENSION_CLASS_NAME = 'EmailWithCounterField';

	/**
	 * @param array $rawValue Raw row data with IS_CONNECTION_REQUEST flag.
	 * @return string HTML with placeholder text.
	 */
	protected function prepareConnectionRequestPlaceholder(array $rawValue): string
	{
		$text = Loc::getMessage('MAIL_MAILBOX_LIST_CONNECTION_REQUEST_PENDING');

		$html = '<div class="mail-mailbox-list-connection-request-email-placeholder">
					<div class="mail__mailbox-list_mailbox-connection-request_placeholder_bordered">
						<i class="ui-icon-set --o-hourglass lalala"></i>
					</div>
					<div class="mail-mailbox-list-connection-request-email-placeholder_text">
						%s
					</div>
				</div>'
		;

		return sprintf($html, htmlspecialcharsbx($text),
		);
	}

	/**
	 * @return array{
	 *     email: string,
	 *     serviceName: string,
	 *     count: int,
	 *     isOverLimit: bool,
	 *     counterHintText: string,
	 * }
	 */
	protected function getRenderParams(array $rawValue): array
	{
		$email = $rawValue['EMAIL'] ?? '';
		$serviceName = $rawValue['SERVICE_NAME'] ?? '';
		$count = $rawValue['COUNTERS']['EMAIL']['value'] ?? 0;
		$isOverLimit = $rawValue['COUNTERS']['EMAIL']['isOverLimit'] ?? false;
		$mailboxId = (int)($rawValue['ID'] ?? 0);
		$senderPage = $rawValue['SMTP_SENDERS'] ?? [];
		$senders = [];
		if ($mailboxId > 0 && is_array($senderPage['items'] ?? null))
		{
			foreach (array_slice($senderPage['items'], 0, 20) as $sender)
			{
				$senderId = (int)($sender['senderId'] ?? 0);
				if ($senderId <= 0 || !is_string($sender['email'] ?? null))
				{
					continue;
				}
				$settingsUrl = $sender['settingsUrl'] ?? null;
				$expectedUrl = ActionFieldAssembler::getSettingsUrl($mailboxId);
				$senders[] = [
					'senderId' => $senderId,
					'email' => $sender['email'],
					'reasons' => array_values(array_intersect(
						(array)($sender['reasons'] ?? []),
						['OWNER_MISSING', 'OWNER_INACTIVE', 'MAILBOX_INACTIVE', 'SMTP_AUTH_FAILED', 'SMTP_AUTH_PENDING'],
					)),
					'authEvidence' => [
						'status' => in_array($sender['authEvidence']['status'] ?? null, ['failed', 'pending'], true)
							? $sender['authEvidence']['status'] : 'unknown',
						'source' => ($sender['authEvidence']['source'] ?? null) === 'settings_check'
							? 'settings_check' : null,
						'checkedAt' => is_string($sender['authEvidence']['checkedAt'] ?? null)
							? $sender['authEvidence']['checkedAt'] : null,
					],
					'settingsUrl' => $settingsUrl === $expectedUrl ? $settingsUrl : null,
				];
			}
		}
		$labels = [];
		foreach ([
			'OWNER_MISSING', 'OWNER_INACTIVE', 'MAILBOX_INACTIVE', 'SMTP_AUTH_FAILED',
			'SMTP_AUTH_PENDING', 'AUTH_UNKNOWN', 'AUTH_SOURCE_UNKNOWN', 'AUTH_SOURCE_SETTINGS_CHECK',
			'AUTH_SOURCE_SETTINGS_CHECK_AT', 'EDIT_ACTION', 'DELETE_ACTION', 'STATE_NORMAL',
		] as $key)
		{
			$labels[$key] = (string)Loc::getMessage('MAIL_MAILBOX_SMTP_GRID_' . $key);
		}

		return [
			'email' => $email,
			'serviceName' => $serviceName,
			'count' => (int)$count,
			'isOverLimit' => $isOverLimit,
			'counterHintText' => Loc::getMessage('MAIL_MAILBOX_LIST_ROW_FIELDS_COUNTER_HINT'),
			'mailboxId' => $mailboxId,
			'smtpSenders' => [
				'items' => $senders,
				'hasMore' => ($senderPage['hasMore'] ?? false) === true,
				'nextCursor' => is_string($senderPage['nextCursor'] ?? null)
					? $senderPage['nextCursor'] : null,
			],
			'smtpLabels' => $labels,
		];
	}

	protected function getExtensionClassName(): string
	{
		return self::EXTENSION_CLASS_NAME;
	}

	protected function prepareColumnForExport(array $data): string
	{
		return $data['EMAIL'] ?? '';
	}
}
