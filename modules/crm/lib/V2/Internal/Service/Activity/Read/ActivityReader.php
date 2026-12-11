<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Internal\Service\Activity\Read;

use Bitrix\Crm\ActivityTable;
use Bitrix\Crm\Service\Container;
use Bitrix\Crm\V2\Internal\Access\Activity\ActivityAccess;
use Bitrix\Crm\V2\Internal\Entity\Activity\Activity;
use Bitrix\Crm\V2\Internal\Entity\Activity\ActivityBinding;
use Bitrix\Crm\V2\Internal\Entity\Activity\ActivityCommunication;
use Bitrix\Crm\V2\Internal\Entity\Activity\ValueObject\ActivityFile;
use Bitrix\Crm\V2\Internal\Integration\Disk\ActivityStorageElements;
use Bitrix\Crm\V2\Internal\Repository\Activity\ActivityBindingRepository;
use Bitrix\Crm\V2\Internal\Repository\Activity\ActivityCommunicationRepository;
use Bitrix\Crm\V2\Internal\Repository\Activity\ActivityFieldMap;
use Bitrix\Crm\V2\Internal\Repository\Activity\ActivityStorageElementRepository;
use Bitrix\Main\Error;
use Bitrix\Main\ORM\Fields\ScalarField;
use Bitrix\Main\Result;

/**
 * Reads one activity on behalf of one user: the row, the right to it, and then what the caller selected. A page
 * of activities whose right the caller has decided is assembled the same way with the queries of one
 * ({@see self::getManyUnchecked()}).
 *
 * An absent activity and a forbidden one leave through the same refusal, and both leave before anything but
 * the row and the right has been read. The right is asked even where no row answered. A read in a context
 * ({@see ActivityContext}) takes the bindings next and, where the context does not admit the activity, leaves
 * through the same refusal before anything else has been read. The bindings a read of one activity loads, in a
 * context or by the select, are the ones the right was decided on ({@see ActivityAccess::getBindings()}), so a
 * right granted through a binding costs no second read of them.
 *
 * The row is read in its read projection ({@see ActivityFieldMap::getReadColumns()}), since the repository of
 * the row hydrates only the columns a write addresses.
 *
 * It is fetched as an array rather than as an object of the ORM, whose cast is wrong for a read: a NULL of a
 * column the ORM does not declare nullable becomes the zero or the empty string of its type. Values the
 * database hands over as strings are typed by the same cast the object would apply ({@see self::storedValueOf()}).
 *
 * The select decides what is loaded. An empty one means the collections, the incoming-channel sign and the text
 * of a compressed mail ({@see ActivityMailBodyLoader}); the columns of the read projection are read always.
 * What is not loaded stays null on the model, which a loaded but empty collection is not.
 *
 * Nothing is written: every value lands on the model through its hydration path, which marks no field as
 * changed.
 *
 * @internal
 */
final class ActivityReader
{
	/** Result data key: the {@see Activity} read. */
	public const DATA_ACTIVITY = 'activity';

	/** Result data key: the {@see ActivityFile} metadata of its files, null where the select left them out. */
	public const DATA_FILES = 'files';

	/** The one error of a refusal, whether the activity is absent or forbidden. */
	public const ERROR_NOT_FOUND = 'ACTIVITY_NOT_FOUND';

	private const MESSAGE_NOT_FOUND = 'Activity not found';

	/** What a read loads when the select names nothing. */
	private const LOADED_BY_DEFAULT = [
		Activity::description,
		Activity::bindings,
		Activity::communications,
		Activity::files,
		Activity::isIncomingChannel,
	];

	/** The storage the files of the activity live in, a column of the row no model holds. */
	private const STORAGE_TYPE_COLUMN = 'STORAGE_TYPE_ID';

	private ?ActivityAccess $access = null;

	private ?ActivityBindingRepository $bindingRepository = null;

	private ?ActivityCommunicationRepository $communicationRepository = null;

	private ?ActivityStorageElementRepository $storageElementRepository = null;

	private ?ActivityStorageElements $storageElements = null;

	private ?ActivityIncomingChannelLoader $incomingChannelLoader = null;

	private ?ActivityCommunicationMasker $communicationMasker = null;

	private ?ActivityMailBodyLoader $mailBodyLoader = null;

	/**
	 * @param string[] $select names of the fields the caller answers; an empty one means the set a read answers
	 *        by default. The names are the published ones, which for everything loaded on demand are the names
	 *        of the model as well. A name nothing here loads is passed over.
	 * @param ActivityContext|null $context the rule the activity must pass after the right; its bindings are then
	 *        loaded whatever the select, and the caller takes off the ones it did not select.
	 * @return Result success with {@see self::DATA_ACTIVITY} and {@see self::DATA_FILES}, or exactly one
	 *         {@see self::ERROR_NOT_FOUND} for an activity that is absent, that the user may not read or that the
	 *         context does not admit.
	 */
	public function get(int $userId, int $activityId, array $select = [], ?ActivityContext $context = null): Result
	{
		$selected = array_fill_keys($select === [] ? self::LOADED_BY_DEFAULT : $select, true);
		$columns = self::columnsFor($selected);

		$row = $activityId > 0 ? self::readRow($activityId, $columns) : null;
		$isReadable = $userId > 0 && $this->getAccess()->canRead($userId, $activityId);
		if ($row === null || !$isReadable)
		{
			return self::notFound();
		}

		$activity = self::hydrate($row, $columns);
		$concealment = FormActivityConcealment::forHitReader($userId);
		$storedBindings = [];
		if ($context !== null || isset($selected[Activity::bindings]))
		{
			// The context admits by the bindings the reader is given: a client closed to him binds nothing.
			$storedBindings[$activityId] = $this->getAccess()->getBindings($activityId);
			$activity->internalSet(
				Activity::bindings,
				self::bindingsGivenTo($concealment, $storedBindings[$activityId]),
			);
		}

		if ($context !== null && !$context->admits($activity))
		{
			return self::notFound();
		}

		// Cut after the refusal: a read the context refuses reads nothing but the bindings. The bindings are the
		// ones the right was decided on, so they cost no second read.
		if (!isset($storedBindings[$activityId]) && $concealment->mayClose())
		{
			$storedBindings[$activityId] = $this->getAccess()->getBindings($activityId);
		}

		$files = $this->enrich(
			$userId,
			[$activityId => $activity],
			[$activityId => $row],
			$selected,
			$concealment,
			$storedBindings,
		);

		return (new Result())->setData([
			self::DATA_ACTIVITY => $activity,
			self::DATA_FILES => $files[$activityId] ?? null,
		]);
	}

	/**
	 * A page of activities WITHOUT ANY CHECK OF THE RIGHT TO THEM: the caller has decided the user may read them
	 * all. The rows and everything the select names are read for the whole set at once, so the queries do not grow
	 * with the number of the activities, and each activity is assembled as {@see get()} assembles it. One that is
	 * absent is left out.
	 *
	 * @param int[] $activityIds
	 * @param string[] $select as {@see get()} takes it
	 * @return array<int, array{activity: Activity, files: ActivityFile[]|null}> in the order of the given ids
	 */
	public function getManyUnchecked(int $userId, array $activityIds, array $select = []): array
	{
		$activityIds = array_values(array_unique(array_filter($activityIds, static fn(int $id): bool => $id > 0)));
		if ($userId <= 0 || $activityIds === [])
		{
			return [];
		}

		$selected = array_fill_keys($select === [] ? self::LOADED_BY_DEFAULT : $select, true);
		$columns = self::columnsFor($selected);
		$rows = self::readRows($activityIds, $columns);

		$activities = [];
		foreach ($rows as $activityId => $row)
		{
			$activities[$activityId] = self::hydrate($row, $columns);
		}
		// No right is asked here, but the values closed to the user are cut as a single read cuts them.
		$files = $this->enrich(
			$userId,
			$activities,
			$rows,
			$selected,
			FormActivityConcealment::forHitReader($userId),
			[],
		);

		$items = [];
		foreach ($activities as $activityId => $activity)
		{
			$items[] = [
				self::DATA_ACTIVITY => $activity,
				self::DATA_FILES => $files[$activityId] ?? null,
			];
		}

		return $items;
	}

	/**
	 * Loads what the select names for the whole set, one query per collection. The communications are masked as
	 * soon as they are read, so an address the user may not see never reaches the model it is handed. Bindings
	 * an activity already carries, the ones a single read took from the check of the right, are not read again.
	 *
	 * The stored bindings of the set are read once, where the select names them or something may be closed to
	 * the user: the concealment is asked by them, and the user is given them without the clients closed to him.
	 *
	 * @param array<int, Activity> $activities by activity id
	 * @param array<int, array<string, mixed>> $rows by activity id
	 * @param array<string, true> $selected
	 * @param array<int, ActivityBinding[]> $storedBindings the bindings the caller has read already, by activity id
	 * @return array<int, ActivityFile[]>|null the metadata of the files by activity id, null where they were not
	 *         selected.
	 */
	private function enrich(
		int $userId,
		array $activities,
		array $rows,
		array $selected,
		FormActivityConcealment $concealment,
		array $storedBindings,
	): ?array
	{
		if ($activities === [])
		{
			return null;
		}

		$activityIds = array_keys($activities);
		$mayClose = $concealment->mayClose();

		if ($mayClose || isset($selected[Activity::bindings]))
		{
			$unreadIds = array_values(array_diff($activityIds, array_keys($storedBindings)));
			$readBindings = $unreadIds === [] ? [] : $this->getBindingRepository()->getByActivityIds($unreadIds);
			foreach ($unreadIds as $activityId)
			{
				$storedBindings[$activityId] = $readBindings[$activityId] ?? [];
			}
		}

		$communications = isset($selected[Activity::communications])
			? $this->getCommunicationRepository()->getByActivityIds($activityIds)
			: []
		;

		$closedContentIds = [];
		if ($mayClose)
		{
			// The pipelines of every record the page is bound to and of every holder of its addresses are read at
			// once, not activity by activity.
			$bindingRows = [];
			foreach ($activityIds as $activityId)
			{
				$bindingRows[$activityId] = self::bindingRowsOf($storedBindings[$activityId] ?? []);
			}
			$concealment->rememberBindingsOfPage($bindingRows, self::holdersOf($communications));
			$this->concealForms($concealment, $activities);
			// A letter or a call of a record whose client is closed to the user keeps its kind, dates and direction.
			$contentRows = [];
			foreach ($rows as $activityId => $row)
			{
				$contentRows[] = ['ID' => $activityId] + $row;
			}
			$closedContentIds = $concealment->closedContentIdsAmong($contentRows);
			foreach (array_keys($closedContentIds) as $activityId)
			{
				// The description is a column of the read projection: it is read whatever the select.
				$activities[$activityId]->internalSet(Activity::description, '');
			}
		}

		if (isset($selected[Activity::description]))
		{
			$this->getMailBodyLoader()->fill(...array_values(array_diff_key($activities, $closedContentIds)));
		}

		if (isset($selected[Activity::bindings]))
		{
			foreach ($activities as $activityId => $activity)
			{
				if ($activity->getBindings() === null)
				{
					$activity->internalSet(
						Activity::bindings,
						self::bindingsGivenTo($concealment, $storedBindings[$activityId] ?? []),
					);
				}
			}
		}

		if (isset($selected[Activity::communications]))
		{
			foreach ($activities as $activityId => $activity)
			{
				$activity->internalSet(
					Activity::communications,
					isset($closedContentIds[$activityId]) ? [] : ($communications[$activityId] ?? []),
				);
			}
			$this->getCommunicationMasker()->mask($userId, ...array_values($activities));
			// A contact or a company is the value of the client field of the records the activity is bound to.
			$closedClientTypeIds = $mayClose ? $concealment->closedClientTypeIdsOfActivities($activityIds) : [];
			foreach ($activities as $activityId => $activity)
			{
				$this->getCommunicationMasker()->maskClientsOfTypes($activity, $closedClientTypeIds[$activityId] ?? []);
			}
			// An address of a type closed to the reader in the record that holds it is no value he is given.
			$this->getCommunicationMasker()->maskAddressesOfClosedTypesOfActivities(
				$concealment,
				...array_values($activities),
			);
		}

		if (isset($selected[Activity::isIncomingChannel]))
		{
			$this->getIncomingChannelLoader()->fill(...array_values($activities));
		}

		if (!isset($selected[Activity::files]))
		{
			return null;
		}

		$storageTypeIds = [];
		foreach ($activityIds as $activityId)
		{
			$storageTypeIds[$activityId] = (int)($rows[$activityId][self::STORAGE_TYPE_COLUMN] ?? 0);
		}

		$files = $this->getStorageElements()->getFilesOfActivities(
			$storageTypeIds,
			$this->getStorageElementRepository()->getElementIdsByActivityIds($activityIds),
		);
		foreach (array_keys($closedContentIds) as $activityId)
		{
			$files[$activityId] = [];
		}

		return $files;
	}

	/**
	 * An activity of a CRM form names the form of its record in the subject and in the identifier of its type:
	 * both go when the form is closed to the user in any record the activity is bound to. An activity of another
	 * kind loses a subject the product made of a client hidden from the user. Nothing is asked where nothing may
	 * be closed to the user. The page is cut at once ({@see FormActivityConcealment::ofActivities()}), its bindings
	 * remembered by the concealment before.
	 *
	 * @param array<int, Activity> $activities by activity id
	 */
	private function concealForms(FormActivityConcealment $concealment, array $activities): void
	{
		if (!$concealment->mayClose())
		{
			return;
		}

		$fieldsById = [];
		foreach ($activities as $activityId => $activity)
		{
			$type = $activity->getType();
			$direction = $activity->getDirection();
			$fieldsById[$activityId] = [
				'ID' => (int)$activity->getId(),
				'TYPE_ID' => $type instanceof \BackedEnum ? (int)$type->value : 0,
				'DIRECTION' => $direction instanceof \BackedEnum ? (int)$direction->value : 0,
				'PROVIDER_ID' => $activity->getProviderId(),
				'PROVIDER_TYPE_ID' => (string)$activity->getProviderTypeId(),
				'SUBJECT' => (string)$activity->getSubject(),
				'OWNER_TYPE_ID' => (int)$activity->getOwnerTypeId(),
				'OWNER_ID' => (int)$activity->getOwnerId(),
			];
		}

		$cuts = $concealment->ofActivities($fieldsById);
		foreach ($fieldsById as $activityId => $fields)
		{
			foreach ([Activity::subject => 'SUBJECT', Activity::providerTypeId => 'PROVIDER_TYPE_ID'] as $name => $key)
			{
				if (($cuts[$activityId][$key] ?? null) !== $fields[$key])
				{
					$activities[$activityId]->internalSet($name, $cuts[$activityId][$key] ?? null);
				}
			}
		}
	}

	/**
	 * The bindings the reader is given: the stored ones without those to a client (a contact, a company) closed
	 * to him in a record the activity is bound to. The one rule of the read of an activity and of the list of its
	 * bindings ({@see \Bitrix\Crm\V2\Public\Provider\Activity\ActivityProvider::readableBindings()}).
	 *
	 * @internal
	 * @param ActivityBinding[] $bindings the stored bindings of one activity
	 * @return ActivityBinding[]
	 */
	public static function bindingsGivenTo(FormActivityConcealment $concealment, array $bindings): array
	{
		if ($bindings === [] || !$concealment->mayClose())
		{
			return $bindings;
		}

		$left = [];
		foreach ($concealment->bindingsOfActivity(self::bindingRowsOf($bindings)) as $row)
		{
			$left[$row['OWNER_TYPE_ID'] . '|' . $row['OWNER_ID']] = true;
		}

		return array_values(array_filter(
			$bindings,
			static fn ($binding): bool => isset(
				$left[$binding->getOwnerType()->getId() . '|' . $binding->getOwnerId()],
			),
		));
	}

	/**
	 * The records that hold the addresses of the communications.
	 *
	 * @param array<int, ActivityCommunication[]> $communications by activity id
	 * @return list<array{ENTITY_TYPE_ID: int, ENTITY_ID: int}>
	 */
	private static function holdersOf(array $communications): array
	{
		$holders = [];
		foreach ($communications as $communicationsOfActivity)
		{
			foreach ($communicationsOfActivity as $communication)
			{
				if ($communication->getEntityId() > 0)
				{
					$holders[] = [
						'ENTITY_TYPE_ID' => (int)$communication->getEntityType()->getId(),
						'ENTITY_ID' => (int)$communication->getEntityId(),
					];
				}
			}
		}

		return $holders;
	}

	/**
	 * The stored bindings of an activity as the rows the concealment is asked by.
	 *
	 * @param ActivityBinding[] $bindings
	 * @return list<array{OWNER_TYPE_ID: int, OWNER_ID: int}>
	 */
	private static function bindingRowsOf(array $bindings): array
	{
		$rows = [];
		foreach ($bindings as $binding)
		{
			$rows[] = [
				'OWNER_TYPE_ID' => (int)$binding->getOwnerType()->getId(),
				'OWNER_ID' => (int)$binding->getOwnerId(),
			];
		}

		return $rows;
	}

	private static function notFound(): Result
	{
		return (new Result())->addError(new Error(self::MESSAGE_NOT_FOUND, self::ERROR_NOT_FOUND));
	}

	/**
	 * @param array<string, true> $selected
	 * @return string[]
	 */
	private static function columnsFor(array $selected): array
	{
		$columns = ActivityFieldMap::getReadColumns();

		if (isset($selected[Activity::files]))
		{
			$columns[] = self::STORAGE_TYPE_COLUMN;
		}

		return $columns;
	}

	/**
	 * @param string[] $columns
	 * @return array<string, mixed>|null
	 */
	private static function readRow(int $activityId, array $columns): ?array
	{
		$row =
			ActivityTable::query()
				->setSelect($columns)
				->where('ID', $activityId)
				->fetch()
		;

		return is_array($row) ? $row : null;
	}

	/**
	 * @param int[] $activityIds
	 * @param string[] $columns
	 * @return array<int, array<string, mixed>> by activity id, in the order of the given ids
	 */
	private static function readRows(array $activityIds, array $columns): array
	{
		if ($activityIds === [])
		{
			return [];
		}

		$fetched = [];
		$query =
			ActivityTable::query()
				->setSelect(array_values(array_unique([...$columns, 'ID'])))
				->whereIn('ID', $activityIds)
				->exec()
		;
		while ($row = $query->fetch())
		{
			$fetched[(int)$row['ID']] = $row;
		}

		$rows = [];
		foreach ($activityIds as $activityId)
		{
			if (isset($fetched[$activityId]))
			{
				$rows[$activityId] = $fetched[$activityId];
			}
		}

		return $rows;
	}

	/**
	 * @param array<string, mixed> $row
	 * @param string[] $columns
	 */
	private static function hydrate(array $row, array $columns): Activity
	{
		$activity = new Activity();
		foreach ($columns as $column)
		{
			$fieldName = ActivityFieldMap::getReadFieldName($column);
			if ($fieldName !== null)
			{
				$storedValue = self::storedValueOf($column, $row[$column] ?? null);
				$activity->internalSet($fieldName, ActivityFieldMap::toReadFieldValue($column, $storedValue));
			}
		}

		return $activity;
	}

	/**
	 * Types a value the database handed over as a string the way the object of the ORM would. A NULL and a
	 * value the fetch has already unpacked or built stay what they are.
	 */
	private static function storedValueOf(string $column, mixed $value): mixed
	{
		if (!is_string($value))
		{
			return $value;
		}

		$field = ActivityTable::getEntity()->getField($column);

		return $field instanceof ScalarField ? $field->cast($value) : $value;
	}

	/** The access model of the hit, so this check matches the one every other scenario of the hit makes. */
	private function getAccess(): ActivityAccess
	{
		return $this->access ??= Container::getInstance()->getActivityAccess();
	}

	private function getBindingRepository(): ActivityBindingRepository
	{
		return $this->bindingRepository ??= new ActivityBindingRepository();
	}

	private function getCommunicationRepository(): ActivityCommunicationRepository
	{
		return $this->communicationRepository ??= new ActivityCommunicationRepository();
	}

	private function getStorageElementRepository(): ActivityStorageElementRepository
	{
		return $this->storageElementRepository ??= new ActivityStorageElementRepository();
	}

	private function getStorageElements(): ActivityStorageElements
	{
		return $this->storageElements ??= new ActivityStorageElements();
	}

	private function getIncomingChannelLoader(): ActivityIncomingChannelLoader
	{
		return $this->incomingChannelLoader ??= new ActivityIncomingChannelLoader();
	}

	private function getCommunicationMasker(): ActivityCommunicationMasker
	{
		return $this->communicationMasker ??= new ActivityCommunicationMasker();
	}

	private function getMailBodyLoader(): ActivityMailBodyLoader
	{
		return $this->mailBodyLoader ??= new ActivityMailBodyLoader();
	}
}
