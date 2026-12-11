<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Infrastructure\Controller\RequisitePreset;

use Bitrix\Crm\Service\Container;
use Bitrix\Crm\V2\Public\Command\RequisitePreset\BatchCommand;
use Bitrix\Main;

Main\Localization\Loc::loadMessages(__FILE__);

final class Batch extends Main\Engine\Controller
{
	public function configureActions(): array
	{
		$filters = [
			new Main\Engine\ActionFilter\Authentication(),
			new Main\Engine\ActionFilter\HttpMethod([Main\Engine\ActionFilter\HttpMethod::METHOD_POST]),
			new Main\Engine\ActionFilter\Csrf(),
		];
		return [
			'prepare' => ['prefilters' => $filters],
			'process' => ['prefilters' => $filters],
			'cancel' => ['prefilters' => $filters],
			'finalize' => ['prefilters' => $filters],
		];
	}

	public function prepareAction($PROCESS_TOKEN = null, $operation = null,
		$scope = null, $ids = null, $fieldsJson = null): ?array
	{
		if (!is_string($PROCESS_TOKEN) || !is_string($operation) || !is_string($scope)
			|| ($ids !== null && !is_array($ids)) || ($fieldsJson !== null && !is_string($fieldsJson)))
		{
			return $this->invalid();
		}
		$payload = ['PROCESS_TOKEN' => $PROCESS_TOKEN, 'operation' => $operation,
			'scope' => $scope, 'ids' => $ids ?? []];
		if ($fieldsJson !== null)
		{
			$payload['fieldsJson'] = $fieldsJson;
		}
		return $this->runCommand('prepare', $payload);
	}

	public function processAction($PROCESS_TOKEN = null, $step = null): ?array
	{
		return $this->runCommand('process', ['PROCESS_TOKEN' => $PROCESS_TOKEN, 'step' => $step]);
	}

	public function cancelAction($PROCESS_TOKEN = null, $cancelingAction = null): ?array
	{
		if ($cancelingAction !== null && !in_array($cancelingAction, ['prepare', 'process'], true))
		{
			return $this->invalid();
		}
		return $this->runCommand('cancel', ['PROCESS_TOKEN' => $PROCESS_TOKEN]);
	}

	public function finalizeAction($PROCESS_TOKEN = null): ?array
	{
		return $this->runCommand('finalize', ['PROCESS_TOKEN' => $PROCESS_TOKEN]);
	}

	private function runCommand(string $stage, array $payload): ?array
	{
		$allowedKeys = match ($stage)
		{
			'prepare' => ['PROCESS_TOKEN', 'operation', 'scope', 'ids', 'fieldsJson'],
			'process' => ['PROCESS_TOKEN', 'step'],
			'cancel' => ['PROCESS_TOKEN', 'cancelingAction'],
			'finalize' => ['PROCESS_TOKEN'],
		};
		$post = $this->getSourceParametersList()[0] ?? null;
		if ($post instanceof Main\Type\ParameterDictionary)
		{
			$post = $post->toArray();
		}
		$query = $this->getRequest()->getQueryList()->toArray();
		if (
			(is_array($post) && array_diff(array_keys($post), [...$allowedKeys, 'sessid']) !== [])
			|| array_diff(
				array_keys($query),
				['action', 'c', 'mode', 'nav', 'analyticsLabel', 'st'],
			) !== []
		)
		{
			return $this->invalid();
		}

		$userId = (int)Container::getInstance()->getContext()->getUserId();
		if ($userId <= 0 || !Container::getInstance()->getUserPermissions($userId)->isCrmAdmin())
		{
			$this->addContractError('ACCESS_DENIED');
			return null;
		}
		$result = (new BatchCommand($userId, $stage, $payload))->run();
		if (!$result->isSuccess())
		{
			foreach ($result->getErrors() as $error)
			{
				$this->addContractError((string)$error->getCode());
			}
			return null;
		}
		$data = $result->getData();
		$data['SUMMARY'] = (string)Main\Localization\Loc::getMessage(
			'CRM_REQUISITE_PRESET_BATCH_SUMMARY',
			['#PROCESSED#' => $data['PROCESSED_ITEMS'], '#TOTAL#' => $data['TOTAL_ITEMS']],
		);
		foreach ($data['ERRORS'] as &$error)
		{
			$error['message'] = (string)Main\Localization\Loc::getMessage(
				'CRM_REQUISITE_PRESET_BATCH_' . $error['code'],
			);
		}
		unset($error);
		return $data;
	}

	private function invalid(): ?array
	{
		$this->addContractError('INVALID_ARGUMENT');
		return null;
	}

	private function addContractError(string $code): void
	{
		$allowed = [
			'ACCESS_DENIED', 'INVALID_ARGUMENT', 'PROCESS_STORAGE_UNAVAILABLE',
			'PROCESS_PAYLOAD_CONFLICT', 'PROCESS_STEP_CONFLICT', 'PROCESS_NOT_COMPLETED', 'PROCESS_EXPIRED',
		];
		if (!in_array($code, $allowed, true))
		{
			$code = 'INVALID_ARGUMENT';
		}
		$this->addError(new Main\Error(
			(string)Main\Localization\Loc::getMessage('CRM_REQUISITE_PRESET_BATCH_' . $code),
			$code,
		));
	}
}
