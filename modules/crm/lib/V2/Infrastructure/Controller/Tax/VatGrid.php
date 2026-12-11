<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Infrastructure\Controller\Tax;

use Bitrix\Crm\Service\Container;
use Bitrix\Crm\V2\Internal\Integration\Catalog\SettingsAccessGateway;
use Bitrix\Crm\V2\Public\Command\Tax\VatGridCommand;
use Bitrix\Main\Engine\ActionFilter;
use Bitrix\Main\Engine\ActionFilter\Attribute\Rule\HttpMethod;
use Bitrix\Main\Engine\Controller;
use Bitrix\Main\Error;
use Bitrix\Main\HttpRequest;
use Bitrix\Main\Result;

final class VatGrid extends Controller
{
	private const GRID_ID = 'CRM_SETTINGS_HUB_VAT_GRID';
	private const TOKEN_PATTERN = '/^[A-Za-z0-9_-]+$/D';

	protected function getDefaultPreFilters(): array
	{
		return [
			...parent::getDefaultPreFilters(),
			new ActionFilter\Scope(ActionFilter\Scope::AJAX),
		];
	}

	#[HttpMethod([ActionFilter\HttpMethod::METHOD_POST])]
	public function deleteAction(): ?array
	{
		if (!$this->canEditVat())
		{
			return null;
		}

		$request = $this->getHttpRequest();
		if ($request === null)
		{
			return null;
		}

		$id = $this->positiveId($request->getPost('id'));
		if ($id === null)
		{
			return $this->invalidRequest();
		}

		return $this->mapResult((new VatGridCommand())->delete($id));
	}

	#[HttpMethod([ActionFilter\HttpMethod::METHOD_POST])]
	public function setModeAction(): ?array
	{
		if (!$this->canEditVat())
		{
			return null;
		}

		$request = $this->getHttpRequest();
		if ($request === null)
		{
			return null;
		}

		$mode = $request->getPost('mode');
		if (!is_string($mode))
		{
			return $this->invalidRequest();
		}

		return $this->mapResult((new VatGridCommand())->setMode($mode));
	}

	#[HttpMethod([ActionFilter\HttpMethod::METHOD_POST])]
	public function setProductRowTaxUniformAction(): ?array
	{
		if (!$this->canEditVat())
		{
			return null;
		}

		$request = $this->getHttpRequest();
		if ($request === null)
		{
			return null;
		}

		$value = $request->getPost('value');
		if (!is_string($value))
		{
			return $this->invalidRequest();
		}

		return $this->mapResult((new VatGridCommand())->setProductRowTaxUniform($value));
	}

	#[HttpMethod([ActionFilter\HttpMethod::METHOD_POST])]
	public function prepareAction(): ?array
	{
		if (!$this->canEditBatch())
		{
			return null;
		}
		$request = $this->getHttpRequest();
		$identity = $request === null ? null : $this->batchIdentity($request);
		if ($identity === null)
		{
			return $this->invalidRequest();
		}
		$kind = $request->getPost('kind');
		$scope = $request->getPost('scope');
		$ids = $request->getPost('ids') ?? [];
		$fields = $request->getPost('FIELDS') ?? [];
		$stepNo = $this->nonnegativeStep($request->getPost('stepNo'));
		if (!is_string($kind) || !is_string($scope) || !is_array($ids) || !is_array($fields) || $stepNo !== 0)
		{
			return $this->invalidRequest();
		}

		return $this->mapResult((new VatGridCommand())->prepareBatch(
			$identity['userId'],
			$identity['gridId'],
			$identity['token'],
			$kind,
			$scope,
			$ids,
			$fields,
			$stepNo,
		));
	}

	#[HttpMethod([ActionFilter\HttpMethod::METHOD_POST])]
	public function processAction(): ?array
	{
		if (!$this->canEditBatch())
		{
			return null;
		}
		$request = $this->getHttpRequest();
		$identity = $request === null ? null : $this->batchIdentity($request);
		$stepNo = $request === null ? null : $this->nonnegativeStep($request->getPost('stepNo'));
		if ($identity === null || $stepNo === null || $stepNo <= 0)
		{
			return $this->invalidRequest();
		}

		return $this->mapResult((new VatGridCommand())->processBatch(
			$identity['userId'],
			$identity['gridId'],
			$identity['token'],
			$stepNo,
		));
	}

	#[HttpMethod([ActionFilter\HttpMethod::METHOD_POST])]
	public function cancelAction(): ?array
	{
		if (!$this->canEditBatch())
		{
			return null;
		}
		$request = $this->getHttpRequest();
		$identity = $request === null ? null : $this->batchIdentity($request);
		$cancelingAction = $request?->getPost('cancelingAction');
		if ($identity === null || !is_string($cancelingAction) || trim($cancelingAction) === '')
		{
			return $this->invalidRequest();
		}

		return $this->mapResult((new VatGridCommand())->cancelBatch(
			$identity['userId'],
			$identity['gridId'],
			$identity['token'],
		));
	}

	#[HttpMethod([ActionFilter\HttpMethod::METHOD_POST])]
	public function finalizeAction(): ?array
	{
		if (!$this->canEditBatch())
		{
			return null;
		}
		$request = $this->getHttpRequest();
		$identity = $request === null ? null : $this->batchIdentity($request);
		if ($identity === null)
		{
			return $this->invalidRequest();
		}

		return $this->mapResult((new VatGridCommand())->finalizeBatch(
			$identity['userId'],
			$identity['gridId'],
			$identity['token'],
		));
	}

	private function canEditBatch(): bool
	{
		if ($this->canEditVat())
		{
			return true;
		}

		$request = $this->getRequest();
		if ($request instanceof HttpRequest)
		{
			$identity = $this->batchIdentity($request);
			if ($identity !== null)
			{
				(new VatGridCommand())->denyBatch($identity['userId'], $identity['gridId'], $identity['token']);
			}
		}

		return false;
	}

	private function batchIdentity(HttpRequest $request): ?array
	{
		$userId = (int)($this->getCurrentUser()?->getId() ?? 0);
		$gridId = $request->getPost('gridId');
		$token = $request->getPost('PROCESS_TOKEN');
		if (
			$userId <= 0
			|| $gridId !== self::GRID_ID
			|| !is_string($token)
			|| strlen($token) > 128
			|| preg_match(self::TOKEN_PATTERN, $token) !== 1
		)
		{
			return null;
		}

		return ['userId' => $userId, 'gridId' => $gridId, 'token' => $token];
	}

	private function nonnegativeStep(mixed $value): ?int
	{
		if (is_int($value))
		{
			return $value >= 0 ? $value : null;
		}
		if (!is_string($value) || preg_match('/^[0-9]+$/D', $value) !== 1)
		{
			return null;
		}
		$digits = ltrim($value, '0');
		if ($digits === '')
		{
			return 0;
		}
		$max = (string)PHP_INT_MAX;
		if (strlen($digits) > strlen($max) || (strlen($digits) === strlen($max) && strcmp($digits, $max) > 0))
		{
			return null;
		}

		return (int)$digits;
	}

	private function canEditVat(): bool
	{
		$catalogAccess = new SettingsAccessGateway();
		if (
			!Container::getInstance()->getUserPermissions()->isCrmAdmin()
			|| !$catalogAccess->isCatalogAvailable()
			|| !$catalogAccess->canEditVat()
		)
		{
			$this->addError(new Error('Access denied.', 'ACCESS_DENIED'));

			return false;
		}

		return true;
	}

	private function getHttpRequest(): ?HttpRequest
	{
		$request = $this->getRequest();
		if (!$request instanceof HttpRequest)
		{
			$this->invalidRequest();

			return null;
		}

		return $request;
	}

	private function positiveId(mixed $value): ?int
	{
		if (is_int($value))
		{
			return $value > 0 ? $value : null;
		}

		if (!is_string($value) || preg_match('/^[0-9]+$/D', $value) !== 1)
		{
			return null;
		}

		$digits = ltrim($value, '0');
		$maximum = (string)PHP_INT_MAX;
		if (
			$digits === ''
			|| strlen($digits) > strlen($maximum)
			|| (strlen($digits) === strlen($maximum) && strcmp($digits, $maximum) > 0)
		)
		{
			return null;
		}

		return (int)$digits;
	}

	private function mapResult(Result $result): ?array
	{
		if (!$result->isSuccess())
		{
			$this->addErrors($result->getErrors());

			return null;
		}

		return $result->getData();
	}

	private function invalidRequest(): ?array
	{
		$this->addError(new Error('Invalid VAT grid request.', 'INVALID_REQUEST'));

		return null;
	}
}
