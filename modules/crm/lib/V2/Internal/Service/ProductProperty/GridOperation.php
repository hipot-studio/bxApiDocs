<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Internal\Service\ProductProperty;

use Bitrix\Crm\Service\Container;
use Bitrix\Crm\V2\Internal\Integration\IBlock\ProductPropertyProvider;
use Bitrix\Crm\V2\Internal\Integration\IBlock\ProductPropertyWriter;
use Bitrix\Main\Application;
use Bitrix\Main\Config\Configuration;
use Bitrix\Main\Context;
use Bitrix\Main\Data\LocalStorage\SessionLocalStorage;
use Bitrix\Main\DB\Connection;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\Result;

Loc::loadMessages(__FILE__);

final class GridOperation
{
	private const STORAGE_NAME = 'crm_product_property_grid_operations';
	private const TTL = 1800;
	private const BATCH_SIZE = 20;
	private const UPDATE_FIELDS = ['NAME', 'SORT', 'ACTIVE', 'IS_REQUIRED', 'MULTIPLE', 'FILTRABLE', 'XML_ID'];
	private const FILTER_FIELDS = [
		'NAME', 'XML_ID', 'ACTIVE', 'IS_REQUIRED', 'MULTIPLE', 'FILTRABLE', 'PROPERTY_TYPE', 'USER_TYPE',
	];

	private ProductPropertyProvider $provider;
	private ProductPropertyWriter $writer;
	private Connection $connection;
	private readonly SessionLocalStorage $storage;

	public function __construct(
		?ProductPropertyProvider $provider = null,
		?ProductPropertyWriter $writer = null,
		?Connection $connection = null,
	)
	{
		$this->provider = $provider ?? new ProductPropertyProvider();
		$this->writer = $writer ?? new ProductPropertyWriter();
		$this->connection = $connection ?? Application::getConnection();
		$this->storage = Application::getInstance()->getLocalSession(self::STORAGE_NAME);
	}

	public function start(
		string $mode,
		array $ids,
		array $rows,
		array $filter,
		int $userId,
		int $iblockId,
	): array
	{
		$this->requireBatchSession();
		if ($userId <= 0 || $iblockId <= 0 || $userId !== $this->currentUserId())
		{
			throw new \InvalidArgumentException('Invalid user or catalog.');
		}
		$this->assertCurrentCatalog($iblockId);
		$this->prune();

		if ($mode === 'deleteSelected' && $rows === [] && $filter === [])
		{
			$selected = $this->validateIds($ids);
			$scopeCount = count($selected);
			$maxId = 0;
		}
		elseif ($mode === 'editSelected' && $ids === [] && $filter === [])
		{
			$selected = $this->validateRows($rows);
			$scopeCount = count($selected);
			$maxId = 0;
		}
		elseif ($mode === 'deleteAll' && $ids === [] && $rows === [])
		{
			$this->validateFilter($filter);
			$selected = [];
			$scopeCount = $this->provider->getCount($filter, $iblockId);
			$maxId = $this->provider->getMaxId($filter, $iblockId);
		}
		else
		{
			throw new \InvalidArgumentException('Invalid operation payload.');
		}

		$token = bin2hex(random_bytes(16));
		$this->storage->set($token, [
			'userId' => $userId,
			'sessionId' => Application::getInstance()->getSession()->getId(),
			'iblockId' => $iblockId,
			'mode' => $mode,
			'selected' => $selected,
			'filter' => $filter,
			'maxId' => $maxId,
			'cursor' => 0,
			'processed' => 0,
			'successCount' => 0,
			'total' => $scopeCount,
			'scopeCount' => $scopeCount,
			'nextStepNo' => 0,
			'lastStepNo' => null,
			'lastResponse' => null,
			'result' => 'running',
			'failedId' => null,
			'errors' => [],
			'inFlight' => false,
			'touchedAt' => time(),
		]);
		$this->persist();

		return [
			'token' => $token,
			'nextStepNo' => 0,
			'totalItems' => $scopeCount,
			'scopeCount' => $scopeCount,
		];
	}

	public function step(string $token, int $stepNo): array
	{
		return $this->doStep($token, $stepNo);
	}

	private function doStep(string $token, int $stepNo): array
	{
		$state = $this->load($token);
		$this->assertCurrentCatalog($state['iblockId']);
		if ($stepNo === $state['lastStepNo'])
		{
			return $state['lastResponse'];
		}
		if ($stepNo < 0 || $stepNo !== $state['nextStepNo'])
		{
			throw new \InvalidArgumentException('Invalid step number.');
		}
		if ($state['inFlight'])
		{
			throw new \RuntimeException('Operation step is already running.');
		}
		if ($state['result'] !== 'running')
		{
			throw new \RuntimeException('Operation is not running.');
		}

		$state['inFlight'] = true;
		$this->save($token, $state);
		try
		{
			$candidates = $state['mode'] === 'deleteAll'
				? $this->provider->getNextIds($state['filter'], $state['iblockId'], $state['cursor'], $state['maxId'])
				: array_slice($state['selected'], $state['cursor'], self::BATCH_SIZE);
			$stillInScope = $state['mode'] === 'deleteAll'
				? $this->getStillInScopeIds($state, $candidates)
				: [];
			foreach ($candidates as $candidate)
			{
				$id = $state['mode'] === 'editSelected' ? $candidate['id'] : $candidate;
				if ($state['mode'] === 'deleteAll' && !isset($stillInScope[$id]))
				{
					$this->checkpoint($token, $state, $id);

					continue;
				}
				$result = $state['mode'] === 'editSelected'
					? $this->writer->update($id, $state['iblockId'], $candidate['fields'])
					: $this->writer->delete($id, $state['iblockId']);
				if (!$result->isSuccess())
				{
					if ($state['mode'] === 'deleteAll' && $this->isMissing($result))
					{
						$this->checkpoint($token, $state, $id);

						continue;
					}
					$state['result'] = 'failed';
					$state['failedId'] = $id;
					$state['errors'][] = ['id' => $id, 'message' => implode('; ', $result->getErrorMessages())];

					break;
				}
				$state['successCount'] = ($state['successCount'] ?? 0) + 1;
				$this->checkpoint($token, $state, $id);
			}

			if ($state['result'] === 'running' && !$this->hasMore($state))
			{
				$state['result'] = 'done';
				$state['total'] = $state['processed'];
			}
			$state['total'] = max($state['total'], $state['processed']);
			$state['nextStepNo']++;
			$response = $this->response($state);
			$state['lastStepNo'] = $stepNo;
			$state['lastResponse'] = $response;
			$state['inFlight'] = false;
			$this->save($token, $state);

			return $response;
		}
		catch (\Throwable $exception)
		{
			$state['inFlight'] = false;
			$this->save($token, $state);
			throw $exception;
		}
	}

	public function retry(string $token): array
	{
		return $this->doRetry($token);
	}

	private function doRetry(string $token): array
	{
		$state = $this->load($token);
		$this->assertCurrentCatalog($state['iblockId']);
		if ($state['result'] === 'failed')
		{
			$state['result'] = 'running';
			$state['failedId'] = null;
			$this->save($token, $state);
		}
		elseif ($state['result'] !== 'running')
		{
			throw new \RuntimeException('Operation cannot be retried.');
		}

		return ['nextStepNo' => $state['nextStepNo'], 'result' => 'running'];
	}

	public function status(string $token): array
	{
		return $this->doStatus($token);
	}

	private function doStatus(string $token): array
	{
		$state = $this->load($token);
		$this->assertCurrentCatalog($state['iblockId']);
		$this->save($token, $state);
		$response = [
			'nextStepNo' => $state['nextStepNo'],
			'processedItems' => $state['processed'],
			'totalItems' => $state['total'],
			'result' => $state['result'],
		];
		if ($state['failedId'] !== null)
		{
			$response['failedId'] = $state['failedId'];
			$response['errors'] = $state['errors'];
		}

		return $response;
	}

	public function cancel(string $token): array
	{
		return $this->doCancel($token);
	}

	private function doCancel(string $token): array
	{
		$state = $this->load($token);
		$this->assertCurrentCatalog($state['iblockId']);
		if ($state['inFlight'])
		{
			throw new \RuntimeException('Operation step is already running.');
		}
		$state['result'] = 'cancelled';
		$this->save($token, $state);

		return ['result' => 'cancelled'];
	}

	public function deleteRow(int $id, int $userId, int $iblockId): Result
	{
		$this->requireWritableSession();
		if ($userId <= 0 || $userId !== $this->currentUserId() || $iblockId <= 0)
		{
			throw new \InvalidArgumentException('Invalid user or catalog.');
		}
		$this->assertCurrentCatalog($iblockId);

		return $this->writer->delete($id, $iblockId);
	}

	private function validateIds(array $ids): array
	{
		if ($ids === [])
		{
			throw new \InvalidArgumentException('Selected IDs are required.');
		}
		$seen = [];
		foreach ($ids as $id)
		{
			if (!is_int($id) || $id <= 0 || isset($seen[$id]))
			{
				throw new \InvalidArgumentException('Invalid selected ID.');
			}
			$seen[$id] = true;
		}

		return array_values($ids);
	}

	private function validateRows(array $rows): array
	{
		if ($rows === [])
		{
			throw new \InvalidArgumentException('Selected rows are required.');
		}
		$seen = [];
		foreach ($rows as $row)
		{
			if (!is_array($row) || count($row) !== 2 || !isset($row['id'], $row['fields'])
				|| !is_int($row['id']) || $row['id'] <= 0 || isset($seen[$row['id']])
				|| !is_array($row['fields']) || $row['fields'] === [])
			{
				throw new \InvalidArgumentException('Invalid selected row.');
			}
			foreach ($row['fields'] as $field => $value)
			{
				if (!in_array($field, self::UPDATE_FIELDS, true) || !is_scalar($value))
				{
					throw new \InvalidArgumentException('Invalid property field.');
				}
			}
			$seen[$row['id']] = true;
		}

		return array_values($rows);
	}

	private function validateFilter(array $filter): void
	{
		foreach ($filter as $field => $value)
		{
			if (!in_array($field, self::FILTER_FIELDS, true) || !is_string($value))
			{
				throw new \InvalidArgumentException('Invalid normalized filter.');
			}
			if (in_array($field, ['ACTIVE', 'IS_REQUIRED', 'MULTIPLE', 'FILTRABLE'], true)
				&& !in_array($value, ['Y', 'N'], true))
			{
				throw new \InvalidArgumentException('Invalid normalized filter flag.');
			}
		}
	}

	private function getStillInScopeIds(array $state, array $candidates): array
	{
		if ($candidates === [])
		{
			return [];
		}

		$lastCandidateId = end($candidates);
		$afterId = $candidates[0] - 1;
		$stillInScope = [];
		do
		{
			$ids = $this->provider->getNextIds(
				$state['filter'], $state['iblockId'], $afterId, $lastCandidateId,
			);
			foreach ($ids as $id)
			{
				$stillInScope[$id] = true;
			}
			if ($ids === [] || count($ids) < self::BATCH_SIZE)
			{
				break;
			}
			$afterId = end($ids);
		}
		while ($afterId < $lastCandidateId);

		return $stillInScope;
	}

	private function isMissing(Result $result): bool
	{
		foreach ($result->getErrors() as $error)
		{
			if ($error->getCode() === 'NOT_FOUND')
			{
				return true;
			}
		}

		return false;
	}

	private function checkpoint(string $token, array &$state, int $id): void
	{
		$state['cursor'] = $state['mode'] === 'deleteAll' ? $id : $state['cursor'] + 1;
		$state['processed']++;
		$this->save($token, $state);
	}

	private function hasMore(array $state): bool
	{
		if ($state['mode'] !== 'deleteAll')
		{
			return $state['cursor'] < count($state['selected']);
		}

		return $this->provider->getNextIds(
			$state['filter'], $state['iblockId'], $state['cursor'], $state['maxId'],
		) !== [];
	}

	private function response(array $state): array
	{
		$response = [
			'STATUS' => $state['result'] === 'running' ? 'PROGRESS' : 'COMPLETED',
			'PROCESSED_ITEMS' => $state['processed'],
			'TOTAL_ITEMS' => $state['total'],
			'NEXT_STEP_NO' => $state['nextStepNo'],
			'result' => $state['result'],
		];
		if ($state['failedId'] !== null)
		{
			$response['failedId'] = $state['failedId'];
			$response['errors'] = $state['errors'];
			$response['SUMMARY'] = '';
		}
		elseif ($state['mode'] !== 'editSelected')
		{
			$response['SUMMARY'] = htmlspecialcharsbx((string)Loc::getMessage('CRM_PRODUCT_PROPERTY_GRID_DELETE_SUMMARY', [
				'#SUCCESS_COUNT#' => $this->formatCount((int)($state['successCount'] ?? 0)),
				'#ERROR_COUNT#' => $this->formatCount(0),
			]));
		}

		return $response;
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

	private function load(string $token): array
	{
		$this->requireBatchSession();
		$this->prune();
		if ($token === '' || !isset($this->storage[$token]))
		{
			throw new \InvalidArgumentException('Operation token was not found.');
		}
		$state = $this->storage[$token];
		if (
			$state['sessionId'] !== Application::getInstance()->getSession()->getId()
			|| $state['userId'] !== $this->currentUserId()
		)
		{
			throw new \InvalidArgumentException('Operation token does not belong to the user session.');
		}

		return $state;
	}

	private function save(string $token, array $state): void
	{
		$state['touchedAt'] = time();
		$this->storage->set($token, $state);
		$this->persist();
	}

	private function prune(): void
	{
		$changed = false;
		foreach ($this->storage as $token => $state)
		{
			if (!is_array($state) || ($state['touchedAt'] ?? 0) + self::TTL < time())
			{
				unset($this->storage[$token]);
				$changed = true;
			}
		}
		if ($changed)
		{
			$this->persist();
		}
	}

	private function persist(): void
	{
		Application::getInstance()->getSessionLocalStorageManager()->save();
	}

	private function requireWritableSession(): void
	{
		$session = Application::getInstance()->getSession();
		$config = Configuration::getValue('session');
		$general = is_array($config) ? ($config['handlers']['general'] ?? []) : [];
		$readOnly = (defined('BX_SECURITY_SESSION_READONLY') && BX_SECURITY_SESSION_READONLY)
			|| (is_array($general) && ($general['readOnly'] ?? false));
		if (
			!$session->isActive()
			|| $session->getId() === ''
			|| $readOnly
			|| (defined('BX_SECURITY_SESSION_VIRTUAL') && BX_SECURITY_SESSION_VIRTUAL)
		)
		{
			throw new \RuntimeException('An active writable session is required.');
		}

	}

	private function requireBatchSession(): void
	{
		$this->requireWritableSession();
	}

	private function assertCurrentCatalog(int $iblockId): void
	{
		if (!$this->writer->isCurrentCatalog($iblockId))
		{
			throw new \InvalidArgumentException('Product catalog has changed.');
		}
	}

	private function currentUserId(): int
	{
		return Container::getInstance()->getContext()->getUserId();
	}
}
