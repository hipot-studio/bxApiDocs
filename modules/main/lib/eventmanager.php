<?php

/**
 * Bitrix Framework
 * @package bitrix
 * @subpackage main
 * @copyright 2001-2026 Bitrix
 */

namespace Bitrix\Main;

use Bitrix\Main\DI\ServiceLocator;

class EventManager
{
	protected const CACHE_ID = 'b_module_to_module_v4';
	protected const CACHE_DIR = 'b_module_to_module';

	/**
	 * Events of almost every hit: their handlers are kept in the common cache entry,
	 * the handlers of other events are loaded per module on the first event of the module.
	 * Frequent kernel events usually have no handlers, but are listed too: otherwise each of them
	 * would load the entry of all other MAIN handlers.
	 */
	protected const HOT_EVENTS = [
		'MAIN' => [
			'ONPAGESTART' => true,
			'ONBEFOREPROLOG' => true,
			'ONPROLOG' => true,
			'ONEPILOG' => true,
			'ONAFTEREPILOG' => true,
			'ONBEFOREENDBUFFERCONTENT' => true,
			'ONENDBUFFERCONTENT' => true,
			'ONGETCURRENTSITETEMPLATE' => true,
			'ONBEFOREUSERLOGINBYHTTPAUTH' => true,
			'ONUSERTYPEBUILDLIST' => true,
			'ONUSERTYPEENTITYORMMAP' => true,
			'ONGETUSERFIELDTYPEFACTORY' => true,
			'ONGETSTATICCACHEPROVIDER' => true,
			'ONAUTHPROVIDERSBUILDLIST' => true,
			'ONPANELCREATE' => true,
			'ONADMININFORMERINSERTITEMS' => true,
			'ONFILEREWRITE' => true,
			'ONGETFILESRC' => true,
			'ONBEFORERESIZEIMAGE' => true,
			'ONAFTERRESIZEIMAGE' => true,
		],
	];

	/**
	 * @var EventManager
	 */
	protected static $instance;
	protected $handlers = [];
	/** @var array<string, true> */
	protected array $loadedHandlerSegments = [];
	/** @var array<string, array> */
	protected static array $eventHandlersByModule = [];

	protected function __construct()
	{
	}

	/**
	 * @static
	 * @return EventManager
	 */
	public static function getInstance()
	{
		if (!isset(self::$instance))
		{
			$c = __CLASS__;
			self::$instance = new $c;
		}

		return self::$instance;
	}

	/**
	 * @static
	 * @param EventManager $instance
	 */
	public static function setInstance($instance)
	{
		$c = __CLASS__;
		if ($instance instanceof $c)
		{
			self::$instance = $instance;
		}
	}

	protected function addEventHandlerInternal($fromModuleId, $eventType, $callback, $includeFile, $sort, $version)
	{
		$event = [
			'FROM_MODULE_ID' => $fromModuleId,
			'MESSAGE_ID' => $eventType,
			'CALLBACK' => $callback,
			'SORT' => (int)$sort,
			'FULL_PATH' => $includeFile,
			'VERSION' => $version,
			'TO_NAME' => $this->formatEventName(['CALLBACK' => $callback]),
		];

		$fromModuleId = strtoupper($fromModuleId);
		$eventType = strtoupper($eventType);

		if (!isset($this->handlers[$fromModuleId]) || !is_array($this->handlers[$fromModuleId]))
		{
			$this->handlers[$fromModuleId] = [];
		}

		$events = &$this->handlers[$fromModuleId];

		if (empty($events[$eventType]) || !is_array($events[$eventType]))
		{
			$events[$eventType] = [$event];
			$eventHandlerKey = 0;
		}
		else
		{
			$newEvents = [];
			$eventHandlerKey = max(array_keys($events[$eventType])) + 1;

			foreach ($events[$eventType] as $key => $value)
			{
				if ($value['SORT'] > $event['SORT'])
				{
					$newEvents[$eventHandlerKey] = $event;
				}

				$newEvents[$key] = $value;
			}
			$newEvents[$eventHandlerKey] = $event;
			$events[$eventType] = $newEvents;
		}

		return $eventHandlerKey;
	}

	public function addEventHandler($fromModuleId, $eventType, callable $callback, $includeFile = false, $sort = 100)
	{
		return $this->addEventHandlerInternal($fromModuleId, $eventType, $callback, $includeFile, $sort, 2);
	}

	/**
	 * @param $fromModuleId
	 * @param $eventType
	 * @param $callback
	 * @param bool $includeFile
	 * @param int $sort
	 * @return int
	 */
	public function addEventHandlerCompatible($fromModuleId, $eventType, $callback, $includeFile = false, $sort = 100)
	{
		return $this->addEventHandlerInternal($fromModuleId, $eventType, $callback, $includeFile, $sort, 1);
	}

	public function removeEventHandler($fromModuleId, $eventType, $iEventHandlerKey)
	{
		$fromModuleId = strtoupper($fromModuleId);
		$eventType = strtoupper($eventType);

		if (isset($this->handlers[$fromModuleId][$eventType][$iEventHandlerKey]))
		{
			unset($this->handlers[$fromModuleId][$eventType][$iEventHandlerKey]);
			return true;
		}

		return false;
	}

	public function unRegisterEventHandler($fromModuleId, $eventType, $toModuleId, $toClass = '', $toMethod = '', $toPath = '', $toMethodArg = [])
	{
		$fromModuleId = strtolower($fromModuleId);
		$toMethodArg = (!is_array($toMethodArg) || empty($toMethodArg) ? '' : serialize($toMethodArg));

		$connection = Application::getConnection();
		$sqlHelper = $connection->getSqlHelper();

		$sql =
			"DELETE FROM b_module_to_module " .
			"WHERE FROM_MODULE_ID='" . $sqlHelper->forSql($fromModuleId) . "'" .
			"	AND MESSAGE_ID='" . $sqlHelper->forSql($eventType) . "' " .
			"	AND TO_MODULE_ID='" . $sqlHelper->forSql($toModuleId) . "' " .
			(($toClass != '') ? " AND TO_CLASS='" . $sqlHelper->forSql($toClass) . "' " : " AND (TO_CLASS='' OR TO_CLASS IS NULL) ") .
			(($toMethod != '') ? " AND TO_METHOD='" . $sqlHelper->forSql($toMethod) . "'" : " AND (TO_METHOD='' OR TO_METHOD IS NULL) ") .
			(($toPath != '' && $toPath !== 1/*controller disconnect correction*/) ? " AND TO_PATH='" . $sqlHelper->forSql($toPath) . "'" : " AND (TO_PATH='' OR TO_PATH IS NULL) ") .
			(($toMethodArg != '') ? " AND TO_METHOD_ARG='" . $sqlHelper->forSql($toMethodArg) . "'" : " AND (TO_METHOD_ARG='' OR TO_METHOD_ARG IS NULL) ");

		$connection->queryExecute($sql);

		if ($connection->getAffectedRowsCount() > 0)
		{
			$this->clearLoadedHandlersByModule($fromModuleId);
		}
	}

	public function registerEventHandler($fromModuleId, $eventType, $toModuleId, $toClass = '', $toMethod = '', $sort = 100, $toPath = '', $toMethodArg = [])
	{
		$this->registerEventHandlerInternal($fromModuleId, $eventType, $toModuleId, $toClass, $toMethod, $sort, $toPath, $toMethodArg, 2);
	}

	public function registerEventHandlerCompatible($fromModuleId, $eventType, $toModuleId, $toClass = '', $toMethod = '', $sort = 100, $toPath = '', $toMethodArg = [])
	{
		$this->registerEventHandlerInternal($fromModuleId, $eventType, $toModuleId, $toClass, $toMethod, $sort, $toPath, $toMethodArg, 1);
	}

	protected function registerEventHandlerInternal($fromModuleId, $eventType, $toModuleId, $toClass, $toMethod, $sort, $toPath, $toMethodArg, $version)
	{
		$fromModuleId = strtolower($fromModuleId);
		$moduleId = $fromModuleId;
		$toMethodArg = (!is_array($toMethodArg) || empty($toMethodArg) ? '' : serialize($toMethodArg));
		$sort = intval($sort);
		$version = intval($version);

		$uniqueID = md5(mb_strtolower($fromModuleId . '.' . $eventType . '.' . $toModuleId . '.' . $toPath . '.' . $toClass . '.' . $toMethod . '.' . $toMethodArg . '.' . $version));

		$connection = Application::getConnection();
		$sqlHelper = $connection->getSqlHelper();

		$fromModuleId = $sqlHelper->forSql($fromModuleId);
		$eventType = $sqlHelper->forSql($eventType);
		$toModuleId = $sqlHelper->forSql($toModuleId);
		$toClass = $sqlHelper->forSql($toClass);
		$toMethod = $sqlHelper->forSql($toMethod);
		$toPath = $sqlHelper->forSql($toPath);
		$toMethodArg = $sqlHelper->forSql($toMethodArg);

		$fields = '(SORT, FROM_MODULE_ID, MESSAGE_ID, TO_MODULE_ID, TO_CLASS, TO_METHOD, TO_PATH, TO_METHOD_ARG, VERSION, UNIQUE_ID)';
		$values = "(" . $sort . ", '" . $fromModuleId . "', '" . $eventType . "', '" . $toModuleId . "', " . "   '" . $toClass . "', '" . $toMethod . "', '" . $toPath . "', '" . $toMethodArg . "', " . $version . ", '" . $uniqueID . "')";
		$sql = $sqlHelper->getInsertIgnore('b_module_to_module', $fields, 'VALUES ' . $values);

		$connection->queryExecute($sql);

		if ($connection->getAffectedRowsCount() > 0)
		{
			$this->clearLoadedHandlersByModule($moduleId);
		}
	}

	protected function formatEventName($event)
	{
		$name = '';
		if (isset($event['CALLBACK']))
		{
			if (is_array($event['CALLBACK']))
			{
				$name .= (is_object($event['CALLBACK'][0]) ? get_class($event['CALLBACK'][0]) : $event['CALLBACK'][0]) . '::' . $event['CALLBACK'][1];
			}
			elseif (is_callable($event['CALLBACK']))
			{
				$name .= 'callable';
			}
			else
			{
				$name .= $event['CALLBACK'];
			}
		}
		else
		{
			$name .= $event['TO_CLASS'] . '::' . $event['TO_METHOD'];
		}
		if (!empty($event['TO_MODULE_ID']))
		{
			$name .= ' (' . $event['TO_MODULE_ID'] . ')';
		}
		return $name;
	}

	private function getHandlerCacheId(string $moduleId, bool $hot): string
	{
		return self::CACHE_ID . ($hot ? '_HOT_' : '_COLD_') . $moduleId;
	}

	protected function loadHandlerSegment(string $moduleId, bool $hot): void
	{
		$cache = Application::getInstance()->getManagedCache();
		$cacheId = $this->getHandlerCacheId($moduleId, $hot);

		if ($cache->read(3600, $cacheId, self::CACHE_DIR))
		{
			$cached = $cache->get($cacheId);
			$dbHandlers = is_array($cached) ? $cached : [];
		}
		else
		{
			$storedModuleId = strtolower($moduleId);
			$shouldCacheSegment = !isset(self::$eventHandlersByModule[$storedModuleId]);
			$dbHandlers = [];
			foreach ($this->queryEventHandlers($moduleId) as $handler)
			{
				$messageId = strtoupper($handler['MESSAGE_ID']);
				if (isset(self::HOT_EVENTS[$moduleId][$messageId]) !== $hot)
				{
					continue;
				}

				$dbHandlers[$messageId][] = $this->makeDatabaseHandler($handler);
			}

			if ($shouldCacheSegment)
			{
				$cache->set($cacheId, $dbHandlers);
			}
		}

		$this->mergeDatabaseHandlers($moduleId, $dbHandlers);
		$this->loadedHandlerSegments[$cacheId] = true;
	}

	protected function queryEventHandlers(string $moduleId): array
	{
		if (!isset(self::HOT_EVENTS[$moduleId]))
		{
			return $this->loadEventHandlersFromDatabase($moduleId);
		}

		$storedModuleId = strtolower($moduleId);
		if (!isset(self::$eventHandlersByModule[$storedModuleId]))
		{
			self::$eventHandlersByModule[$storedModuleId] = $this->loadEventHandlersFromDatabase($moduleId);
		}

		return self::$eventHandlersByModule[$storedModuleId];
	}

	protected function loadEventHandlersFromDatabase(string $moduleId): array
	{
		$storedModuleId = strtolower($moduleId);
		$connection = Application::getConnection();
		$sqlHelper = $connection->getSqlHelper();
		$where = "m2m.FROM_MODULE_ID = '" . $sqlHelper->forSql($storedModuleId) . "'";
		return $connection->query("
			SELECT FROM_MODULE_ID, MESSAGE_ID, SORT, TO_MODULE_ID, TO_PATH,
				TO_CLASS, TO_METHOD, TO_METHOD_ARG, VERSION
			FROM b_module_to_module m2m
				INNER JOIN b_module m ON (m2m.TO_MODULE_ID = m.ID)
			WHERE {$where}
			ORDER BY SORT
		")->fetchAll();
	}

	protected function makeDatabaseHandler(array $handler): array
	{
		$toMethodArg = $handler['TO_METHOD_ARG'] != ''
			? unserialize($handler['TO_METHOD_ARG'], ['allowed_classes' => false])
			: []
		;

		return [
			'SORT' => (int)$handler['SORT'],
			'TO_MODULE_ID' => $handler['TO_MODULE_ID'],
			'TO_PATH' => $handler['TO_PATH'],
			'TO_CLASS' => $handler['TO_CLASS'],
			'TO_METHOD' => $handler['TO_METHOD'],
			'TO_METHOD_ARG' => $toMethodArg,
			'VERSION' => $handler['VERSION'],
		];
	}

	private function mergeDatabaseHandlers(string $moduleId, array $dbHandlers): void
	{
		foreach ($dbHandlers as $eventType => $handlers)
		{
			$current = $this->handlers[$moduleId][$eventType] ?? [];
			if (empty($current))
			{
				$this->handlers[$moduleId][$eventType] = $handlers;
				continue;
			}

			$key = max(array_keys($current)) + 1;
			foreach ($handlers as $handler)
			{
				$current[$key++] = $handler;
			}

			uasort($current, static fn($a, $b) => $a['SORT'] <=> $b['SORT']);
			$this->handlers[$moduleId][$eventType] = $current;
		}
	}

	public function clearLoadedHandlers()
	{
		$this->clearHandlerCache();
		$this->loadedHandlerSegments = [];
		$this->clearDatabaseHandlers(array_keys($this->handlers));

	}

	public function clearHandlerCache(): void
	{
		Application::getInstance()->getManagedCache()->cleanDir(self::CACHE_DIR);
		self::$eventHandlersByModule = [];
	}

	protected function clearLoadedHandlersByModule(string $fromModuleId): void
	{
		$fromModuleId = strtoupper($fromModuleId);
		unset(self::$eventHandlersByModule[strtolower($fromModuleId)]);
		$managedCache = Application::getInstance()->getManagedCache();
		$cacheId = $this->getHandlerCacheId($fromModuleId, false);
		$managedCache->clean($cacheId, self::CACHE_DIR);
		if (isset(self::HOT_EVENTS[$fromModuleId]))
		{
			$hotCacheId = $this->getHandlerCacheId($fromModuleId, true);
			$managedCache->clean($hotCacheId, self::CACHE_DIR);
			unset($this->loadedHandlerSegments[$hotCacheId]);
		}

		unset($this->loadedHandlerSegments[$cacheId]);
		$this->clearDatabaseHandlers([$fromModuleId]);
	}

	private function clearDatabaseHandlers(array $modules): void
	{
		foreach ($modules as $module)
		{
			foreach ($this->handlers[$module] ?? [] as $type => $events)
			{
				foreach ($events as $i => $event)
				{
					// only for loaded from DB/cache
					if (!isset($event['CALLBACK']))
					{
						unset($this->handlers[$module][$type][$i]);
					}
				}
			}
		}
	}

	/**
	 * Fields derived from the database row are not stored in the cache and are added on the first delivery.
	 */
	protected function completeDatabaseHandlers(string $eventModuleId, string $eventType): void
	{
		foreach ($this->handlers[$eventModuleId][$eventType] as $key => $handler)
		{
			// only for loaded from DB/cache
			if (!isset($handler['FROM_DB']) && !isset($handler['CALLBACK']))
			{
				$handler['TO_NAME'] = $this->formatEventName($handler);
				$handler['FROM_DB'] = true;

				$this->handlers[$eventModuleId][$eventType][$key] = $handler;
			}
		}
	}

	public function findEventHandlers($eventModuleId, $eventType, ?array $filter = null)
	{
		$eventModuleId = strtoupper($eventModuleId);
		$eventType = strtoupper($eventType);

		$hot = isset(self::HOT_EVENTS[$eventModuleId][$eventType]);
		$cacheId = $this->getHandlerCacheId($eventModuleId, $hot);

		if (!isset($this->loadedHandlerSegments[$cacheId]))
		{
			$this->loadHandlerSegment($eventModuleId, $hot);
		}

		if (!isset($this->handlers[$eventModuleId]) || !isset($this->handlers[$eventModuleId][$eventType]))
		{
			return [];
		}

		if (!is_array($this->handlers[$eventModuleId][$eventType]))
		{
			return [];
		}

		$this->completeDatabaseHandlers($eventModuleId, $eventType);

		$handlers = $this->handlers[$eventModuleId][$eventType];

		if (is_array($filter) && !empty($filter))
		{
			$handlersTmp = $handlers;
			$handlers = [];
			foreach ($handlersTmp as $handler)
			{
				if (isset($handler['TO_MODULE_ID']) && in_array($handler['TO_MODULE_ID'], $filter))
				{
					$handlers[] = $handler;
				}
			}
		}

		return $handlers;
	}

	public function send(Event $event)
	{
		$handlers = $this->findEventHandlers($event->getModuleId(), $event->getEventType(), $event->getFilter());
		foreach ($handlers as $handler)
		{
			$this->sendToEventHandler($handler, $event);
		}
	}

	protected function sendToEventHandler(array $handler, Event $event)
	{
		try
		{
			$result = true;
			$includeResult = true;

			$event->addDebugInfo($handler);

			if (!empty($handler['TO_MODULE_ID']) && ($handler['TO_MODULE_ID'] != 'main'))
			{
				$result = Loader::includeModule($handler['TO_MODULE_ID']);
			}
			elseif (!empty($handler['TO_PATH']))
			{
				$path = ltrim($handler['TO_PATH'], '/');
				if (($path = Loader::getLocal($path)) !== false)
				{
					$includeResult = include_once($path);
				}
			}
			elseif (!empty($handler['FULL_PATH']) && IO\File::isFileExists($handler['FULL_PATH']))
			{
				$includeResult = include_once($handler['FULL_PATH']);
			}

			$event->addDebugInfo($result);

			if ($result)
			{
				if (!empty($handler['TO_METHOD_ARG']) && is_array($handler['TO_METHOD_ARG']))
				{
					$args = $handler['TO_METHOD_ARG'];
				}
				else
				{
					$args = [];
				}

				if ($handler['VERSION'] > 1)
				{
					$args[] = $event;
				}
				else
				{
					$args = array_merge($args, array_values($event->getParameters()));
				}

				$callback = null;
				if (isset($handler['CALLBACK']))
				{
					$callback = $handler['CALLBACK'];
				}
				elseif (!empty($handler['TO_CLASS']) && !empty($handler['TO_METHOD']) && class_exists($handler['TO_CLASS']))
				{
					$class = $handler['TO_CLASS'];
					$callback = [
						is_subclass_of($class, EventHandlerInterface::class)
							? ServiceLocator::getInstance()->make($class)
							: $class,
						$handler['TO_METHOD'],
					];
				}

				if ($callback != null)
				{
					$result = call_user_func_array($callback, $args);
				}
				else
				{
					$result = $includeResult;
				}

				if (($result != null) && !($result instanceof EventResult))
				{
					$result = new EventResult(EventResult::UNDEFINED, $result, $handler['TO_MODULE_ID'] ?? null);
				}

				$event->addDebugInfo($result);

				if ($result != null)
				{
					$event->addResult($result);
				}
			}
		}
		catch (\Exception $ex)
		{
			if ($event->isDebugOn())
			{
				$event->addException($ex);
			}
			else
			{
				throw $ex;
			}
		}
	}
}
