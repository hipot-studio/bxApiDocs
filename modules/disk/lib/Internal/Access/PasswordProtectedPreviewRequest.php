<?php

declare(strict_types=1);

namespace Bitrix\Disk\Internal\Access;

use Bitrix\Disk\File;
use Bitrix\Disk\Version;
use Bitrix\Main\Application;
use Bitrix\Main\Context;
use Bitrix\Main\Engine\Response\AjaxJson;
use Bitrix\Main\HttpRequest;
use Bitrix\Main\Response;
use Bitrix\Main\UI\Viewer\PreviewManager;

/**
 * Answers the viewer asking for a converted preview of a document encrypted with a password: the transformer
 * cannot open it, so no command is sent and the viewer is told at once that there is no preview.
 * The first such request about content stored unchecked checks it.
 */
final class PasswordProtectedPreviewRequest
{
	private HttpRequest $request;

	public function __construct(?HttpRequest $request = null)
	{
		$this->request = $request ?? Context::getCurrent()->getRequest();
	}

	/**
	 * Ends the application with the answer; returns when the request is not of this kind or the content is
	 * not encrypted.
	 */
	public function answer(File $file, ?Version $version = null): void
	{
		$response = $this->buildAnswer($file, $version);
		if ($response === null)
		{
			return;
		}

		/** @global \CMain $APPLICATION */
		global $APPLICATION;
		$APPLICATION->RestartBuffer();

		Application::getInstance()->end(0, $response);
	}

	public function buildAnswer(File $file, ?Version $version = null): ?Response
	{
		if (!$this->isPreviewRequest())
		{
			return null;
		}

		$resolver = File::getContentEncryptionResolver();
		$refuses = $version === null
			? $resolver->refusesConversion($file)
			: $resolver->refusesConversionOfVersion($version)
		;
		if (!$refuses)
		{
			return null;
		}

		if ($this->request->getHeader(PreviewManager::HEADER_TO_CHECK_TRANSFORMATION))
		{
			return new AjaxJson(['transformation' => false]);
		}

		return AjaxJson::createError();
	}

	/**
	 * The requests of PreviewManager::processViewByUserRequest that may order a conversion.
	 */
	private function isPreviewRequest(): bool
	{
		return $this->request->getHeader(PreviewManager::HEADER_TO_SEND_PREVIEW)
			|| $this->request->getHeader(PreviewManager::HEADER_TO_RUN_FORCE_TRANSFORMATION)
			|| $this->request->getHeader(PreviewManager::HEADER_TO_CHECK_TRANSFORMATION)
		;
	}
}
