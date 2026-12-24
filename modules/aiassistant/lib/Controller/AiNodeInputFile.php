<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\Controller;

use Bitrix\AiAssistant\External\AiNode\Service\NodeInputFileMetadata;
use Bitrix\AiAssistant\External\AiNode\Service\NodeInputFileTokenService;
use Bitrix\Main\Context;
use Bitrix\Main\Engine\ActionFilter\Authentication;
use Bitrix\Main\Engine\ActionFilter\CloseSession;
use Bitrix\Main\Engine\ActionFilter\Csrf;
use Bitrix\Main\Engine\ActionFilter\HttpMethod;
use Bitrix\Main\Engine\Controller;
use Bitrix\Main\Engine\Response\BFile;
use Bitrix\Main\Error;

final class AiNodeInputFile extends Controller
{
	private const ERROR_CODE_FILE_UNAVAILABLE = 'AI_NODE_INPUT_FILE_UNAVAILABLE';

	public function configureActions(): array
	{
		return [
			'download' => [
				'-prefilters' => [
					Authentication::class,
					Csrf::class,
				],
				'+prefilters' => [
					new HttpMethod([HttpMethod::METHOD_GET, 'HEAD']),
					new CloseSession(),
				],
			],
		];
	}

	public function downloadAction(): ?BFile
	{
		try
		{
			$payload = (new NodeInputFileTokenService())->verify($this->extractBearerToken());
			$file = \CFile::getFileArray($payload->fileId);
			if (!is_array($file) || !hash_equals(
				$payload->contentVersion,
				(new NodeInputFileMetadata())->buildContentVersion($file),
			))
			{
				return $this->fileUnavailable();
			}

			return BFile::createByFileData($file);
		}
		catch (\Throwable)
		{
			return $this->fileUnavailable();
		}
	}

	private function extractBearerToken(): string
	{
		$context = Context::getCurrent();
		$header = $context?->getRequest()->getHeader('Authorization');
		if (!$header)
		{
			$header = $context?->getServer()->get('REMOTE_USER');
		}

		if (!is_string($header) || !str_starts_with($header, 'Bearer '))
		{
			throw new \InvalidArgumentException('Invalid authorization header.');
		}

		$token = substr($header, strlen('Bearer '));
		if ($token === '')
		{
			throw new \InvalidArgumentException('Invalid authorization header.');
		}

		return $token;
	}

	private function fileUnavailable(): null
	{
		$this->addError(new Error('File is unavailable.', self::ERROR_CODE_FILE_UNAVAILABLE));

		return null;
	}
}
