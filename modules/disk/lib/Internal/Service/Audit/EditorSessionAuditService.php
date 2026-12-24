<?php

declare(strict_types=1);

namespace Bitrix\Disk\Internal\Service\Audit;

use Bitrix\Disk\File;
use Bitrix\Disk\Internal\Enum\Audit\AuditEventCode;
use Bitrix\Disk\Public\Event\Audit\AuditObjectEvent;
use Bitrix\Main\Application;
use Bitrix\Main\Data\Cache;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\Result;
use Bitrix\Main\Type\DateTime;
use Closure;

final class EditorSessionAuditService
{
	private const CACHE_DIR = '/disk/audit/editor-session';
	private const CACHE_TTL = 3600;

	public function __construct(
		private readonly ?AuditAvailabilityService $availability = null,
		private readonly ?AuditCaptureService $captureService = null,
		private readonly ?Cache $cache = null,
	)
	{
	}

	public static function schedule(
		?AuditTransaction $transaction,
		File $file,
		int $oldSize,
		mixed $sessionAudit,
	): void
	{
		if ($transaction === null || !is_array($sessionAudit))
		{
			return;
		}

		AuditCaptureService::runFailOpen(static function () use (
			$transaction, $file, $oldSize, $sessionAudit,
		): Result {
			if ($file->isFirstVersion())
			{
				return new Result();
			}
			$fileId = (int)$file->getId();
			$newSize = (int)$file->getSize();
			$savedAt = new DateTime();
			$job = static function () use (
				$file, $fileId, $oldSize, $newSize, $savedAt, $sessionAudit,
			): void {
				(new self())->capture($file, $fileId, $oldSize, $newSize, $savedAt, $sessionAudit);
			};
			$transaction->tryAddAfterConfirmedCommit(static function () use ($job): void {
				AuditCaptureService::runFailOpen(static function () use ($job): Result {
					Application::getInstance()->addBackgroundJob($job);

					return new Result();
				});
			});

			return new Result();
		});
	}

	/**
	 * @param array{editor: string, session: string, authorId: int|Closure(): ?int} $sessionAudit
	 */
	public function capture(
		File $file,
		int $fileId,
		int $oldSize,
		int $newSize,
		DateTime $savedAt,
		array $sessionAudit,
	): void
	{
		AuditCaptureService::runFailOpen(function () use (
			$file, $fileId, $oldSize, $newSize, $savedAt, $sessionAudit,
		): Result {
			$locator = ServiceLocator::getInstance();
			$availability = $this->availability ?? $locator->get(AuditAvailabilityService::class);
			if (!$availability->canCollect())
			{
				return new Result();
			}

			$editor = $sessionAudit['editor'] ?? null;
			$session = $sessionAudit['session'] ?? null;
			$authorId = $sessionAudit['authorId'] ?? null;
			if (!is_string($editor) || $editor === '' || !is_string($session) || $session === '')
			{
				return new Result();
			}
			if ($authorId instanceof Closure)
			{
				$authorId = $authorId();
			}
			if (!is_int($authorId) || $authorId <= 0)
			{
				return new Result();
			}

			$operationId = 'editor-session:' . hash('sha256', json_encode(
				[$editor, $session, $authorId],
				JSON_THROW_ON_ERROR,
			));
			$eventCode = AuditEventCode::ObjectContentChanged;
			$targetType = AuditEventCodeRegistry::TARGET_FILE;
			$source = AuditObjectEventProducer::SOURCE;
			$key = (new AuditIdempotencyKeyBuilder())->build(
				source: $source,
				operationId: $operationId,
				eventCode: $eventCode->value,
				targetType: $targetType,
				targetId: (string)$fileId,
			);

			$alreadyQueued = false;
			AuditCaptureService::runFailOpen(function () use ($key, &$alreadyQueued): Result {
				$cache = $this->cache ?? Cache::createInstance();
				$alreadyQueued = $cache->initCache(self::CACHE_TTL, $key, self::CACHE_DIR);

				return new Result();
			});
			if ($alreadyQueued)
			{
				return new Result();
			}

			$event = new AuditObjectEvent(
				eventCode: $eventCode,
				operationId: $operationId,
				source: $source,
				actionContext: (new AuditActionContextResolver())->resolve($authorId),
				targetType: $targetType,
				targetId: (string)$fileId,
				targetObject: $file,
				details: ['oldSize' => $oldSize, 'newSize' => $newSize],
				occurredAt: $savedAt,
			);
			$message = (new AuditEventFactory())->create($event);
			$capture = $this->captureService ?? $locator->get(AuditCaptureService::class);
			$result = $capture->validateAndEnqueue($message, AuditEventCodeRegistry::getAllowedDetailKeys($eventCode));
			if ($result->isSuccess())
			{
				$this->markQueued($key);
			}

			return $result;
		});
	}

	private function markQueued(string $key): void
	{
		AuditCaptureService::runFailOpen(function () use ($key): Result {
			$cache = $this->cache ?? Cache::createInstance();
			$cache->noOutput();
			if ($cache->startDataCache(self::CACHE_TTL, $key, self::CACHE_DIR))
			{
				$cache->endDataCache(true);
			}

			return new Result();
		});
	}
}
