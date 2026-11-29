<?php

namespace Bitrix\Sign\Ui\MyDocumentsGrid\ActionCellTemplateFactory;

use Bitrix\Main\Type\DateTime;
use Bitrix\Main\Localization\Loc;
use Bitrix\Sign\Contract\Grid\MyDocuments\ActionCellTemplate;

class ViewCellTemplate implements ActionCellTemplate
{
	use ActionDateTrait;

	public function __construct(
		private readonly ?DateTime $sendDate,
		private readonly DownloadMenuTemplate $downloadMenu,
		private readonly ?ViewButtonTemplate $viewButton = null,
	)
	{}

	public function render(): string
	{
		$formattedDate = self::getFormattedDate($this->sendDate);
		$message = Loc::getMessage('SIGN_MEMBER_ACTION_INVITE_WITH_YOU_MSGVER_1');
		$viewButtonBlock = $this->viewButton?->render() ?? '';
		$downloadBlock = $this->downloadMenu->render() ?? '';

		return <<<HTML
			<div class="sign-grid-action-signed-info">
			<span class="sign-grid-action-with-me-text">
				$message
			</span>
			<span class="sign-grid-action-date" title="$this->sendDate">
				$formattedDate
			</span>
			$viewButtonBlock
			$downloadBlock
		</div>
		HTML;
	}
}