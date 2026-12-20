<?php

namespace Bitrix\Im\V2\Chat\Param;

use Bitrix\Im\Model\ChatParamTable;
use Bitrix\Im\Model\EO_ChatParam;
use Bitrix\Im\Model\EO_ChatParam_Collection;
use Bitrix\Im\V2\Registry;
use Bitrix\Im\V2\Result;
use Bitrix\Main\Application;
use Bitrix\Main\Event;
use Bitrix\Main\EventResult;
use Bitrix\Main\Loader;
use Bitrix\Main\ORM;
use IteratorAggregate;

/**
 * @implements IteratorAggregate<int,Param>
 */
class Params extends Registry
{
	public const EVENT_CHAT_PARAM_INIT = 'OnChatParamInit';
	public const
		IS_COPILOT = 'IS_COPILOT',
		COPILOT_ROLES = 'COPILOT_ROLES',
		COPILOT_MAIN_ROLE = 'COPILOT_MAIN_ROLE',
		TEXT_FIELD_ENABLED = 'TEXT_FIELD_ENABLED',
		BACKGROUND_ID = 'BACKGROUND_ID',
		CONTAINS_COLLABER = 'CONTAINS_COLLABER',
		CONTAINS_GUEST = 'CONTAINS_GUEST',
		MANAGE_MESSAGES_AUTO_DELETE = 'MANAGE_MESSAGES_AUTO_DELETE',
		MANAGE_GUEST_INVITES = 'MANAGE_GUEST_INVITES',
		MANAGE_DELETE = 'MANAGE_DELETE',
		COPILOT_ENGINE_CODE = 'COPILOT_ENGINE_CODE',
		USER_DELETE_MESSAGE_DISABLED = 'USER_DELETE_MESSAGE_DISABLED',
		COPILOT_TITLE_IS_CUSTOM = 'COPILOT_TITLE_IS_CUSTOM',
		COPILOT_TITLE_IS_DEFAULT = 'COPILOT_TITLE_IS_DEFAULT',
		COPILOT_TITLE_LEGACY_DRAFT_ORIGIN = 'COPILOT_TITLE_LEGACY_DRAFT_ORIGIN',
		IS_COPILOT_DRAFT = 'IS_COPILOT_DRAFT',
		THREADS_ENABLED = 'THREADS_ENABLED',
		MANAGE_THREAD_CREATE = 'MANAGE_THREAD_CREATE',
		MANAGE_THREAD_POST = 'MANAGE_THREAD_POST',
		FIRST_REPLY_COUNTED = 'FIRST_REPLY_COUNTED',
		HISTORY_START_ID = 'HISTORY_START_ID',
		SELF_HISTORY_START_ID = 'SELF_HISTORY_START_ID',
		// The chat was created by the mobile voice widget: the analytics of the chat carries its origin.
		COPILOT_ORIGIN = 'COPILOT_ORIGIN'
	;

	public const CHAT_PARAMS = [
		self::IS_COPILOT,
		self::COPILOT_ROLES,
		self::COPILOT_MAIN_ROLE,
		self::TEXT_FIELD_ENABLED,
		self::CONTAINS_COLLABER,
		self::CONTAINS_GUEST,
		self::BACKGROUND_ID,
		self::MANAGE_MESSAGES_AUTO_DELETE,
		self::MANAGE_GUEST_INVITES,
		self::MANAGE_DELETE,
		self::COPILOT_ENGINE_CODE,
		self::USER_DELETE_MESSAGE_DISABLED,
		self::COPILOT_TITLE_IS_CUSTOM,
		self::COPILOT_TITLE_IS_DEFAULT,
		self::IS_COPILOT_DRAFT,
		self::THREADS_ENABLED,
		self::MANAGE_THREAD_CREATE,
		self::MANAGE_THREAD_POST,
		self::FIRST_REPLY_COUNTED,
		self::HISTORY_START_ID,
		self::SELF_HISTORY_START_ID,
		self::COPILOT_ORIGIN,
	];

	protected int $chatId;
	protected string $paramName = '';
	protected bool $isCreated = false;
	// Свойство и раньше заводилось на лету в load()/unload(); с PHP 8.2 это депрекация, и она писалась в php-лог
	// по записи на каждый вызов — 2,5 тысячи за ночной проход 22.09.2026.
	protected bool $isLoaded = false;
	protected array $droppedItems = [];
	protected static ?array $eventParams = null;

	private const CACHE_TTL = 18144000;
	private const PARAMS_LOCK_TIMEOUT = 3;
	private const PARAMS_LOCK_PREFIX = 'IM_CHAT_PARAMS_';
	private static ?array $instance = [];
	private static array $paramsLockDepth = [];

	private function __construct(object|array $array = [], int $flags = 0, string $iteratorClass = "ArrayIterator")
	{
		parent::__construct($array, $flags, $iteratorClass);
	}

	public static function getInstance(int $chatId): Params
	{
		if (isset(self::$instance[$chatId]))
		{
			return self::$instance[$chatId];
		}

		self::$instance[$chatId] = new static();

		return self::$instance[$chatId]->setChatId($chatId)->getParams();
	}

	protected function createParam($paramName): Param
	{
		$eventParam = $this->createEventParam($paramName);
		if (isset($eventParam))
		{
			return $eventParam;
		}

		return match ($paramName) {
			self::CONTAINS_COLLABER,
			self::CONTAINS_GUEST,
			self::TEXT_FIELD_ENABLED,
			self::IS_COPILOT,
			self::USER_DELETE_MESSAGE_DISABLED,
			self::COPILOT_TITLE_IS_CUSTOM,
			self::COPILOT_TITLE_IS_DEFAULT,
			self::COPILOT_TITLE_LEGACY_DRAFT_ORIGIN,
			self::IS_COPILOT_DRAFT,
			self::THREADS_ENABLED,
			self::FIRST_REPLY_COUNTED => (new Param())->setType(Param::TYPE_BOOL),
			self::HISTORY_START_ID,
			self::SELF_HISTORY_START_ID => (new Param())->setType(Param::TYPE_INT),
			default => (new Param())->setType(Param::TYPE_STRING),
		};
	}

	protected function createEventParam(string $paramName): ?Param
	{
		foreach (self::$eventParams as $name => $data)
		{
			if ($name === $paramName)
			{
				if (isset($data['type']) && $this->isValidType((string)$data['type']))
				{
					return (new Param())->setType($data['type']);
				}

				if (
					Loader::includeModule($data['moduleId'])
					&& class_exists($data['className'])
					&& is_subclass_of($data['className'], Param::class)
				)
				{
					return (new $data['className']);
				}
			}
		}

		return null;
	}

	protected function load($source): Params
	{
		if (self::$eventParams === null)
		{
			$this->getParamsByEvent();
		}

		if (is_array($source))
		{
			$this->initByArray($source);
		}
		elseif ($source instanceof ORM\Objectify\Collection)
		{
			$this->initByEntitiesCollection($source);
		}
		elseif ($source instanceof ORM\Objectify\EntityObject)
		{
			$this->initByDataEntity($source);
		}

		$this->isLoaded = true;

		return $this;
	}

	protected function isValidType(string $type): bool
	{
		return in_array($type, Param::PARAM_TYPES, true);
	}

	protected function getParamsByEvent(): void
	{
		$allParams = [];

		$event = new Event('im', self::EVENT_CHAT_PARAM_INIT);
		$event->send();
		$resultList = $event->getResults();

		foreach ($resultList as $eventResult)
		{
			if ($eventResult->getType() === EventResult::SUCCESS)
			{
				$params = $eventResult->getParameters();

				if (is_array($params))
				{
					foreach ($params as $paramName => $paramData)
					{
						$allParams[$paramName] = $paramData;
					}
				}
			}
		}

		self::$eventParams = $allParams;
	}

	public static function loadWithoutChat(array $source): self
	{
		$params = new self;
		$source = $params->filterParamData($source);

		foreach ($source as $key => $item)
		{
			if (!isset($item['CHAT_ID']))
			{
				$source[$key]['CHAT_ID'] = 0;
			}
		}

		$params->setChatId(0);
		$params->setIsCreated(true);

		return $params->load($source);
	}

	public function saveWithNewChatId(int $chatId): Result
	{
		$this->setChatId($chatId);
		foreach ($this as $item)
		{
			$item->setChatId($chatId);
		}

		$this->setIsCreated(false);

		return $this->save();
	}

	protected function getParams(): Params
	{
		$chatId = $this->getChatId();
		$params = self::readCachedParams($chatId);

		if ($params === null)
		{
			$params = self::fillParamsCache($chatId);
		}

		$this->load($params);

		return $this;
	}

	/**
	 * Null stands for a chat the cache says nothing about, an empty array for a chat it knows has no
	 * parameters: the caller has to tell the two apart to decide what still has to be selected.
	 */
	private static function readCachedParams(int $chatId): ?array
	{
		$cache = Application::getInstance()->getCache();

		if (!$cache->initCache(self::CACHE_TTL, self::getCacheIdByChatId($chatId), self::getCacheDirByChatId($chatId)))
		{
			return null;
		}

		$stored = $cache->getVars();
		if (!is_array($stored) || self::isGenerationEnvelope($stored))
		{
			return is_array($stored) ? null : [];
		}

		return $stored;
	}

	private static function writeCachedParams(int $chatId, array $params): void
	{
		$cache = Application::getInstance()->getCache();
		$directory = self::getCacheDirByChatId($chatId);
		$cache->cleanDir($directory);

		if ($cache->startDataCache(self::CACHE_TTL, self::getCacheIdByChatId($chatId), $directory))
		{
			$cache->endDataCache($params);
		}
	}

	/**
	 * Re-reads the parameters from the database, dropping the cached copy first.
	 * A parameter loaded earlier and deleted since is not dropped from this object:
	 * the re-read exists for values that move, not for ones that disappear.
	 */
	public function reload(): Params
	{
		self::cleanCache($this->getChatId());

		return $this->getParams();
	}

	protected function initByEntitiesCollection(ORM\Objectify\Collection $entitiesCollection): Params
	{
		/** @var EO_ChatParam $entity */
		foreach ($entitiesCollection as $entity)
		{
			$paramName = $entity->getParamName();
			if (!parent::offsetExists($paramName))
			{
				$this[$paramName] = $this->createParam($paramName);
			}

			$item = $this[$paramName];

			$entity->setChatId($this->getChatId());
			$item->load($entity);
		}

		return $this;
	}

	protected function initByArray(array $items): Params
	{
		foreach ($items as $entityId => $entity)
		{
			if (is_array($entity) && isset($entity['PARAM_NAME']))
			{
				$paramName = $entity['PARAM_NAME'];
				if (!parent::offsetExists($paramName))
				{
					$this[$paramName] = $this->createParam($paramName);
				}

				$item = $this[$paramName];

				$entity['CHAT_ID'] = $this->getChatId();
				$item->load($entity);
			}
		}

		return $this;
	}

	protected function initByDataEntity(ORM\Objectify\EntityObject $entity): Params
	{
		$paramName = $entity->getParamName();
		if (!parent::offsetExists($paramName))
		{
			$this[$paramName] = $this->createParam($paramName);
		}

		$item = $this[$paramName];

		$entity->setChatId($this->getChatId());
		$item->load($entity);

		return $this;
	}

	public function save(): Result
	{
		$result = new Result;

		/** @var EO_ChatParam_Collection $dataEntityCollection */
		$entityCollectionClass = Param::getDataClass()::getCollectionClass();
		$dataEntityCollection = new $entityCollectionClass;

		$dropNames = [];

		$itemKeyToUnset = [];
		foreach ($this as $item)
		{
			if ($item->isDeleted())
			{
				$itemKeyToUnset[] = $item->getName();
				continue;
			}
			if (!$item->hasValue())
			{
				continue;
			}

			if ($item instanceof Param)
			{
				if (!$item->isChanged())
				{
					continue;
				}

				$prepareResult = $item->prepareFields();
				if ($prepareResult->isSuccess())
				{
					if ($prepareResult->getData()['SKIP_SAVE'] ?? false)
					{
						continue;
					}
					if ($item->isChanged())
					{
						$dataEntityCollection->add($item->getDataEntity());
						$item->markChanged(false);
					}
				}
				else
				{
					$result->addErrors($prepareResult->getErrors());
				}
			}
		}
		$this->unsetByKeys($itemKeyToUnset);

		foreach ($this->droppedItems as $item)
		{
			if ($item instanceof Param)
			{
				$dropNames[] = $item->getName();
			}
		}
		$dropIds = [];
		if ($dropNames !== [])
		{
			$dropIds = ChatParamTable::query()
				->setSelect(['ID'])
				->where('CHAT_ID', $this->chatId)
				->whereIn('PARAM_NAME', $dropNames)
				->fetchCollection()
				->getIdList()
			;
		}

		$saveResult = $dataEntityCollection->save(true);
		if ($saveResult->isSuccess())
		{
			if (!empty($dropIds))
			{
				ChatParamTable::deleteBatch(['=ID' => $dropIds]);
			}

			self::cleanCache($this->chatId);

			$this->droppedItems = [];
		}
		else
		{
			$result->addErrors($saveResult->getErrors());
		}

		return $result;
	}

	public function addParamByName(string $paramName, mixed $paramValue, bool $withSave = true): Result
	{
		$result = new Result();

		if (!$this->isValidParamName($paramName))
		{
			return $result;
		}

		$this->load([['CHAT_ID' => $this->getChatId(), 'PARAM_NAME' => $paramName, 'PARAM_VALUE' => $paramValue]]);

		if ($this->get($paramName) !== null)
		{
			$this->get($paramName)->markChanged();
		}

		if ($withSave)
		{
			return $this->save();
		}

		return $result;
	}

	public function addParamByArray(?array $chatParams): Result
	{
		$result = new Result();

		if (!isset($chatParams))
		{
			return $result;
		}

		$chatParams = $this->filterParamData($chatParams);

		$addParams = [];
		foreach ($chatParams as $chatParam)
		{
			if (!isset($chatParam['PARAM_NAME']) || !isset($chatParam['PARAM_VALUE']))
			{
				continue;
			}

			switch ($chatParam['PARAM_NAME'])
			{
				default:
					$addParams[] = [
						'CHAT_ID' => $this->getChatId(),
						'PARAM_NAME' => $chatParam['PARAM_NAME'] ?? null,
						'PARAM_VALUE' => $chatParam['PARAM_VALUE'] ?? null,
					];
			}
		}

		$this->load($addParams);

		foreach ($addParams as $param)
		{
			if ($this->get($param['PARAM_NAME']) !== null)
			{
				$this->get($param['PARAM_NAME'])->markChanged();
			}
		}

		return $this->save();
	}

	public function addParamByObject(Param $param): Result
	{
		if ($param->getName() !== null)
		{
			$this[$param->getName()] = $param;
			$param->setChatId($this->getChatId());

			return $this->save();
		}

		return (new Result())->addError((new ParamError(ParamError::EMPTY_PARAM_NAME)));
	}

	public function isValidParamName(string $paramName): bool
	{
		foreach (self::$eventParams as $name => $param)
		{
			if ($paramName === $name)
			{
				return true;
			}
		}

		return in_array($paramName, self::CHAT_PARAMS, true);
	}

	protected function filterParamData(array $chatParams): array
	{
		foreach ($chatParams as $key => $chatParam)
		{
			if (!is_array($chatParam))
			{
				unset($chatParams[$key]);
				continue;
			}

			if (!isset($chatParam['PARAM_NAME']) || !isset($chatParam['PARAM_VALUE']))
			{
				unset($chatParams[$key]);
			}
		}

		return $chatParams;
	}

	public function updateParam(string $paramName, $paramValue): Result
	{
		if ($this->offsetExists($paramName))
		{
			$param = $this->offsetGet($paramName);

			if ($param instanceof Param)
			{
				$param->setValue($paramValue);
				return $this->save();
			}
		}

		return (new Result())->addError((new ParamError(ParamError::EMPTY_PARAM)));
	}

	/**
	 * Drops all message params.
	 */
	public function deleteAll(): Params
	{
		$keysToUnset = [];
		foreach ($this as $key => $item)
		{
			$keysToUnset[$key] = $key;
		}
		$this->unsetByKeys($keysToUnset);

		if ($this->getChatId())
		{
			$filter = [
				'=CHAT_ID' => $this->getChatId(),
			];

			ChatParamTable::deleteBatch($filter);
		}

		$this->droppedItems = [];
		$this->isLoaded = false;

		self::cleanCache($this->getChatId());

		return $this;
	}

	/**
	 * Deletes the param like deleteParam(), but reports whether this call actually
	 * removed the stored row. Under concurrent requests only one caller gets true,
	 * so once-only transitions can be safely bound to the returned value.
	 */
	public function tryDeleteParam(string $paramName): bool
	{
		if (!$this->offsetExists($paramName) || !$this->getChatId())
		{
			return false;
		}

		$filter = [
			'=CHAT_ID' => $this->getChatId(),
			'=PARAM_NAME' => $paramName,
		];

		$connection = Application::getConnection();
		ChatParamTable::deleteBatch($filter);
		$deleted = $connection->getAffectedRowsCount() > 0;

		$this->unsetByKeys([$paramName]);
		self::cleanCache($this->getChatId());

		return $deleted;
	}

	public function deleteParam(string $paramName, bool $withSave = true): Params
	{
		if (!$this->offsetExists($paramName))
		{
			return $this;
		}

		if (!$withSave)
		{
			$this->offsetUnset($paramName);
		}
		elseif ($this->getChatId())
		{
			$filter = [
				'=CHAT_ID' => $this->getChatId(),
				'=PARAM_NAME' => $paramName,
			];

			ChatParamTable::deleteBatch($filter);

			$this->unsetByKeys([$paramName]);
			self::cleanCache($this->getChatId());
		}

		return $this;
	}

	/**
	 * @param string $key
	 * @return void
	 */
	public function offsetUnset($key): void
	{
		if ($this->offsetExists($key))
		{
			$this[$key]->markDrop();
			$this->droppedItems[] = $this[$key];
		}

		parent::offsetUnset($key);
	}

	public function get(string $paramName): ?Param
	{
		return $this[$paramName] ?? null;
	}

	public function getChatId(): int
	{
		return $this->chatId;
	}

	public function setChatId(int $chatId): self
	{
		$this->chatId = $chatId;
		foreach ($this as $param)
		{
			$param->setChatId($this->chatId);
		}

		return $this;
	}

	public function isCreated(): bool
	{
		return $this->isCreated;
	}
	public function setIsCreated(bool $isCreated): void
	{
		$this->isCreated = $isCreated;
	}

	private static function getCacheIdByChatId(int $chatId): string
	{
		return "chat_params_{$chatId}";
	}

	private static function getCacheDirByChatId(int $chatId): string
	{
		$cacheSubDir = $chatId % 100;

		return "/bx/imc/chatdata/params/1/{$cacheSubDir}/{$chatId}";
	}

	/**
	 * The cold fill holds this lock from the database read through the cache write.
	 * Invalidation returns only after it has taken the same lock and deleted that copy.
	 */
	public static function cleanCache(int $chatId): void
	{
		while (!self::withParamsLock($chatId, static function () use ($chatId): void {
			self::deleteCachedParams($chatId);
		}))
		{
		}
	}

	private static function selectParams(int $chatId): array
	{
		return Param::getDataClass()::query()
			->setSelect(['ID', 'CHAT_ID', 'PARAM_NAME', 'PARAM_VALUE', 'PARAM_JSON'])
			->where('CHAT_ID', '=', $chatId)
			->fetchAll()
		;
	}

	/**
	 * MySQL 5.6 releases a named lock when the same connection calls GET_LOCK again, therefore a nested
	 * call from reload() only counts depth. lock and unlock stay on the master connection: a PostgreSQL
	 * slave would run bx_release_lock on another session and leave the advisory lock held.
	 */
	private static function withParamsLock(int $chatId, callable $action, int $timeout = self::PARAMS_LOCK_TIMEOUT): bool
	{
		$depth = self::$paramsLockDepth[$chatId] ?? 0;
		if ($depth === 0)
		{
			$locked = self::onMaster(static function () use ($chatId, $timeout): bool {
				return Application::getConnection()->lock(
					self::PARAMS_LOCK_PREFIX . $chatId,
					$timeout,
				);
			});
			if (!$locked)
			{
				return false;
			}
		}

		self::$paramsLockDepth[$chatId] = $depth + 1;
		try
		{
			$action();

			return true;
		}
		finally
		{
			self::$paramsLockDepth[$chatId]--;
			if (self::$paramsLockDepth[$chatId] === 0)
			{
				unset(self::$paramsLockDepth[$chatId]);
				self::onMaster(static function () use ($chatId): void {
					Application::getConnection()->unlock(self::PARAMS_LOCK_PREFIX . $chatId);
				});
			}
		}
	}

	/**
	 * The master read and the cache write stay inside the lock. A timed-out lock still answers
	 * from the master and does not store that answer.
	 */
	private static function fillParamsCache(int $chatId): array
	{
		$selected = null;
		$stored = self::withParamsLock($chatId, static function () use ($chatId, &$selected): void {
			$selected = self::readCachedParams($chatId);
			if ($selected === null)
			{
				$selected = self::selectParamsFromMaster($chatId);
				self::writeCachedParams($chatId, $selected);
			}
		});
		if (!$stored)
		{
			return self::selectParamsFromMaster($chatId);
		}

		return $selected ?? [];
	}

	private static function selectParamsFromMaster(int $chatId): array
	{
		return self::onMaster(static function () use ($chatId): array {
			return self::selectParams($chatId);
		});
	}

	private static function onMaster(callable $action): mixed
	{
		$pool = Application::getInstance()->getConnectionPool();
		$pool->useMasterOnly(true);
		try
		{
			return $action();
		}
		finally
		{
			$pool->useMasterOnly(false);
		}
	}

	private static function isGenerationEnvelope(array $stored): bool
	{
		return array_key_exists('generation', $stored) && array_key_exists('rows', $stored);
	}

	private static function deleteCachedParams(int $chatId): void
	{
		Application::getInstance()->getCache()->cleanDir(self::getCacheDirByChatId($chatId));
	}
}
