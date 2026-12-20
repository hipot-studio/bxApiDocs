<?php

declare(strict_types=1);

namespace Bitrix\Disk\Internal\Access;

use Bitrix\Main\Context;
use Bitrix\Main\HttpRequest;
use Bitrix\Main\UI\Viewer\PreviewManager;

/**
 * Answers the viewer, for whom the original of a file is closed, with what it makes of a converted preview:
 * the description of the preview, the state of the transformation, the signed preview itself.
 * The original is never sent: requests that end with it (an image as is, a resized image) are not answered.
 */
final class ConvertedPreviewRequest
{
	private HttpRequest $request;

	public function __construct(?HttpRequest $request = null)
	{
		$this->request = $request ?? Context::getCurrent()->getRequest();
	}

	/**
	 * Ends the application with the answer; returns when the request is not of this kind or there is nothing to send.
	 *
	 * @param array $fileData Row of b_file of the original.
	 * @param array $options Options of \CFile::viewByUser.
	 */
	public function answer(array $fileData, array $options = []): void
	{
		if (!$this->isForConvertedPreview())
		{
			return;
		}

		$previewManager = new PreviewManager($this->request);
		if (!$previewManager->isInternalRequest($fileData, $options))
		{
			return;
		}

		$previewManager->processViewByUserRequest($fileData, $options);
		PreviewManager::enableCatchingViewByUser();
	}

	/**
	 * Follows the order in which PreviewManager::processViewByUserRequest picks the kind of a request.
	 */
	private function isForConvertedPreview(): bool
	{
		if ($this->request->get(PreviewManager::GET_KEY_TO_SEND_PREVIEW_CONTENT))
		{
			return true;
		}

		if ($this->request->get(PreviewManager::GET_KEY_TO_SHOW_IMAGE))
		{
			return false;
		}

		return $this->request->getHeader(PreviewManager::HEADER_TO_RUN_FORCE_TRANSFORMATION)
			|| $this->request->getHeader(PreviewManager::HEADER_TO_CHECK_TRANSFORMATION)
			|| $this->request->getHeader(PreviewManager::HEADER_TO_SEND_PREVIEW)
		;
	}
}
