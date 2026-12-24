<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\Controller;

use Bitrix\AiAssistant\RemoteMcp\Dto\CopilotMcpAuth;
use Bitrix\AiAssistant\RemoteMcp\Service\McpSelectionService;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\Engine\ActionFilter;
use Bitrix\Main\Engine\Controller;
use Bitrix\Main\Error;
use Bitrix\Main\Request;
use Bitrix\Main\Result;

class McpSelection extends Controller
{
	private McpSelectionService $service;

	public function __construct(?Request $request = null, ?McpSelectionService $service = null)
	{
		parent::__construct($request);
		$this->service = $service ?? ServiceLocator::getInstance()->get(McpSelectionService::class);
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
			'get' => $this->buildHttpMethodConfiguration([
				ActionFilter\HttpMethod::METHOD_GET,
				ActionFilter\HttpMethod::METHOD_POST,
			]),
			'save' => $this->buildHttpMethodConfiguration(ActionFilter\HttpMethod::METHOD_POST),
			'clear' => $this->buildHttpMethodConfiguration(ActionFilter\HttpMethod::METHOD_POST),
		];
	}

	public function getAction(int $chatId): ?array
	{
		$userId = $this->getCurrentUserId();
		if ($userId === null)
		{
			return null;
		}

		return $this->buildResponse($this->service->get($userId, $chatId));
	}

	public function saveAction(int $chatId, array $authIds): ?array
	{
		$userId = $this->getCurrentUserId();
		if ($userId === null)
		{
			return null;
		}

		return $this->buildResponse($this->service->save(
			$userId,
			$chatId,
			$this->normalizeHttpAuthIds($authIds),
		));
	}

	public function clearAction(int $chatId): ?array
	{
		$userId = $this->getCurrentUserId();
		if ($userId === null)
		{
			return null;
		}

		return $this->buildResponse($this->service->clear($userId, $chatId));
	}

	/**
	 * @param string|array<int, string> $method
	 *
	 * @return array{+prefilters: array<int, ActionFilter\HttpMethod>, -prefilters: array<int, class-string>}
	 */
	private function buildHttpMethodConfiguration(string|array $method): array
	{
		$methods = is_array($method) ? $method : [$method];

		return [
			'-prefilters' => [ActionFilter\HttpMethod::class],
			'+prefilters' => [new ActionFilter\HttpMethod($methods)],
		];
	}

	private function getCurrentUserId(): ?int
	{
		$userId = (int)$this->getCurrentUser()?->getId();
		if ($userId > 0)
		{
			return $userId;
		}

		$this->addError(new Error('Authentication is required.', 'AUTHENTICATION_REQUIRED'));

		return null;
	}

	/**
	 * Engine keeps values from form-urlencoded arrays as strings. Only their canonical positive
	 * integer representation belongs to the public contract; every other value stays unchanged so
	 * the service can reject the whole payload instead of silently coercing it.
	 *
	 * @param array<mixed> $authIds
	 * @return array<mixed>
	 */
	private function normalizeHttpAuthIds(array $authIds): array
	{
		foreach ($authIds as $key => $authId)
		{
			if (!is_string($authId) || preg_match('/^[1-9][0-9]*$/D', $authId) !== 1)
			{
				continue;
			}

			$normalizedAuthId = filter_var(
				$authId,
				FILTER_VALIDATE_INT,
				['options' => ['min_range' => 1]],
			);
			if ($normalizedAuthId !== false)
			{
				$authIds[$key] = $normalizedAuthId;
			}
		}

		return $authIds;
	}

	private function buildResponse(Result $result): ?array
	{
		if (!$result->isSuccess())
		{
			$this->addErrors($result->getErrors());

			return null;
		}

		$data = $result->getData();
		$auths = [];
		foreach ($data['auths'] ?? [] as $auth)
		{
			if ($auth instanceof CopilotMcpAuth)
			{
				$auths[] = $auth->toArray();
			}
		}

		$response = [
			'status' => (string)($data['status'] ?? ''),
			'auths' => $auths,
		];

		if (isset($data['reason']))
		{
			$response['reason'] = (string)$data['reason'];
		}

		return $response;
	}
}
