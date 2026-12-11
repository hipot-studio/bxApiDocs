<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Infrastructure\Controller;

use Bitrix\Catalog\Access\AccessController;
use Bitrix\Catalog\Access\ActionDictionary;
use Bitrix\Crm\Service\Container;
use Bitrix\Crm\V2\Internal\Service\ProductProperty\GridFilter;
use Bitrix\Crm\V2\Internal\Service\ProductProperty\GridOperation as GridOperationService;
use Bitrix\Main\Context;
use Bitrix\Main\Engine\ActionFilter;
use Bitrix\Main\Engine\Controller;
use Bitrix\Main\Error;
use Bitrix\Main\HttpRequest;
use Bitrix\Main\Loader;
use Bitrix\Main\Localization\Loc;

final class ProductPropertyGrid extends Controller
{
	private const TOKEN_PATTERN = '/^[a-f0-9]{32}$/D';
	private const ERROR_INVALID_REQUEST = 'CRM_PRODUCT_PROPERTY_GRID_INVALID_REQUEST';
	private const ERROR_ACCESS_DENIED = 'CRM_PRODUCT_PROPERTY_GRID_ACCESS_DENIED';

	public function configureActions(): array
	{
		$mutationFilters = [
			new ActionFilter\Authentication(),
			new ActionFilter\HttpMethod([ActionFilter\HttpMethod::METHOD_POST]),
			new ActionFilter\Csrf(),
			new ActionFilter\Scope(ActionFilter\Scope::AJAX),
		];
		$actions = [];
		foreach (['deleteRow', 'start', 'step', 'retry', 'cancel'] as $name)
		{
			$actions[$name] = ['prefilters' => $mutationFilters];
		}
		$actions['status'] = ['prefilters' => [
			new ActionFilter\Authentication(),
			new ActionFilter\HttpMethod([ActionFilter\HttpMethod::METHOD_GET]),
			new ActionFilter\Scope(ActionFilter\Scope::AJAX),
		]];

		return $actions;
	}

	public function deleteRowAction(): ?array
	{
		$context = $this->checkContext();
		$id = $this->positiveInt($this->post('id'));
		if ($context === null || $id === null)
		{
			return $this->invalidIfNeeded();
		}

		return $this->execute(function () use ($id, $context): ?array {
			$result = (new GridOperationService())->deleteRow($id, $context['userId'], $context['iblockId']);
			if (!$result->isSuccess())
			{
				$this->addErrors($result->getErrors());

				return null;
			}

			return ['result' => 'done', 'processedItems' => 1];
		});
	}

	public function startAction(): ?array
	{
		$context = $this->checkContext();
		if ($context === null)
		{
			return null;
		}

		$request = $this->getRequest();
		if (!$request instanceof HttpRequest)
		{
			return $this->invalidIfNeeded();
		}
		$mode = $request->getPost('mode');
		$post = $request->getPostList()->toArray();
		$ids = [];
		$rows = [];
		$filter = [];
		if ($mode === 'deleteSelected' && isset($post['ids'])
			&& !array_key_exists('rows', $post) && !array_key_exists('filter', $post))
		{
			$ids = $this->normalizeIds($post['ids']);
		}
		elseif ($mode === 'editSelected' && isset($post['rows'])
			&& !array_key_exists('ids', $post) && !array_key_exists('filter', $post))
		{
			$rows = $this->normalizeRows($post['rows']);
		}
		elseif ($mode === 'deleteAll'
			&& !array_key_exists('ids', $post) && !array_key_exists('rows', $post))
		{
			$filter = array_key_exists('filter', $post) ? $post['filter'] : [];
		}
		else
		{
			return $this->invalidIfNeeded();
		}
		if ($ids === null || $rows === null || !is_array($filter))
		{
			return $this->invalidIfNeeded();
		}

		return $this->execute(function () use ($mode, $ids, $rows, $filter, $context): array {
			$normalizedFilter = $mode === 'deleteAll' ? (new GridFilter())->normalize($filter) : [];

			return (new GridOperationService())->start(
				$mode, $ids, $rows, $normalizedFilter, $context['userId'], $context['iblockId'],
			);
		});
	}

	public function stepAction(): ?array
	{
		if ($this->checkContext() === null)
		{
			return null;
		}
		$token = $this->token(false);
		$stepNo = $this->nonNegativeInt($this->post('stepNo'));
		if ($token === null || $stepNo === null)
		{
			return $this->invalidIfNeeded();
		}

		return $this->execute(function () use ($token, $stepNo): array {
			$response = (new GridOperationService())->step($token, $stepNo);
			if (($response['result'] ?? null) === 'failed')
			{
				$response['SUMMARY'] = $this->partialSummary($response);
			}

			return $response;
		});
	}

	public function retryAction(): ?array
	{
		return $this->tokenAction('retry');
	}

	public function statusAction(): ?array
	{
		return $this->tokenAction('status', true);
	}

	public function cancelAction(): ?array
	{
		return $this->tokenAction('cancel');
	}

	private function tokenAction(string $action, bool $get = false): ?array
	{
		if ($this->checkContext() === null)
		{
			return null;
		}
		$token = $this->token($get);
		if ($token === null)
		{
			return $this->invalidIfNeeded();
		}

		return $this->execute(static fn(): array => (new GridOperationService())->{$action}($token));
	}

	private function checkContext(): ?array
	{
		$userId = (int)($this->getCurrentUser()?->getId() ?? 0);
		$isCrmAdmin = $userId > 0
			&& Container::getInstance()->getUserPermissions($userId)->isCrmAdmin()
		;
		if (
			$userId <= 0
			|| !Loader::includeModule('crm')
			|| !Loader::includeModule('currency')
			|| !Loader::includeModule('catalog')
			|| !Loader::includeModule('sale')
			|| !Loader::includeModule('iblock')
			|| !$isCrmAdmin
			|| !AccessController::getInstance($userId)->check(ActionDictionary::ACTION_CATALOG_READ)
		)
		{
			$this->addError(new Error('Access denied.', self::ERROR_ACCESS_DENIED));

			return null;
		}
		$iblockId = (int)\CCrmCatalog::GetDefaultID();
		if ($iblockId <= 0)
		{
			$this->addError(new Error('Default product catalog is unavailable.', self::ERROR_INVALID_REQUEST));

			return null;
		}

		return ['userId' => $userId, 'iblockId' => $iblockId];
	}

	private function post(string $name): mixed
	{
		$request = $this->getRequest();

		return $request instanceof HttpRequest ? $request->getPost($name) : null;
	}

	private function token(bool $get): ?string
	{
		$request = $this->getRequest();
		$value = $request instanceof HttpRequest
			? ($get ? $request->getQuery('token') : $request->getPost('token'))
			: null;

		return is_string($value) && preg_match(self::TOKEN_PATTERN, $value) === 1 ? $value : null;
	}

	private function positiveInt(mixed $value): ?int
	{
		$int = $this->nonNegativeInt($value);

		return $int !== null && $int > 0 ? $int : null;
	}

	private function nonNegativeInt(mixed $value): ?int
	{
		if (!is_int($value) && (!is_string($value) || preg_match('/^[0-9]+$/D', $value) !== 1))
		{
			return null;
		}

		$parsed = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);

		return $parsed !== false ? $parsed : null;
	}

	private function normalizeIds(mixed $ids): ?array
	{
		if (!is_array($ids) || $ids === [])
		{
			return null;
		}
		$result = [];
		foreach ($ids as $id)
		{
			$parsed = $this->positiveInt($id);
			if ($parsed === null || in_array($parsed, $result, true))
			{
				return null;
			}
			$result[] = $parsed;
		}

		return $result;
	}

	private function normalizeRows(mixed $rows): ?array
	{
		if (!is_array($rows) || $rows === [])
		{
			return null;
		}
		$result = [];
		foreach ($rows as $row)
		{
			if (
				!is_array($row) || count($row) !== 2
				|| !array_key_exists('id', $row) || !array_key_exists('fields', $row)
				|| !is_array($row['fields'])
			)
			{
				return null;
			}
			$id = $this->positiveInt($row['id']);
			if ($id === null)
			{
				return null;
			}
			$result[] = ['id' => $id, 'fields' => $row['fields']];
		}

		return $result;
	}

	private function execute(callable $operation): ?array
	{
		try
		{
			return $operation();
		}
		catch (\InvalidArgumentException | \RuntimeException $exception)
		{
			$this->addError(new Error($exception->getMessage(), self::ERROR_INVALID_REQUEST));

			return null;
		}
	}

	private function partialSummary(array $response): string
	{
		$messageFile = dirname(__DIR__, 4) . '/install/components/bitrix/crm.product.props.grid/class.php';
		Loc::loadMessages($messageFile);
		$template = Loc::getMessage('CRM_PRODUCT_PROPERTY_GRID_PARTIAL_SUMMARY')
			?? 'Processed #PROCESSED# of #TOTAL# properties. Operation stopped after an error.';

		return htmlspecialcharsbx(str_replace(
			['#PROCESSED#', '#TOTAL#'],
			[
				$this->formatCount((int)$response['PROCESSED_ITEMS']),
				$this->formatCount((int)$response['TOTAL_ITEMS']),
			],
			$template,
		));
	}

	private function formatCount(int $count): string
	{
		$culture = Context::getCurrent()->getCulture();
		$decimal = $culture?->getNumberDecimalSeparator();
		$thousands = $culture?->getNumberThousandsSeparator();

		return number_format(
			$count,
			0,
			is_string($decimal) && $decimal !== '' ? $decimal : '.',
			is_string($thousands) ? $thousands : '',
		);
	}

	private function invalidIfNeeded(): ?array
	{
		if ($this->getErrors() === [])
		{
			$this->addError(new Error('Invalid product property operation request.', self::ERROR_INVALID_REQUEST));
		}

		return null;
	}
}
