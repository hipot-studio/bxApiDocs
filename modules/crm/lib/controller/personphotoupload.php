<?php

namespace Bitrix\Crm\Controller;

use Bitrix\Crm\Service\Container;
use Bitrix\Crm\Service\FileUploader;
use Bitrix\Crm\Service\PersonPhotoUploadToken;
use Bitrix\Main\Engine;
use Bitrix\Main\HttpResponse;

final class PersonPhotoUpload extends Engine\Controller
{
	public const PHOTO_ADOPTION_SESSION_KEY = FileUploader::PHOTO_ADOPTION_SESSION_KEY;

	public function configureActions(): array
	{
		return [
			'adopt' => [
				'prefilters' => [
					new Engine\ActionFilter\Authentication(),
					new Engine\ActionFilter\Csrf(),
					new Engine\ActionFilter\HttpMethod([Engine\ActionFilter\HttpMethod::METHOD_POST]),
				],
			],
			'stagedPreview' => [
				'prefilters' => [
					new Engine\ActionFilter\Authentication(),
					new Engine\ActionFilter\HttpMethod([Engine\ActionFilter\HttpMethod::METHOD_GET]),
				],
			],
		];
	}

	public function adoptAction(string $nativeToken, string $uploadToken, array $context): ?array
	{
		if (
			!$this->request->isPost() || !check_bitrix_sessid()
			|| (int)$this->getCurrentUser()->getId() <= 0
		)
		{
			$this->deny();

			return null;
		}
		$result = Container::getInstance()->getFileUploader()->adoptNativePhoto($nativeToken, $uploadToken, $context);
		if (!$result->isSuccess())
		{
			$this->deny();

			return null;
		}

		return $result->getData();
	}

	public function stagedPreviewAction(string $uploadToken, array $context, $fileId): ?HttpResponse
	{
		if ($this->request->getRequestMethod() !== 'GET' || (int)$this->getCurrentUser()->getId() <= 0)
		{
			return $this->deny();
		}
		$authorization = (new PersonPhotoUploadToken())->verify($uploadToken, $context);
		if (!$authorization->isSuccess())
		{
			return $this->deny();
		}
		$result = Container::getInstance()->getFileUploader()->verifyPhotoStage(
			$uploadToken, $context, $fileId, $authorization->getData(),
		);
		if (!$result->isSuccess())
		{
			return $this->deny();
		}
		$data = \CFile::MakeFileArray($result->getData()['fileId']);
		if (!is_array($data) || (string)\CFile::CheckImageFile($data) !== '')
		{
			return $this->deny();
		}
		$file = new \Bitrix\Main\IO\File($data['tmp_name']);
		$info = (new \Bitrix\Main\File\Image($data['tmp_name']))->getInfo();
		if (!$file->isReadable() || !$info)
		{
			return $this->deny();
		}

		return Engine\Response\BFile::createByFileData([
			'tmp_name' => $data['tmp_name'],
			'name' => (string)$data['name'],
			'size' => $file->getSize(),
			'ORIGINAL_NAME' => (string)$data['name'],
			'CONTENT_TYPE' => (string)$info->getMime(),
			'WIDTH' => $info->getWidth(),
			'HEIGHT' => $info->getHeight(),
		])->showInline(true)->addHeader('X-Content-Type-Options', 'nosniff');
	}

	private function deny(): ?HttpResponse
	{
		$this->addError(ErrorCode::getAccessDeniedError());

		return null;
	}
}
