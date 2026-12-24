<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\Controller;

use Bitrix\AiAssistant\Core\Dto\GenerationStopRequestDto;
use Bitrix\AiAssistant\Core\Service\GenerationStopRequestService;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\Engine\ActionFilter;
use Bitrix\Main\Engine\Controller;
use Bitrix\Main\Error;
use Bitrix\Main\Request;
use Bitrix\Main\Validation\Engine\AutoWire\ValidationParameter;

class Generation extends Controller
{
	private GenerationStopRequestService $service;

	public function __construct(?Request $request = null, ?GenerationStopRequestService $service = null)
	{
		parent::__construct($request);
		$this->service = $service ?? ServiceLocator::getInstance()->get(GenerationStopRequestService::class);
	}

	protected function getDefaultPreFilters(): array
	{
		return [
			...parent::getDefaultPreFilters(),
			new ActionFilter\CloseSession(),
		];
	}

	public function configureActions(): array
	{
		return [
			'stop' => [
				'-prefilters' => [ActionFilter\HttpMethod::class],
				'+prefilters' => [new ActionFilter\HttpMethod([ActionFilter\HttpMethod::METHOD_POST])],
			],
		];
	}

	public function getAutoWiredParameters(): array
	{
		return [
			new ValidationParameter(
				GenerationStopRequestDto::class,
				fn(): GenerationStopRequestDto => GenerationStopRequestDto::createFromRequest($this->getRequest()),
			),
		];
	}

	public function stopAction(GenerationStopRequestDto $dto): ?array
	{
		$userId = (int)$this->getCurrentUser()?->getId();
		if ($userId <= 0)
		{
			$this->addError(new Error('Authentication is required.', 'AUTHENTICATION_REQUIRED'));

			return null;
		}

		$result = $this->service->stop($userId, $dto->agentMessageId);
		if (!$result->isSuccess())
		{
			$this->addErrors($result->getErrors());

			return null;
		}

		return $result->getData();
	}
}
