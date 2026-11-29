<?php

namespace Bitrix\Sign\Ui\MyDocumentsGrid;

use Bitrix\Main\Localization\Loc;
use Bitrix\Main\Web\Uri;
use Bitrix\Sign\Item\MyDocumentsGrid\HandedOutRow;
use Bitrix\Sign\Item\MyDocumentsGrid\Member;
use Bitrix\Sign\Ui\MyDocumentsGrid\ActionCellTemplateFactory\ActionDateTrait;

Loc::loadMessages(__FILE__);

final class HandedOutTemplate
{
	use ActionDateTrait;

	public function __construct(
		private readonly HandedOutRow $row,
	)
	{}

	public function getDocumentTitle(): string
	{
		$documentTitle = htmlspecialcharsbx($this->row->documentTitle);
		$paperSigningRole = Loc::getMessage('SIGN_B2E_MY_DOCUMENTS_HANDED_OUT_PAPER_SIGNING_ROLE') ?? '';
		$role = Loc::getMessage(
			'SIGN_B2E_MY_DOCUMENTS_HANDED_OUT_MY_ROLE',
			['#ROLE#' => htmlspecialcharsbx($paperSigningRole)],
		) ?? '';

		return <<<HTML
			<div class="sign-grid-document-title" data-testid="sign-my-documents-handed-out-row">
				<div class="sign-grid-document-title_text">
					<div class="sign-grid-document-title">
						$documentTitle
					</div>
					<div class="sign-grid-document-title_my_role">
						<div class="sign-grid-document-title_text_my_role">
							$role
						</div>
					</div>
				</div>
			</div>
		HTML;
	}

	public function getParticipants(): string
	{
		// the labels follow the KEDO row: "От кого" over the issuer, the status of the second side over it
		$issuer = $this->renderParticipant(
			$this->row->issuer,
			Loc::getMessage('SIGN_B2E_MY_DOCUMENTS_FROM_WHOM') ?? '',
			'sign-grid-document-user-role-title-from',
		);
		$recipient = $this->renderParticipant(
			$this->row->recipient,
			Loc::getMessage('SIGN_B2E_MY_DOCUMENTS_HANDED_OUT_ISSUED') ?? '',
			'sign-grid-document-user-role-title-to',
		);

		return <<<HTML
			<div class="sign-grid-document-users-container">
				$issuer
				<div class="line-between-users"></div>
				$recipient
			</div>
		HTML;
	}

	public function getAction(): string
	{
		$status = htmlspecialcharsbx(Loc::getMessage('SIGN_B2E_MY_DOCUMENTS_HANDED_OUT_STATUS') ?? '');
		$date = self::getFormattedDate($this->row->dateIssued);
		$dateMarkup = $date === null
			? ''
			: '<span class="sign-grid-action-date">' . htmlspecialcharsbx($date) . '</span>'
		;
		$downloadMarkup = $this->getDownloadMarkup();

		return <<<HTML
			<div class="sign-grid-action-handed-out" data-testid="sign-my-documents-handed-out-status">
				<span class="sign-grid-action-handed-out-text">$status</span>
				$dateMarkup
				$downloadMarkup
			</div>
		HTML;
	}

	private function renderParticipant(Member $member, string $role, string $roleClass): string
	{
		$profileUrl = htmlspecialcharsbx('/company/personal/user/' . $member->userId . '/');
		$fullName = htmlspecialcharsbx((string)$member->fullName);
		$role = htmlspecialcharsbx($role);
		$iconStyle = htmlspecialcharsbx($this->getIconStyle($member));

		return <<<HTML
			<div class="sign-grid-document-user-container">
				<a
					class="sign-grid-document-user"
					target="_top"
					onclick="event.stopPropagation();"
					href="$profileUrl">
					<div class="$roleClass">$role</div>
					<div class="ui-icon ui-icon-common-user" title="$fullName">
						<i style="$iconStyle"></i>
					</div>
				</a>
			</div>
		HTML;
	}

	private function getDownloadMarkup(): string
	{
		if ($this->row->downloadUrl === null)
		{
			return '';
		}

		$downloadUrl = htmlspecialcharsbx($this->row->downloadUrl);
		$downloadText = htmlspecialcharsbx(Loc::getMessage('SIGN_B2E_MY_DOCUMENTS_HANDED_OUT_DOWNLOAD') ?? '');

		return <<<HTML
			<a
				class="sign-grid-download-link"
				href="$downloadUrl"
				onclick="event.stopPropagation();"
				data-testid="sign-my-documents-handed-out-download"
			>
				<span class="sign-grid-download-link-text">$downloadText</span>
			</a>
		HTML;
	}

	private function getIconStyle(Member $member): string
	{
		$icon = Uri::urnEncode($member->icon ?? '');

		return $icon !== '' ? "background-image: url('" . $icon . "');" : '';
	}
}
