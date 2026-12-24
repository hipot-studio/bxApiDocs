<?php

declare(strict_types=1);

namespace Bitrix\Disk\Document\Vibeoffice\Webhook;

use Bitrix\Disk\Internals\DataManager;
use Bitrix\Disk\Document\Vibeoffice\MaintenanceAgent;
use Bitrix\Disk\Document\Vibeoffice\DocumentStateRepository;
use Bitrix\Disk\Document\Vibeoffice\HostDocumentKey;
use Bitrix\Disk\Document\Vibeoffice\Models\DocumentStateTable;
use Bitrix\Disk\Document\Vibeoffice\SharedEditingSchema;
use Bitrix\Disk\Internals\ObjectTable;
use Bitrix\Main\Application;
use Bitrix\Main\Error;
use Bitrix\Main\EventLog\Internal\EventLogTable;
use Bitrix\Main\ORM\Fields\DatetimeField;
use Bitrix\Main\ORM\Fields\IntegerField;
use Bitrix\Main\ORM\Fields\StringField;
use Bitrix\Main\ORM\Fields\TextField;
use Bitrix\Main\ORM\Fields\Relations\Reference;
use Bitrix\Main\ORM\Query\Query;
use Bitrix\Main\Result;
use Bitrix\Main\Type\DateTime;

/**
 * Idempotency ledger of processed vibeoffice webhook deliveries (P5.T1, SQL-DELIVERY).
 *
 * Retries resume pending/staged/applied work; DONE may still need after-commit cleanup.
 * Background maintenance preserves delivery rows required for replay.
 *
 * DO NOT WRITE ANYTHING BELOW THIS
 *
 * <<< ORMENTITYANNOTATION
 * @method static EO_Delivery_Query query()
 * @method static EO_Delivery_Result getByPrimary($primary, array $parameters = [])
 * @method static EO_Delivery_Result getById($id)
 * @method static EO_Delivery_Result getList(array $parameters = [])
 * @method static EO_Delivery_Entity getEntity()
 * @method static \Bitrix\Disk\Document\Vibeoffice\Webhook\EO_Delivery createObject($setDefaultValues = true)
 * @method static \Bitrix\Disk\Document\Vibeoffice\Webhook\EO_Delivery_Collection createCollection()
 * @method static \Bitrix\Disk\Document\Vibeoffice\Webhook\EO_Delivery wakeUpObject($row)
 * @method static \Bitrix\Disk\Document\Vibeoffice\Webhook\EO_Delivery_Collection wakeUpCollection($rows)
 */
final class DeliveryTable extends DataManager
{
	public const STATUS_PENDING = 'pending';
	public const STATUS_STAGED = 'staged';
	public const STATUS_APPLIED = 'applied';
	public const STATUS_DONE = 'done';
	public const OUTCOME_APPLIED = 'applied';
	public const OUTCOME_REFUSED = 'refused';
	public const OUTCOME_IGNORED = 'ignored';
	public const REASON_SAVE_RECOVERY = 'save_recovery';
	public const REASON_CONFIRMED_OLDER_REVISION = 'confirmed_older_revision';
	public const REASON_PLATFORM_LOST = 'platform_lost';
	public const PERMIT_KIND_REDELIVERY = 'redelivery';
	public const REASON_FILE_IN_TRASH = 'file_in_trash';
	public const REASON_DEFERRED_OWNER_MISSING = 'owner_missing';
	public const DEFERRED_TRASH_SAVE_REASONS = [self::REASON_FILE_IN_TRASH, self::REASON_DEFERRED_OWNER_MISSING];
	public const REASON_SUPERSEDED_FORGOTTEN = 'superseded_forgotten';
	public const REASON_FORGOTTEN_COPY = 'forgotten_copy';
	public const REASON_STALE_SESSION_COPY = 'stale_session_copy';
	public const REASON_FORGOTTEN_REPLAY = 'forgotten_replay';
	public const REASON_FORGOTTEN_REPLAY_RESULT_DELETED = 'forgotten_replay_result_deleted';
	public const REASON_NOTIFICATION_RESULT_DELETED = 'notification_result_deleted';
	/** Registered sources whose superseded open delivery can be settled without replaying it. */
	public const SUPERSEDABLE_SOURCES = ['save', 'forcesave'];
	private const SAFE_REFUSAL_REASONS = [
		'validation', 'ssrf_blocked', 'vibeoffice_file_too_large', 'vibeoffice_lock_order',
		'vibeoffice_registry_failed', 'session_missing', 'file_missing', 'file_too_large',
		'format_restricted', 'stale_snapshot', 'foreign_scope',
	];
	private const RESOLUTION_AUDIT_TYPE = 'DISK_VO_SAVED_RESOLUTION';

	public static function getTableName()
	{
		return 'b_disk_vibeoffice_delivery';
	}

	public static function getMap()
	{
		$fields = [
			(new IntegerField('ID'))
				->configureSize(8)
				->configurePrimary()
				->configureAutocomplete()
			,
			(new IntegerField('DELIVERY_ID'))
				->configureSize(8)
				->configureRequired()
			,
			(new StringField('EXTERNAL_HASH'))
				->configureSize(128)
			,
			(new StringField('HOST_DOC_KEY'))->configureNullable()->configureSize(128),
			(new StringField('NAMESPACE'))->configureSize(64)->configureDefaultValue(''),
			(new StringField('STATUS'))->configureSize(24)->configureDefaultValue(self::STATUS_DONE),
			(new StringField('OUTCOME'))->configureSize(16)->configureNullable(),
			(new StringField('REASON'))->configureSize(64)->configureNullable(),
			// The saved source the delivery was registered with; NULL for rows registered before it was kept.
			(new StringField('SOURCE'))->configureSize(16)->configureNullable(),
			(new IntegerField('SNAPSHOT_SEQ'))->configureSize(8)->configureNullable(),
			(new IntegerField('RESULT_OBJECT_ID'))->configureNullable(),
			(new IntegerField('RESULT_VERSION_ID'))->configureNullable(),
			(new IntegerField('RESULT_CONTENT_VERSION'))->configureNullable(),
			(new IntegerField('STAGED_FILE_ID'))->configureNullable(),
			(new TextField('CLEANUP_FILE_IDS'))->configureNullable(),
			(new IntegerField('NOTIFIED'))->configureDefaultValue(0),
			(new StringField('EVENT'))
				->configureRequired()
				->configureSize(64)
			,
			(new DatetimeField('PROCESSED_TIME'))
				->configureRequired()
				->configureDefaultValue(static function() {
					return new DateTime();
				})
			,
		];
		if (SharedEditingSchema::hasSaveRecoveryPermit())
		{
			$fields[] = (new TextField('SAVE_RECOVERY_PERMIT'))->configureNullable();
		}

		return $fields;
	}

	/** The source value stored at registration: lowercased like the event policy does, cut to the column size. */
	public static function registeredSource(string $source): string
	{
		return mb_substr(strtolower($source), 0, 16);
	}

	public static function isRedeliveryId(mixed $id): bool
	{
		return is_string($id) && preg_match('/^[a-f0-9]{8}-(?:[a-f0-9]{4}-){3}[a-f0-9]{12}$/D', $id) === 1;
	}

	public static function readRedeliveryId(array $delivery): ?string
	{
		$record = json_decode($delivery['SAVE_RECOVERY_PERMIT'] ?? '', true);
		return is_array($record) && count($record) === 2 && ($record['kind'] ?? null) === self::PERMIT_KIND_REDELIVERY
			&& self::isRedeliveryId($record['id'] ?? null) ? $record['id'] : null;
	}

	public static function queryRetainingSessions(DateTime $notificationThreshold): Query
	{
		$deferred = Query::filter()
			->where('STATUS', self::STATUS_STAGED)
			->whereIn('REASON', self::DEFERRED_TRASH_SAVE_REASONS)
			->whereColumn('SNAPSHOT_SEQ', '>=', 'DOCUMENT_STATE.LAST_SNAPSHOT_SEQ');
		$awaitingNotification = Query::filter()
			->where('OUTCOME', self::OUTCOME_APPLIED)
			->where('NOTIFIED', 0)
			->where(Query::filter()->logic('or')
				->where('STATUS', self::STATUS_APPLIED)
				->where(Query::filter()
					->where('STATUS', self::STATUS_DONE)
					->where('PROCESSED_TIME', '>=', $notificationThreshold)
					->where(Query::filter()->logic('or')
						->whereNull('REASON')
						->whereIn('REASON', [
							'', self::REASON_FORGOTTEN_COPY, self::REASON_FORGOTTEN_REPLAY, self::REASON_STALE_SESSION_COPY,
						]))
				)
			);

		return self::query()
			->registerRuntimeField(new Reference(
				'DOCUMENT_STATE',
				DocumentStateTable::class,
				Query::filter()->whereColumn('this.HOST_DOC_KEY', 'ref.HOST_DOC_KEY'),
				['join_type' => 'LEFT'],
			))
			->where('EVENT', WebhookProcessor::EVENT_SAVED)
			->where(Query::filter()->logic('or')->where($deferred)->where($awaitingNotification));
	}

	public static function queryDeferredTrashSaves(string $hostDocKey): Query
	{
		return self::query()
			->where('HOST_DOC_KEY', $hostDocKey)
			->where('EVENT', WebhookProcessor::EVENT_SAVED)
			->where('STATUS', self::STATUS_STAGED)
			->whereIn('REASON', self::DEFERRED_TRASH_SAVE_REASONS);
	}

	public static function isSavedNotificationSkipped(array $delivery): bool
	{
		return $delivery['EVENT'] === WebhookProcessor::EVENT_SAVED
			&& $delivery['STATUS'] === self::STATUS_DONE
			&& $delivery['OUTCOME'] === self::OUTCOME_APPLIED
			&& (int)$delivery['NOTIFIED'] === 0
			&& in_array($delivery['REASON'], [
				self::REASON_NOTIFICATION_RESULT_DELETED, self::REASON_FORGOTTEN_REPLAY_RESULT_DELETED,
			], true);
	}

	public static function queryCanonicalSaves(): Query
	{
		return self::query()
			->where('EVENT', WebhookProcessor::EVENT_SAVED)
			->where(Query::filter()->logic('or')
				->whereNull('REASON')
				->whereNotIn('REASON', [
					self::REASON_SUPERSEDED_FORGOTTEN,
					self::REASON_FORGOTTEN_COPY,
					self::REASON_FORGOTTEN_REPLAY,
					self::REASON_FORGOTTEN_REPLAY_RESULT_DELETED,
				])
			);
	}

	public static function findLatestSafeRefusalReason(string $hostDocKey): ?string
	{
		$row = self::queryCanonicalSaves()
			->setSelect(['STATUS', 'OUTCOME', 'REASON'])
			->where('HOST_DOC_KEY', $hostDocKey)
			->setOrder(['SNAPSHOT_SEQ' => 'DESC', 'DELIVERY_ID' => 'DESC'])
			->setLimit(1)
			->fetch();
		if (!$row || $row['STATUS'] !== self::STATUS_DONE
			|| !in_array($row['OUTCOME'], [self::OUTCOME_REFUSED, self::OUTCOME_IGNORED], true))
		{
			return null;
		}

		return self::safeRefusalReason($row['REASON']);
	}

	public static function safeRefusalReason(?string $reason): ?string
	{
		return in_array($reason, self::SAFE_REFUSAL_REASONS, true) ? $reason : null;
	}

	/** The operator supplies the latest open DS obligation after checking it there. */
	public static function resolveUnappliedOutcome(
		string $hostDocKey,
		int $deliveryId,
		int $snapshotSeq,
		int $operatorId,
	): Result
	{
		global $USER;
		if ($hostDocKey === '' || $deliveryId <= 0 || $snapshotSeq <= 0 || $operatorId <= 0
			|| !is_object($USER) || !$USER->IsAdmin() || (int)$USER->GetID() !== $operatorId)
		{
			return (new Result())->addError(new Error('Saved outcome resolution is not authorized.', 'access_denied'));
		}
		$connection = Application::getConnection();
		$state = (new DocumentStateRepository())->getByKey($hostDocKey);
		if (!$state && HostDocumentKey::isStable($hostDocKey))
		{
			return (new Result())->addError(new Error('The shared registry is unavailable.', 'vibeoffice_registry_busy'));
		}
		$shared = (int)($state['EDIT_SCOPE_VERSION'] ?? 0) === 1;
		if ($shared && (DocumentStateRepository::hasOpenTransaction() || DocumentStateRepository::holdsAnyLock()))
		{
			return (new Result())->addError(new Error('Saved registration requires its own transaction.', 'vibeoffice_registry_busy'));
		}
		$lockName = DocumentStateRepository::getDocumentLockName($hostDocKey);
		if (!$connection->lock($lockName, 5))
		{
			return (new Result())->addError(new Error('Could not lock the saved document.', 'vibeoffice_lock_timeout'));
		}
		try
		{
			$connection->startTransaction();
			try
			{
				if ($shared)
				{
					$objectId = (int)$state['OBJECT_ID'];
					if ($objectId > 0)
					{
						DocumentStateRepository::fetchForUpdate(ObjectTable::query()->setSelect(['ID'])->where('ID', $objectId));
					}
					$fresh = DocumentStateRepository::fetchForUpdate(DocumentStateTable::query()
						->setSelect(SharedEditingSchema::documentFields())->where('HOST_DOC_KEY', $hostDocKey));
					if (!$fresh || (int)$fresh['OBJECT_ID'] !== $objectId
						|| !HostDocumentKey::matchesSharedEditScope($fresh, $hostDocKey)
						|| !in_array((int)$fresh['EDIT_FENCE_STATE'], [0, 1], true))
					{
						$connection->rollbackTransaction();
						return (new Result())->addError(new Error('The shared registry is unavailable.', 'vibeoffice_registry_busy'));
					}
				}
				$latest = DocumentStateRepository::fetchForUpdate(self::queryCanonicalSaves()->setSelect(['*'])
					->where('HOST_DOC_KEY', $hostDocKey)
					->setOrder(['SNAPSHOT_SEQ' => 'DESC', 'DELIVERY_ID' => 'DESC'])
					->setLimit(1));
				if (!$latest || (int)$latest['DELIVERY_ID'] !== $deliveryId
					|| (int)$latest['SNAPSHOT_SEQ'] !== $snapshotSeq
					|| $latest['STATUS'] !== self::STATUS_DONE
					|| !in_array($latest['OUTCOME'], [self::OUTCOME_REFUSED, self::OUTCOME_IGNORED], true))
				{
					$connection->commitTransaction();

					return (new Result())->addError(new Error('Delivery is not the latest unresolved saved outcome.', 'resolution_not_allowed'));
				}
				$updated = self::update((int)$latest['ID'], [
					'STATUS' => (int)$latest['STAGED_FILE_ID'] > 0 ? self::STATUS_STAGED : self::STATUS_PENDING,
					'OUTCOME' => null,
					'REASON' => null,
					'RESULT_OBJECT_ID' => null,
					'RESULT_VERSION_ID' => null,
					'RESULT_CONTENT_VERSION' => null,
					'NOTIFIED' => 0,
				]);
				if (!$updated->isSuccess())
				{
					$connection->rollbackTransaction();

					return (new Result())->addErrors($updated->getErrors());
				}
				$audit = EventLogTable::add([
					'TIMESTAMP_X' => new DateTime(),
					'SEVERITY' => 'INFO',
					'AUDIT_TYPE_ID' => self::RESOLUTION_AUDIT_TYPE,
					'MODULE_ID' => 'disk',
					'ITEM_ID' => (string)$deliveryId,
					'USER_ID' => $operatorId,
					'DESCRIPTION' => json_encode([
						'hostDocKey' => $hostDocKey,
						'snapshotSeq' => $snapshotSeq,
						'oldOutcome' => $latest['OUTCOME'],
						'oldReason' => $latest['REASON'],
					], JSON_THROW_ON_ERROR),
				]);
				if (!$audit->isSuccess())
				{
					$connection->rollbackTransaction();

					return (new Result())->addErrors($audit->getErrors());
				}
				$connection->commitTransaction();

				return (new Result())->setData(['auditId' => (int)$audit->getId()]);
			}
			catch (\Throwable)
			{
				$connection->rollbackTransaction();

				return (new Result())->addError(new Error('Could not resolve saved outcome.', 'resolution_failed'));
			}
		}
		finally
		{
			$connection->unlock($lockName);
		}
	}

	public static function deleteOldDeliveriesAgent(): string
	{
		$started = hrtime(true) / 1e9;
		try
		{
			self::logMaintenancePass((new MaintenanceAgent(absoluteDeadline: $started + 50))->run());
		}
		catch (\Throwable)
		{
			MaintenanceAgent::logger()?->error('vibeoffice maintenance', [
				'operation' => 'run', 'result' => 'error', 'code' => 'maintenance_exception',
			]);
		}
		finally
		{
			$GLOBALS['pPERIOD'] = max(1, 55 - (int)ceil(hrtime(true) / 1e9 - $started));
		}

		return self::class . '::deleteOldDeliveriesAgent();';
	}

	public static function deleteOldDeliveries(?DateTime $now = null): void
	{
		self::logMaintenancePass((new MaintenanceAgent())->run($now));
	}

	/**
	 * Neither entry point returns the report, so the log of the agent is the only trace of a pass.
	 * An incomplete pass is worth an operator's attention and goes one level above a plain one.
	 */
	private static function logMaintenancePass(Result $result): void
	{
		$report = $result->getData();
		$complete = (bool)($report['complete'] ?? false);
		$message =
			'Vibeoffice maintenance pass code={code} in mode {mode} took {elapsed} s: complete={complete}, busy={busy},'
			. ' deleted {deleted}, skipped {skipped}, categories {categories}.'
		;
		$context = [
			'code' => $complete ? 'pass_complete' : 'pass_incomplete',
			'mode' => in_array($report['mode'] ?? null, [MaintenanceAgent::MODE_OFF, MaintenanceAgent::MODE_APPLY], true)
				? $report['mode']
				: 'unknown',
			'elapsed' => is_float($report['elapsedSeconds'] ?? null) || is_int($report['elapsedSeconds'] ?? null)
				? (string)max(0, $report['elapsedSeconds'])
				: '0',
			'complete' => self::formatFlag($complete),
			'busy' => self::formatFlag((bool)($report['busy'] ?? false)),
			'deleted' => self::formatCounters((array)($report['deleted'] ?? []), [
				'pending', 'terminated', 'deliveries', 'files', 'detached',
			]),
			'skipped' => self::formatCounters((array)($report['skipped'] ?? []), [
				'busyDocuments', 'referenced', 'openTransaction', 'missingDocumentKey',
				'invalidStagedFile', 'refusedDeletes', 'openObligations', 'openObligationBytes',
			]),
			'categories' => self::formatCounters((array)($report['categories'] ?? []), [
				'pending', 'terminated', 'stagedFiles', 'deliveries',
			]),
		];

		try
		{
			$logger = MaintenanceAgent::logger();
			if ($complete)
			{
				$logger?->info($message, $context);
			}
			else
			{
				$logger?->warning($message, $context);
			}
		}
		catch (\Throwable)
		{
			// A diagnostic failure must not change the maintenance agent result.
		}
	}

	private static function formatCounters(array $counters, array $allowedNames): string
	{
		$parts = [];
		foreach ($allowedNames as $name)
		{
			$value = $counters[$name] ?? null;
			if (is_bool($value))
			{
				$parts[] = $name . '=' . self::formatFlag($value);
			}
			elseif (is_int($value) && $value >= 0)
			{
				$parts[] = $name . '=' . $value;
			}
		}

		return $parts ? implode(', ', $parts) : 'none';
	}

	private static function formatFlag(bool $flag): string
	{
		return $flag ? 'yes' : 'no';
	}
}
