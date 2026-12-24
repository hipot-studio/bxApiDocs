<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\Controller;

use Bitrix\AiAssistant\Controller\Filter\AiNodeFileUploadToken;
use Bitrix\AiAssistant\External\AiNode\Repository\FileOutputRepository;
use Bitrix\AiAssistant\External\AiNode\Service\FileOutputUploadService;
use Bitrix\Main\Context;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\Engine\ActionFilter\CloseSession;
use Bitrix\Main\Engine\ActionFilter\Csrf;
use Bitrix\Main\Engine\ActionFilter\HttpMethod;
use Bitrix\Main\Engine\Controller;
use Bitrix\Main\Error;
use Bitrix\Main\Result;
use Throwable;

final class AiNodeFileUpload extends Controller
{
	public function configureActions(): array
	{
		return [
			'prepare' => ['-prefilters' => [Csrf::class]],
			'upload' => ['-prefilters' => [Csrf::class]],
			'status' => ['-prefilters' => [Csrf::class]],
		];
	}

	protected function getDefaultPreFilters(): array
	{
		return [
			new HttpMethod([HttpMethod::METHOD_POST]),
			new AiNodeFileUploadToken(),
			new CloseSession(),
		];
	}

	public function prepareAction(array $fileOutputAuthorization): ?array
	{
		try
		{
			$request = $this->getRequest()->getJsonList()->toArray();

			return $this->respond($this->getUploadService()->prepare($request, $fileOutputAuthorization));
		}
		catch (Throwable)
		{
			return $this->failStorage();
		}
	}

	public function uploadAction(array $fileOutputAuthorization): ?array
	{
		try
		{
			return $this->respond(
				$this->getUploadService()->upload($this->getRequest(), $fileOutputAuthorization),
			);
		}
		catch (Throwable)
		{
			return $this->failStorage();
		}
	}

	public function statusAction(array $fileOutputAuthorization): ?array
	{
		try
		{
			$request = $this->getRequest()->getJsonList()->toArray();

			return $this->respond($this->getUploadService()->status($request, $fileOutputAuthorization));
		}
		catch (Throwable)
		{
			return $this->failStorage();
		}
	}

	protected function getUploadService(): FileOutputUploadService
	{
		return new FileOutputUploadService(
			ServiceLocator::getInstance()->get(FileOutputRepository::class),
		);
	}

	private function respond(Result $result): ?array
	{
		if ($result->isSuccess())
		{
			return $result->getData();
		}

		$error = $result->getErrors()[0] ?? new Error(
			'File output request failed.',
			FileOutputUploadService::ERROR_STORAGE,
			['httpStatus' => 503],
		);
		$customData = $error->getCustomData();
		$status = is_array($customData) ? (int)($customData['httpStatus'] ?? 503) : 503;
		Context::getCurrent()?->getResponse()->setStatus($status);
		$this->addError(new Error($error->getMessage(), $error->getCode()));

		return null;
	}

	private function failStorage(): null
	{
		Context::getCurrent()?->getResponse()->setStatus(503);
		$this->addError(new Error(
			'File output storage is temporarily unavailable.',
			FileOutputUploadService::ERROR_STORAGE,
		));

		return null;
	}
}
