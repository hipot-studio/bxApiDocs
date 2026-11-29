<?php

namespace Bitrix\Sign\Ui\MyDocumentsGrid\ActionCellTemplateFactory;

use Bitrix\Main\Type\DateTime;
use Bitrix\Main\Localization\Loc;
use Bitrix\Sign\Contract\Grid\MyDocuments\ActionCellTemplate;

class RefusedDocumentTemplate implements ActionCellTemplate
{
	use ActionDateTrait;

	/**
	 * @param bool $muted Drops the "stopped" cell background so another state shown
	 *        in the same cell owns it; the refused text itself stays untouched.
	 * @param string|null $reason Why the company cancelled the document, written by a person and
	 *        shown to the employee after the status, in its own case.
	 */
	public function __construct(
		private readonly ?DateTime $refusedDate = null,
		private readonly bool $muted = false,
		private readonly ?string $reason = null,
	)
	{}

	public function render(): string
	{
		$message = Loc::getMessage('SIGN_B2E_MY_DOCUMENTS_REFUSED') . $this->renderReason();
		$formattedDate = self::getFormattedDate($this->refusedDate);
		$backgroundClass = $this->muted ? '' : ' sign-grid-download-background-stopped';

		return <<<HTML
			<div class="sign-grid-action-signed-info$backgroundClass">
				<span class="sign-grid-action-stopped-text">
					$message
				</span>
				<span class="sign-grid-action-date" title="$this->refusedDate">
					$formattedDate
				</span>
			</div>
		HTML;
	}

	private function renderReason(): string
	{
		if ($this->reason === null || $this->reason === '')
		{
			return '';
		}

		$reason = htmlspecialcharsbx($this->reason);

		return ': <span class="sign-grid-action-status-reason">' . $reason . '</span>';
	}
}