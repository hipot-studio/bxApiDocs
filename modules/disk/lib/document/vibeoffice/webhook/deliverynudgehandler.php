<?php

declare(strict_types=1);

namespace Bitrix\Disk\Document\Vibeoffice\Webhook;

use Bitrix\Disk\Document\Models\DocumentSession;
use Bitrix\Disk\Document\Vibeoffice\Clients\DeliveryNudgeClientInterface;
use Bitrix\Disk\Document\Vibeoffice\Clients\ProtocolClientFactory;
use Bitrix\Disk\Document\Vibeoffice\DocumentStateRepository;
use Bitrix\Disk\Document\Vibeoffice\HostDocumentKey;
use Bitrix\Disk\Document\Vibeoffice\LegacyMissingDocumentProof;
use Bitrix\Disk\Document\Vibeoffice\Models\DocumentStateTable;
use Bitrix\Disk\Document\Vibeoffice\SharedEditingSchema;
use Bitrix\Disk\File;
use Bitrix\Disk\Internals\ObjectTable;
use Bitrix\Main\Application;
use Bitrix\Main\Data\Storage\PersistentStorageInterface;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\Event;
use Bitrix\Main\ORM\Query\Query;
use Bitrix\Main\Type\Callback;

final class DeliveryNudgeHandler
{
	private const BATCH_SIZE = 200;
	// Even 1000 64-bit IDs and event names fit the 64 KiB storage value on MySQL.
	private const STORED_PORTION = 1000;
	private const PENDING_TTL = 86400;
	private const STORAGE_PREFIX = 'disk.vo.nudge.';
	private const SEND_SECONDS = 5;
	/** @var array<int, string> Most recent operation on each file in this request. */
	private static array $pendingEvents = [];

	// Legacy subscriptions may still pass an Event until the updater removes them.
	// The file operations now schedule the signal directly.
	public static function onAfterRestoreObject(File|Event $file): void
	{
		if ($file instanceof File && !$file->isLink())
		{
			self::schedule((int)$file->getId(), DeliveryNudgeClientInterface::FILE_RESTORED);
		}
	}

	public static function onAfterDeleteFile(int|Event $objectId): void
	{
		if (is_int($objectId))
		{
			// A link is identified by its own ID, independent of its original.
			self::schedule($objectId, DeliveryNudgeClientInterface::FILE_DELETED);
		}
	}

	private static function schedule(int $objectId, string $event): void
	{
		if ($objectId <= 0)
		{
			return;
		}

		$alreadyQueued = self::$pendingEvents !== [];
		self::$pendingEvents[$objectId] = $event;
		if ($alreadyQueued)
		{
			return;
		}

		Application::getInstance()->addBackgroundJob(static function (): void {
			$events = self::$pendingEvents;
			self::$pendingEvents = [];
			self::withNamespaces(static fn(array $namespaces) => self::dispatch($events, $namespaces));
		});
	}

	private static function dispatch(array $events, array $namespaces): void
	{
		$deadline = hrtime(true) / 1e9 + self::SEND_SECONDS;
		$keys = self::confirmedKeys($events, $namespaces, 0);
		$after = self::sendKeys($keys, $deadline, 0);
		if ($after === null)
		{
			return;
		}
		$remaining = [];
		foreach ($keys as $id => [, $event, $objectId])
		{
			if ($id > $after)
			{
				$remaining[$objectId] = $event;
			}
		}

		self::schedulePending($remaining, $after);
	}

	private static function schedulePending(array $remaining, int $after): void
	{
		// Store only confirmed files. One agent follows the cursor irrespective of the size of the operation.
		$operation = bin2hex(random_bytes(16));
		$storage = ServiceLocator::getInstance()->get(PersistentStorageInterface::class);
		$parts = array_chunk($remaining, self::STORED_PORTION, true);
		$connection = Application::getConnection();
		$connection->startTransaction();
		try
		{
			foreach ($parts as $part => $items)
			{
				if (!$storage->set(self::STORAGE_PREFIX . $operation . '.' . $part, [
					'events' => $items, 'after' => $after, 'last' => $part === array_key_last($parts),
				], self::PENDING_TTL))
				{
					throw new \RuntimeException('Could not store pending Disk delivery signals.');
				}
			}
			if (!\CAgent::AddAgent(new Callback([self::class, 'resumePending'], [$operation, 0]), 'disk', 'N', 60))
			{
				throw new \RuntimeException('Could not schedule pending Disk delivery signals.');
			}
			$connection->commitTransaction();
		}
		catch (\Throwable $exception)
		{
			$connection->rollbackTransaction();
			throw $exception;
		}
	}

	private static function confirmedKeys(array $events, array $namespaces, int $after): array
	{
		$keys = [];
		foreach (array_chunk($events, self::BATCH_SIZE, true) as $batch)
		{
			$keys += self::findDeferredKeys($batch, $namespaces, $after);
		}
		ksort($keys, SORT_NUMERIC);

		return $keys;
	}

	public static function resumePending(string $operation, int $part): ?Callback
	{
		return self::withNamespaces(static function (array $namespaces) use ($operation, $part): ?Callback {
			$storage = ServiceLocator::getInstance()->get(PersistentStorageInterface::class);
			$key = self::STORAGE_PREFIX . $operation . '.' . $part;
			$data = $storage->get($key);
			if ($data === null)
			{
				return null;
			}
			if (isset($data['events']))
			{
				$after = $data['after'];
				$keys = self::confirmedKeys($data['events'], $namespaces, $after);
				// A worker revalidates one stored portion, then gets its own bounded HTTP budget.
				$next = self::sendKeys($keys, hrtime(true) / 1e9 + self::SEND_SECONDS, $after);
				if ($next !== null && $next > $after)
				{
					$data['after'] = $next;
				}
				else
				{
					// Keep a small completion marker in case the worker replays this part before advancing its callback.
					unset($data['events']);
				}
				if (!$storage->set($key, $data, self::PENDING_TTL) || isset($data['events']))
				{
					return new Callback([self::class, 'resumePending'], [$operation, $part]);
				}
			}

			return $data['last'] ? null : new Callback([self::class, 'resumePending'], [$operation, $part + 1]);
		});
	}

	/** Revalidate the file and delivery on each pass; the event may already have been superseded. */
	public static function resume(array $ids, string $event, int $after): ?Callback
	{
		return self::withNamespaces(static function (array $namespaces) use ($ids, $event, $after): ?Callback {
			$deadline = hrtime(true) / 1e9 + self::SEND_SECONDS;
			$keys = self::findDeferredKeys(array_fill_keys($ids, $event), $namespaces, $after);
			$remaining = self::sendKeys($keys, $deadline, $after);
			// If the whole budget went to reading this portion, leave it to the normal DS retry.
			if ($remaining === null || $remaining === $after)
			{
				return null;
			}
			return new Callback([self::class, 'resume'], [$ids, $event, $remaining]);
		});
	}

	private static function withNamespaces(callable $operation): ?Callback
	{
		if (DocumentStateRepository::hasOpenTransaction() || DocumentStateRepository::holdsAnyLock())
		{
			return null;
		}

		$pool = Application::getInstance()->getConnectionPool();
		$pool->useMasterOnly(true);
		try
		{
			$namespaces = (new DocumentStateRepository())->currentNamespaceValues();
			return $namespaces === null ? null : $operation($namespaces);
		}
		catch (\Throwable)
		{
			// The normal delivery schedule remains in effect.
			return null;
		}
		finally
		{
			$pool->useMasterOnly(false);
		}
	}

	/** Last attempted state, or null when the batch is complete. */
	private static function sendKeys(array $keys, float $deadline, int $after): ?int
	{
		$client = null;
		foreach ($keys as $id => [$key, $event])
		{
			if ($deadline - hrtime(true) / 1e9 < 1)
			{
				return $after;
			}
			$client ??= ProtocolClientFactory::create();
			if (!$client instanceof DeliveryNudgeClientInterface)
			{
				return null;
			}
			$client->nudgeDeliveries($key, $event, $deadline);
			$after = $id;
		}
		return null;
	}

	/** @return array<int, array{string, string, int}> Document key, event and object ID, ordered by state ID. */
	private static function findDeferredKeys(array $batch, array $namespaces, int $after): array
	{
		$states = DocumentStateTable::query()
			->setSelect(array_values(array_intersect(SharedEditingSchema::documentFields(), [
				'ID', 'HOST_DOC_KEY', 'KEY_MODE', 'NAMESPACE', 'OBJECT_ID', 'VERSION_ID',
				'SESSION_TYPE', 'EXTERNAL_LINK_ID', 'CONTENT_GENERATION', 'EDIT_SCOPE_VERSION',
			])))
			->whereIn('OBJECT_ID', array_keys($batch))
			->where('ID', '>', $after)
			->where('VERSION_ID', 0)
			->where('SESSION_TYPE', DocumentSession::TYPE_EDIT)
			->whereIn('KEY_MODE', [HostDocumentKey::MODE_STABLE, HostDocumentKey::MODE_LEGACY])
			->whereIn('NAMESPACE', $namespaces)
			->exec();

		$objectsByKey = $idsByKey = [];
		while ($state = $states->fetch())
		{
			$key = $state['HOST_DOC_KEY'];
			if ($key === '' || !in_array($state['NAMESPACE'], $namespaces, true))
			{
				continue;
			}
			if (!HostDocumentKey::matchesStableEditScope($state, $key)
				&& !HostDocumentKey::matchesSharedEditScope($state, $key)
				&& !LegacyMissingDocumentProof::isCandidate($state, $key))
			{
				continue;
			}
			$objectsByKey[$key] = (int)$state['OBJECT_ID'];
			$idsByKey[$key] = (int)$state['ID'];
		}
		if (!$objectsByKey)
		{
			return [];
		}
		$existing = array_column(ObjectTable::query()->setSelect(['ID', 'DELETED_TYPE'])
			->whereIn('ID', array_unique($objectsByKey))->fetchAll(), 'DELETED_TYPE', 'ID');
		$keys = [];
		foreach ($objectsByKey as $key => $objectId)
		{
			$event = $batch[$objectId];
			if ($event === DeliveryNudgeClientInterface::FILE_DELETED
				? !isset($existing[$objectId])
				: isset($existing[$objectId]) && (int)$existing[$objectId] === ObjectTable::DELETED_TYPE_NONE)
			{
				$keys[$event][] = (string)$key;
			}
		}
		$eventsById = [];
		foreach ($keys as $event => $group)
		{
			$eligible = Query::filter()->logic('or')->where('REASON', DeliveryTable::REASON_FILE_IN_TRASH);
			if ($event === DeliveryNudgeClientInterface::FILE_RESTORED)
			{
				// A staged final save can wait for restoration without a protected trash deferral.
				$eligible->where(Query::filter()
					->where('SOURCE', 'save')
					->where('STAGED_FILE_ID', '>', 0)
					->where(Query::filter()->logic('or')->whereNull('REASON')->where('REASON', '')));
			}
			$deliveries = DeliveryTable::query()
				->setSelect(['HOST_DOC_KEY', 'NAMESPACE'])
				->setGroup(['HOST_DOC_KEY', 'NAMESPACE'])
				->whereIn('HOST_DOC_KEY', $group)
				->where('EVENT', WebhookProcessor::EVENT_SAVED)
				->where('STATUS', DeliveryTable::STATUS_STAGED)
				->where($eligible)
				->whereIn('NAMESPACE', $namespaces)
				->exec();
			while ($delivery = $deliveries->fetch())
			{
				if (in_array($delivery['HOST_DOC_KEY'], $group, true) && in_array($delivery['NAMESPACE'], $namespaces, true))
				{
					$key = $delivery['HOST_DOC_KEY'];
					$eventsById[$idsByKey[$key]] = [$key, $event, $objectsByKey[$key]];
				}
			}
		}
		ksort($eventsById, SORT_NUMERIC);
		return $eventsById;
	}
}
