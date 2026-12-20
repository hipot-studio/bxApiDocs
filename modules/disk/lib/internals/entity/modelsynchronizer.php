<?php

namespace Bitrix\Disk\Internals\Entity;

use Bitrix\Disk\BaseObject;
use Bitrix\Disk\Driver;
use Bitrix\Disk\File;
use Bitrix\Disk\FileLink;
use Bitrix\Disk\Folder;
use Bitrix\Disk\FolderLink;
use Bitrix\Main\EventManager;
use Bitrix\Main;

final class ModelSynchronizer
{
	private static $instance;
	/** @var EventManager */
	private $eventManager;
	/**
	 * One event handler serves every link of a real object: registering a handler costs more the more handlers
	 * the event already has, and a handler per link would also keep the link alive.
	 *
	 * @var array<string, \WeakMap<FileLink|FolderLink, true>>
	 */
	private array $linksByEvent = [];
	/** @var array<string, int> */
	private array $handlerByEvent = [];

	private function __construct()
	{
		$this->eventManager = EventManager::getInstance();
	}

	private function __clone()
	{
	}

	/**
	 * Returns singleton.
	 *
	 * @return static
	 */
	public static function getInstance()
	{
		if (!isset(self::$instance))
		{
			self::$instance = new static();
		}

		return self::$instance;
	}

	private function generateEventName(BaseObject $link)
	{
		if($link instanceof File)
		{
			$realClass = File::className();
		}
		else
		{
			$realClass = Folder::className();
		}

		return $realClass . '|' . $link->getRealObjectId();
	}

	/**
	 * Subscribes link on its real object to synchronize attributes.
	 *
	 * @param BaseObject $link File or folder link.
	 * @return bool
	 */
	public function subscribeOnRealObject(BaseObject $link)
	{
		if (!$link instanceof FolderLink && !$link instanceof FileLink)
		{
			return false;
		}

		/** @var FileLink|FolderLink $link */

		$eventName = $this->generateEventName($link);
		if (isset($this->linksByEvent[$eventName][$link]))
		{
			return true;
		}

		if (!isset($this->linksByEvent[$eventName]))
		{
			$this->linksByEvent[$eventName] = new \WeakMap();
			$this->handlerByEvent[$eventName] = $this->eventManager->addEventHandler(
				Driver::INTERNAL_MODULE_ID,
				$eventName,
				function(Main\Event $event) use ($eventName)
				{
					$this->synchronizeLinks($eventName, $event->getParameter('attributes'));
				}
			);
		}

		$this->linksByEvent[$eventName][$link] = true;

		return true;
	}

	private function synchronizeLinks(string $eventName, array $attributes): void
	{
		$links = [];
		foreach ($this->linksByEvent[$eventName] ?? [] as $link => $subscribed)
		{
			$links[] = $link;
		}

		foreach ($links as $link)
		{
			$link->onModelSynchronize($attributes);
		}
	}

	/**
	 * Unsubscribes link.
	 *
	 * @param BaseObject $link File or folder link.
	 * @return void
	 */
	public function unsubscribe(BaseObject $link)
	{
		$eventName = $this->generateEventName($link);
		if (!isset($this->linksByEvent[$eventName][$link]))
		{
			return;
		}

		unset($this->linksByEvent[$eventName][$link]);

		if (count($this->linksByEvent[$eventName]) === 0)
		{
			$this->eventManager->removeEventHandler(
				Driver::INTERNAL_MODULE_ID,
				$eventName,
				$this->handlerByEvent[$eventName]
			);
			unset($this->linksByEvent[$eventName], $this->handlerByEvent[$eventName]);
		}
	}

	/**
	 * Triggers event to send data to subscribers.
	 *
	 * @param BaseObject $baseObject File or Folder.
	 * @param array $attributes Attributes.
	 * @return void
	 */
	public function trigger(BaseObject $baseObject, array $attributes)
	{
		$event = new Main\Event(
			Driver::INTERNAL_MODULE_ID,
			$this->generateEventName($baseObject),
			array(
				'id' => $baseObject->getId(),
				'attributes' => $attributes,
			)
		);

		$event->send($this);
	}

	/**
	 * Returns the fully qualified name of this class.
	 * @return string
	 */
	public static function className()
	{
		return get_called_class();
	}
}