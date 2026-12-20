<?php

declare(strict_types=1);

namespace Bitrix\Disk\Integration\AiAssistant\Tool;

use Bitrix\AiAssistant\Definition\Tool\Contract\ToolContract;
use Bitrix\AiAssistant\Exceptions\ValidationException;
use Bitrix\AiAssistant\Facade\TracedLogger;
use Bitrix\Disk\Integration\AiAssistant\Service\DiskMcpService;
use Bitrix\Disk\Integration\AiAssistant\Service\ObjectSelector;
use Bitrix\Main\Application;
use Bitrix\Main\Authentication\Context as UserAuthenticationContext;
use InvalidArgumentException;

abstract class BaseDiskTool extends ToolContract
{
	private const USER_SESSION_KEYS = ['SESS_AUTH', 'SESS_OPERATIONS'];
	private const OBJECT_ID_FIELDS = ['fileId', 'folderId', 'targetFolderId', 'fileIds', 'folderIds'];
	private const OBJECT_CODE_FIELDS = ['fileUniqueCode', 'folderUniqueCode', 'targetFolderUniqueCode'];

	private ?DiskMcpService $diskService = null;

	public function __construct(TracedLogger $tracedLogger)
	{
		parent::__construct($tracedLogger);
	}

	public function run(int $userId, ...$args): array
	{
		if ($userId <= 0)
		{
			throw new InvalidArgumentException('User id must be greater than zero.');
		}
		$this->validateObjectSelectorMode($args);

		$context = $this->captureCurrentUserContext();

		try
		{
			$user = new \CUser();
			$authContext = (new UserAuthenticationContext())->setUserId($userId);
			if ($user->UpdateSessionData($authContext) === false)
			{
				throw new InvalidArgumentException('User id must reference an active user.');
			}
			$GLOBALS['USER'] = $user;

			return parent::run($userId, ...$args);
		}
		finally
		{
			$this->restoreCurrentUserContext($context);
		}
	}

	private function validateObjectSelectorMode(array $args): void
	{
		$hasId = (bool)array_intersect_key($args, array_flip(self::OBJECT_ID_FIELDS));
		$hasCode = (bool)array_intersect_key($args, array_flip(self::OBJECT_CODE_FIELDS));
		foreach (['files' => 'fileId', 'folders' => 'folderId'] as $list => $idField)
		{
			foreach ((array)($args[$list] ?? []) as $item)
			{
				if (is_array($item))
				{
					$hasId = $hasId || array_key_exists($idField, $item);
					$hasCode = $hasCode || array_key_exists('uniqueCode', $item);
				}
			}
		}
		if ($hasId && $hasCode)
		{
			throw new ValidationException('Use either object IDs or unique codes throughout the request.');
		}
	}

	public function canList(int $userId): bool
	{
		return $userId > 0;
	}

	public function canRun(int $userId): bool
	{
		return $userId > 0;
	}

	protected function getDiskService(): DiskMcpService
	{
		if ($this->diskService === null)
		{
			$this->diskService = new DiskMcpService();
		}

		return $this->diskService;
	}

	protected function intArg(array $args, string $name, ?int $default = null): ?int
	{
		if (!array_key_exists($name, $args) || $args[$name] === null || $args[$name] === '')
		{
			return $default;
		}

		return (int)$args[$name];
	}

	protected function stringArg(array $args, string $name, ?string $default = null): ?string
	{
		if (!array_key_exists($name, $args) || $args[$name] === null)
		{
			return $default;
		}

		$value = trim((string)$args[$name]);

		return $value === '' ? $default : $value;
	}

	protected function objectSelectorArg(array $args, string $idField, string $uniqueCodeField): ?ObjectSelector
	{
		if (!array_key_exists($uniqueCodeField, $args))
		{
			$id = $this->intArg($args, $idField);
			if ($id !== null && $id <= 0)
			{
				throw new ValidationException("{$idField} must be a positive integer.");
			}

			return $id === null ? null : new ObjectSelector(id: $id);
		}

		if (array_key_exists($idField, $args))
		{
			throw new ValidationException("Specify only one of {$idField} and {$uniqueCodeField}.");
		}

		$uniqueCode = $args[$uniqueCodeField];
		if (!is_string($uniqueCode) || $uniqueCode === '')
		{
			throw new ValidationException("{$uniqueCodeField} must be a non-empty string.");
		}

		return new ObjectSelector(uniqueCode: $uniqueCode);
	}

	protected function objectSelectorListArg(
		array $args,
		string $idsField,
		string $objectsField,
		string $idField,
	): ?array
	{
		if (!array_key_exists($objectsField, $args))
		{
			if (!array_key_exists($idsField, $args))
			{
				throw new ValidationException("Specify either {$idsField} or {$objectsField}.");
			}
			$ids = $args[$idsField];
			if (!is_array($ids) || !array_is_list($ids) || $ids === [])
			{
				throw new ValidationException("{$idsField} must be a non-empty list of object IDs.");
			}

			return null;
		}
		if (array_key_exists($idsField, $args))
		{
			throw new ValidationException("Specify only one of {$idsField} and {$objectsField}.");
		}
		$items = $args[$objectsField];
		if (!is_array($items) || !array_is_list($items) || $items === [])
		{
			throw new ValidationException("{$objectsField} must be a non-empty list of object selectors.");
		}

		$selectors = [];
		foreach ($items as $index => $item)
		{
			if (!is_array($item) || count($item) !== 1)
			{
				throw new ValidationException("{$objectsField}[{$index}] must contain only {$idField} or uniqueCode.");
			}
			if (array_key_exists($idField, $item) && (!is_int($item[$idField]) || $item[$idField] <= 0))
			{
				throw new ValidationException("{$objectsField}[{$index}].{$idField} must be a positive integer.");
			}
			$selectors[] = $this->requiredObjectSelectorArg($item, $idField, 'uniqueCode');
		}

		return $selectors;
	}

	protected function requiredObjectSelectorArg(array $args, string $idField, string $uniqueCodeField): ObjectSelector
	{
		return $this->objectSelectorArg($args, $idField, $uniqueCodeField)
			?? throw new ValidationException("Specify either {$idField} or {$uniqueCodeField}.")
		;
	}

	protected function uniqueCodeSchema(): array
	{
		return ['type' => 'string', 'minLength' => 1];
	}

	protected function objectSelectorListSchema(string $idField): array
	{
		return [
			'type' => 'object',
			'properties' => [
				$idField => ['type' => 'integer', 'minimum' => 1],
				'uniqueCode' => $this->uniqueCodeSchema(),
			],
			'additionalProperties' => false,
		];
	}

	protected function boolArg(array $args, string $name, bool $default = false): bool
	{
		if (!array_key_exists($name, $args))
		{
			return $default;
		}

		return (bool)$args[$name];
	}

	protected function limitArg(array $args): int
	{
		return max(1, min((int)($args['limit'] ?? 20), 50));
	}

	protected function offsetArg(array $args): int
	{
		return max(0, (int)($args['offset'] ?? 0));
	}

	private function captureCurrentUserContext(): array
	{
		$session = Application::getInstance()->getKernelSession();
		$sessionContext = [];

		foreach (self::USER_SESSION_KEYS as $key)
		{
			$sessionContext[$key] = [
				'exists' => $session->has($key),
				'value' => $session[$key] ?? null,
			];
		}

		return [
			'user' => [
				'exists' => array_key_exists('USER', $GLOBALS),
				'value' => $GLOBALS['USER'] ?? null,
			],
			'session' => $sessionContext,
		];
	}

	private function restoreCurrentUserContext(array $context): void
	{
		$session = Application::getInstance()->getKernelSession();
		foreach ($context['session'] as $key => $state)
		{
			if ($state['exists'])
			{
				$session[$key] = $state['value'];
			}
			else
			{
				unset($session[$key]);
			}
		}

		if ($context['user']['exists'])
		{
			$GLOBALS['USER'] = $context['user']['value'];
		}
		else
		{
			unset($GLOBALS['USER']);
		}
	}
}
