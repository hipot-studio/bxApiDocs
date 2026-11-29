<?php

namespace Bitrix\Sign\Ui\MyDocumentsGrid\ActionCellTemplateFactory;

use Bitrix\Main\Localization\Loc;
use Bitrix\Sign\Contract\Grid\MyDocuments\ActionCellTemplate;

/**
 * The cell only carries data: the grid redraws over AJAX, so opening the viewer belongs
 * to the delegated handler of the grid container and never to the markup of a row.
 * The href keeps the control focusable and gives a working fallback until the handler
 * takes the click over.
 */
class ViewButtonTemplate implements ActionCellTemplate
{
	public function __construct(
		private readonly ?string $viewUrl,
		private readonly string $documentTitle,
		private readonly ?string $downloadFileLink,
	)
	{}

	public function render(): ?string
	{
		if ($this->viewUrl === null || $this->viewUrl === '')
		{
			return null;
		}

		$viewUrl = htmlspecialcharsbx($this->viewUrl);
		$title = htmlspecialcharsbx($this->documentTitle);
		$downloadAttribute = $this->downloadFileLink === null
			? ''
			: 'data-download-url="' . htmlspecialcharsbx($this->downloadFileLink) . '"'
		;
		$text = htmlspecialcharsbx((string)Loc::getMessage('SIGN_B2E_MY_DOCUMENTS_VIEW_DOCUMENT'));

		return <<<HTML
			<a
				class="sign-grid-download-link sign-grid-view-link"
				href="$viewUrl"
				data-testid="sign-my-documents-view-button"
				data-view-url="$viewUrl"
				data-title="$title"
				$downloadAttribute
			>
				<span class="sign-grid-download-link-text">
					$text
				</span>
			</a>
		HTML;
	}
}
