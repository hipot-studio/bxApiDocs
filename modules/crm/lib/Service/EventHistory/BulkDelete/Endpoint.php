<?php

namespace Bitrix\Crm\Service\EventHistory\BulkDelete;

use Bitrix\Crm\Restriction\RestrictionManager;
use Bitrix\Crm\Service\Container;
use Bitrix\Main\Application;

final class Endpoint
{
	private const FIELDS = [
		'BULK_DELETE_SELECT' => ['renderRef', 'mode', 'ids'],
		'BULK_DELETE_PREPARE' => ['selectionRef'],
		'BULK_DELETE_START' => ['operationRef'],
		'BULK_DELETE_STEP' => ['operationRef', 'stepRef'],
		'BULK_DELETE_CANCEL' => ['operationRef'],
	];
	private const ERROR_CODES = [
		'ACCESS_DENIED', 'INVALID_SESSID', 'INVALID_METHOD', 'INVALID_CONTEXT', 'INVALID_SELECTION',
		'EMPTY_SELECTION', 'CONTEXT_EXPIRED', 'BUSY', 'INVALID_STEP', 'OPERATION_FAILED',
	];

	private ContextStore $store;
	private SelectionProvider $provider;
	private Operation $operation;

	public function __construct(
		?ContextStore $store = null,
		?SelectionProvider $provider = null,
		?Operation $operation = null,
	)
	{
		$this->store = $store ?? new ContextStore();
		$this->provider = $provider ?? new SelectionProvider();
		$this->operation = $operation ?? new Operation($this->store, $this->provider);
	}

	/** Dispatches the confirmed history protocol without accepting raw scope from the client. */
	public function handle(string $action, array $post): array
	{
		try
		{
			$this->assertAccess($post);
			if (!isset(self::FIELDS[$action]) || ($post['ACTION'] ?? null) !== $action)
			{
				throw new \RuntimeException('INVALID_CONTEXT');
			}
			if (array_diff(array_keys($post), ['ACTION', 'sessid', ...self::FIELDS[$action]]) !== [])
			{
				throw new \RuntimeException('INVALID_CONTEXT');
			}
			$data = match ($action)
			{
				'BULK_DELETE_SELECT' => $this->select($post),
				'BULK_DELETE_PREPARE' => $this->operation->prepare($this->ref($post, 'selectionRef')),
				'BULK_DELETE_START' => $this->operation->start($this->ref($post, 'operationRef')),
				'BULK_DELETE_STEP' => $this->operation->step(
					$this->ref($post, 'operationRef'), $this->ref($post, 'stepRef'),
				),
				'BULK_DELETE_CANCEL' => $this->operation->cancel($this->ref($post, 'operationRef')),
			};

			return ['data' => $data, 'errors' => []];
		}
		catch (\Throwable $error)
		{
			$code = $error instanceof \RuntimeException && in_array($error->getMessage(), self::ERROR_CODES, true)
				? $error->getMessage() : 'OPERATION_FAILED';

			return ['errors' => [['code' => $code]]];
		}
	}

	private function assertAccess(array $post): void
	{
		if (!Application::getInstance()->getContext()->getRequest()->isPost())
		{
			throw new \RuntimeException('INVALID_METHOD');
		}
		if (!is_string($post['sessid'] ?? null) || !hash_equals(bitrix_sessid(), $post['sessid']))
		{
			throw new \RuntimeException('INVALID_SESSID');
		}
		$user = $GLOBALS['USER'] ?? null;
		$container = Container::getInstance();
		$permissions = $container->getUserPermissions();
		if (
			!$user?->IsAuthorized()
			|| (int)$user->GetID() <= 0
			|| $container->getContext()->getUserId() !== (int)$user->GetID()
			|| !$permissions->isAdmin()
			|| !$permissions->event()->canRead()
			|| !$container->getIntranetToolsManager()->checkCrmAvailability()
			|| !RestrictionManager::isHistoryViewPermitted()
		)
		{
			throw new \RuntimeException('ACCESS_DENIED');
		}
	}

	private function select(array $post): array
	{
		$mode = $post['mode'] ?? null;
		if (!in_array($mode, ['explicit', 'filter'], true) || ($mode === 'filter' && array_key_exists('ids', $post)))
		{
			throw new \RuntimeException('INVALID_SELECTION');
		}
		$ids = $post['ids'] ?? [];
		if (!is_array($ids))
		{
			throw new \RuntimeException('INVALID_SELECTION');
		}
		foreach ($ids as &$id)
		{
			if (is_string($id) && preg_match('/^[1-9][0-9]*$/D', $id) === 1 && (string)(int)$id === $id)
			{
				$id = (int)$id;
			}
			if (!is_int($id) || $id <= 0)
			{
				throw new \RuntimeException('INVALID_SELECTION');
			}
		}
		unset($id);
		$selected = $this->store->select($this->ref($post, 'renderRef'), $mode, $ids);
		$selection = $this->store->getOwned($selected['selectionRef'], (int)$GLOBALS['USER']->GetID());
		$filter = $selection['filter'];
		if ($mode === 'explicit')
		{
			$filter = ['__INNER_FILTER_SCOPE' => $filter, '@ID' => $selection['ids']];
			$upperId = max($selection['ids']);
		}
		else
		{
			$upperId = $this->provider->getUpperId($filter);
		}
		$count = $this->provider->count($filter, $upperId);
		$this->store->setSelectionScope($selected['selectionRef'], $upperId, $count);

		return $selected + ['scope' => [
			'mode' => $mode,
			'count' => $count,
			'allPages' => $mode === 'filter',
			'protectedMayRemain' => true,
		]];
	}

	private function ref(array $post, string $key): string
	{
		if (!is_string($post[$key] ?? null) || $post[$key] === '')
		{
			throw new \RuntimeException('INVALID_CONTEXT');
		}

		return $post[$key];
	}
}
