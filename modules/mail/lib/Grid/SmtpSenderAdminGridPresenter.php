<?php

namespace Bitrix\Mail\Grid;

use Bitrix\Main\Context;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\Type\DateTime;
use Bitrix\Main\Web\Json;

class SmtpSenderAdminGridPresenter
{
	public function present(array $items): array
	{
		$rows = [];
		foreach ($items as $item)
		{
			$linkType = $item['linkType'] ?? '';
			if (!in_array($linkType, ['independent', 'mailbox_missing'], true))
			{
				continue;
			}
			$id = (int)$item['senderId'];
			$email = (string)($item['email'] ?? '');
			$owner = $item['owner'] ?? null;
			$mailboxId = (int)($item['mailboxId'] ?? 0);
			$allowed = $item['editability']['allowedOperations'] ?? [];
			$actions = [];
			if (in_array('form', $allowed, true))
			{
				$actions[] = [
					'TEXT' => $this->label('EDIT_ACTION'),
					'ONCLICK' => 'BX.Mail.SmtpSenderAdmin.edit(' . $id . ')',
				];
			}
			if (in_array('delete', $allowed, true))
			{
				$encodedEmail = Json::encode($email, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
				$actions[] = [
					'TEXT' => $this->label('DELETE_ACTION'),
					'ONCLICK' => 'BX.Mail.SmtpSenderAdmin.delete(' . $id . ', '
						. $encodedEmail . ', ' . Json::encode($linkType) . ', '
						. ($linkType === 'mailbox_missing' ? $mailboxId : 'null') . ')',
				];
			}
			$rows[] = [
				'id' => $id,
				'columns' => [
					'ID' => $id,
					'EMAIL' => $this->senderCell($email, $id, in_array('form', $allowed, true)),
					'OWNER' => $this->ownerCell($owner),
					'MAILBOX' => $this->mailboxCell($item, $mailboxId),
					'STATES' => $this->statesCell($item['states'] ?? []),
					'REASONS' => $this->reasonsCell($item['reasons'] ?? []),
					'AUTH_EVIDENCE' => $this->authEvidenceCell($item),
				],
				'actions' => $actions,
			];
		}

		return [
			'ROWS' => $rows,
			'COLUMNS' => array_map(
				fn($id) => ['id' => $id, 'name' => $this->label('GRID_' . $id), 'default' => true],
				['ID', 'EMAIL', 'OWNER', 'MAILBOX', 'STATES', 'REASONS', 'AUTH_EVIDENCE'],
			),
		];
	}

	private function label(string $suffix): string
	{
		return (string)Loc::getMessage('MAIL_MAILBOX_SMTP_GRID_' . $suffix);
	}

	private function senderCell(string $email, int $id, bool $canEdit): string
	{
		$address = htmlspecialcharsbx($email);
		if (!$canEdit)
		{
			return $address;
		}

		return '<button type="button" class="mail-smtp-admin__sender-link"'
			. ' onclick="BX.Mail.SmtpSenderAdmin.edit(' . $id . ')">' . $address . '</button>';
	}

	private function ownerCell(?array $owner): string
	{
		if ($owner === null)
		{
			return $this->secondaryText($this->label('OWNER_MISSING'));
		}
		$name = htmlspecialcharsbx((string)($owner['name'] ?? ''));
		$id = (int)($owner['id'] ?? 0);
		if ($id <= 0)
		{
			return $name;
		}

		return '<a href="/company/personal/user/' . $id . '/" data-user-id="' . $id . '">' . $name . '</a>';
	}

	private function statesCell(array $states): string
	{
		$labels = [];
		foreach ($states as $state)
		{
			$labels[] = $this->badge($this->label('STATE_' . $state), $state === 'ATTENTION' ? 'warning' : 'light');
		}

		return '<div class="mail-smtp-admin__badges">' . implode('', $labels) . '</div>';
	}

	private function reasonsCell(array $reasons): string
	{
		if ($reasons === [])
		{
			return '';
		}
		$items = array_map(fn($reason) => '<li>' . htmlspecialcharsbx($this->label($reason)) . '</li>', $reasons);

		return '<ul class="mail-smtp-admin__reasons">' . implode('', $items) . '</ul>';
	}

	private function badge(string $text, string $color): string
	{
		return '<span class="ui-label ui-label-sm ui-label-' . $color . ' mail-smtp-admin__badge">'
			. '<span class="ui-label-inner">' . htmlspecialcharsbx($text) . '</span></span>';
	}

	private function secondaryText(string $text): string
	{
		return '<span class="mail-smtp-admin__secondary">' . htmlspecialcharsbx($text) . '</span>';
	}

	private function mailboxCell(array $item, int $mailboxId): string
	{
		if (($item['linkType'] ?? '') === 'independent')
		{
			return $this->badge($this->label('TYPE_INDEPENDENT'), 'light');
		}

		return $this->badge((string)Loc::getMessage(
			'MAIL_MAILBOX_SMTP_GRID_MAILBOX_DELETED_WITH_ID',
			['#MAILBOX_ID#' => (string)$mailboxId],
		), 'warning');
	}

	private function authEvidenceCell(array $item): string
	{
		$evidence = $item['authEvidence'] ?? [];
		$status = $evidence['status'] ?? 'unknown';
		if ($status !== 'failed' && $status !== 'pending')
		{
			return $this->secondaryText($this->label('AUTH_UNKNOWN'));
		}
		if ($status === 'pending')
		{
			return $this->badge($this->label('SMTP_AUTH_PENDING'), 'light');
		}
		if (($evidence['source'] ?? null) !== 'settings_check')
		{
			return htmlspecialcharsbx($this->label('AUTH_SOURCE_UNKNOWN'));
		}
		$checkedAt = $evidence['checkedAt'] ?? null;
		if (!is_string($checkedAt) || $checkedAt === '')
		{
			return htmlspecialcharsbx($this->label('AUTH_SOURCE_SETTINGS_CHECK'));
		}
		$culture = Context::getCurrent()->getCulture();
		try
		{
			if (preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:Z|[+-]\d{2}:\d{2})$/D', $checkedAt) === 1)
			{
				$timestamp = (new \DateTimeImmutable($checkedAt))->getTimestamp();
				$formattedTime = FormatDate(
					DateTime::convertFormatToPhp($culture->getDateTimeFormat()),
					$timestamp + \CTimeZone::getOffset(),
				);
			}
			else
			{
				$alreadyLocalized = new DateTime($checkedAt);
				$formattedTime = $alreadyLocalized->disableUserTime()->toString($culture);
			}
		}
		catch (\Exception)
		{
			return htmlspecialcharsbx($this->label('AUTH_SOURCE_SETTINGS_CHECK'));
		}

		return htmlspecialcharsbx((string)Loc::getMessage(
			'MAIL_MAILBOX_SMTP_GRID_AUTH_SOURCE_SETTINGS_CHECK_AT',
			['#CHECKED_AT#' => $formattedTime],
		));
	}
}
