<?php

namespace Bitrix\Sign\Ui\MyDocumentsGrid\ActionCellTemplateFactory;

use Bitrix\Main\Localization\Loc;
use Bitrix\Sign\Contract\Grid\MyDocuments\ActionCellTemplate;
use Bitrix\Sign\Item\MyDocumentsGrid\RowFiles;

/**
 * The wrapper only carries the urls: the menu itself belongs to the delegated handler of the
 * grid container, because the grid redraws over AJAX and per-row scripts do not survive it.
 * Without a print version the cell keeps the plain download link it had before.
 */
class DownloadMenuTemplate implements ActionCellTemplate
{
	public function __construct(
		private readonly RowFiles $files,
		private readonly ?string $downloadText,
	)
	{}

	public function render(): ?string
	{
		$signedFileLink = $this->files->signed?->url;
		$downloadLink = (new DownloadLinkTemplate($signedFileLink, $this->downloadText))->render();
		$printVersionLink = $this->files->printVersion?->url;
		if ($downloadLink === null || $printVersionLink === null || $printVersionLink === '')
		{
			return $downloadLink;
		}

		$archiveUrl = htmlspecialcharsbx($signedFileLink);
		$printVersionUrl = htmlspecialcharsbx($printVersionLink);
		$menuLabel = htmlspecialcharsbx((string)Loc::getMessage('SIGN_B2E_MY_DOCUMENTS_DOWNLOAD_MENU_LABEL'));

		return <<<HTML
			<span
				class="sign-grid-download-btn"
				data-print-url="$printVersionUrl"
				data-archive-url="$archiveUrl"
				data-testid="sign-my-documents-download-menu"
			>
				<a
					class="sign-grid-download-link"
					href="$archiveUrl"
					aria-haspopup="true"
					aria-label="$menuLabel"
				>
					<span class="sign-grid-download-link-text">
						$this->downloadText
					</span>
				</a>
			</span>
		HTML;
	}
}
