<?php

namespace Bitrix\Mail\Helper\Message\Loader;

use Bitrix\Mail\Internal\Service\MessageList\FlatPageCursor;
use Bitrix\Mail\Internal\Service\SourceGeneration\GenerationScope;
use Bitrix\Mail\Internals\MailboxDirectoryTable;
use Bitrix\Mail\Internals\MailMessageMarkTable;
use Bitrix\Mail\Internals\MessageAccessTable;
use Bitrix\Mail\Internals\MessageClosureTable;
use Bitrix\Mail\Internals\MessageLabelTable;
use Bitrix\Mail\Internals\UserLabelTable;
use Bitrix\Mail\MailboxTable;
use Bitrix\Mail\MailMessageTable;
use Bitrix\Mail\MailMessageUidTable;
use Bitrix\Main;
use Bitrix\Main\Application;
use Bitrix\Main\ArgumentException;
use Bitrix\Main\DB\SqlExpression;
use Bitrix\Main\LoaderException;
use Bitrix\Main\ORM;
use Bitrix\Main\ORM\Fields\DatetimeField;
use Bitrix\Main\ORM\Fields\ExpressionField;
use Bitrix\Main\ORM\Fields\Relations\Reference;
use Bitrix\Main\ORM\Query\Query;
use Bitrix\Main\SystemException;

class QueryBuilder
{
	public const FILTER_KEY_INCLUDE_BINDINGS = '__MAIL_INCLUDE_BINDINGS';
	public const FILTER_KEY_EXCLUDE_BINDINGS = '__MAIL_EXCLUDE_BINDINGS';
	public const FILTER_KEY_LABEL = '__MAIL_LABEL_ID';
	public const FILTER_KEY_IS_FAVORITE = '__MAIL_IS_FAVORITE';
	public const FILTER_KEY_UNANSWERED = '__MAIL_UNANSWERED';
	public const FILTER_KEY_CLASSIFICATION = '__MAIL_CLASSIFICATION';

	private const VISIBLE_UID_FILTERS = [
		'==MESSAGE_UID.DELETE_TIME' => 0,
		'!@MESSAGE_UID.IS_OLD' => MailMessageUidTable::HIDDEN_STATUSES,
		'>MESSAGE_UID.MESSAGE_ID' => 0,
	];

	/* VISIBLE_UID_FILTERS for queries on b_mail_message_uid itself. Public so that actions
	 * resolving a grid id see exactly the messages the list shows. */
	public const VISIBLE_UID_FILTERS_DRIVER = [
		'==DELETE_TIME' => 0,
		'!@IS_OLD' => MailMessageUidTable::HIDDEN_STATUSES,
		'>MESSAGE_ID' => 0,
	];

	/*
	 * Allowlist of fields that the fast path (`buildListQueryFromUid`) can
	 * safely route to the UID-table driver. Anything outside this list —
	 * unknown columns, fields from other tables, References to other entities —
	 * must go through the slow path (`buildListQueryFromMessage`), which has
	 * the full set of References registered.
	 *
	 * Adding a new field to this list — only after confirming it actually
	 * exists in `b_mail_message_uid` (or is reachable from there without an
	 * extra JOIN). When in doubt — don't add, slow path will handle it.
	 */
	private const UID_DRIVER_FIELDS = [
		'ID',
		'MAILBOX_ID',
		'MESSAGE_ID',
		'INTERNALDATE',
		'DIR_MD5',
		'DIR_UIDV',
		'IS_SEEN',
		'IS_OLD',
		'DELETE_TIME',
		'MSG_UID',
		'HEADER_MD5',
		'SESSION_ID',
		'DATE_INSERT',
		'TIMESTAMP_X',
	];

	private const DEFAULT_LIMIT = 26;
	private const DEFAULT_OFFSET = 0;

	/** Paths to the placements the filter of the letters scopes {@see generationScopeFilter()} */
	private const MESSAGE_PLACEMENT_PATHS = ['', 'MESSAGE_UID.', 'UID.'];

	/**
	 * @param array $filter Standard Bitrix-ORM filter. Special pseudo-key
	 *                      {@see self::FILTER_KEY_INCLUDE_BINDINGS} (array of ENTITY_TYPE values)
	 *                      includes messages that have a binding of any listed type
	 *                      via an EXISTS subquery on b_mail_message_access.
	 *                      Special pseudo-key
	 *                      {@see self::FILTER_KEY_EXCLUDE_BINDINGS} (array of ENTITY_TYPE values)
	 *                      excludes messages that have a binding of any listed type
	 *                      via a NOT EXISTS subquery on b_mail_message_access.
	 *                      Special pseudo-key
	 *                      {@see self::FILTER_KEY_IS_FAVORITE} (user id) keeps only messages the
	 *                      user marked as favorite via a join with a derived table of their marks
	 *                      on b_mail_message_mark.
	 *                      Special pseudo-key
	 *                      {@see self::FILTER_KEY_CLASSIFICATION} (array of classification mark
	 *                      codes) keeps only messages that have any listed shared mark.
	 *                      Special pseudo-key
	 *                      {@see self::FILTER_KEY_UNANSWERED} (bool) keeps only messages with no
	 *                      reply of the mailbox in their thread (true) or only answered ones (false).
	 * @param int $limit
	 * @param int $offset
	 * @param FlatPageCursor|null $after Continuation of the same filter, overriding the offset.
	 * @param bool $includeSortDate Expose the aggregated date of each id as SORT_DATE.
	 * @return Query
	 * @throws ArgumentException
	 * @throws SystemException
	 */
	public static function buildMailMessageListQuery(
		array $filter,
		int $limit = self::DEFAULT_LIMIT,
		int $offset = self::DEFAULT_OFFSET,
		?FlatPageCursor $after = null,
		bool $includeSortDate = false,
	): Query
	{
		$uidOnly = self::isUidOnlyFilter($filter);
		$query = $uidOnly
			? self::buildListQueryFromUid($filter, $limit, $offset)
			: self::buildListQueryFromMessage($filter, $limit, $offset)
		;
		$dateField = $uidOnly ? 'MAX_INTERNALDATE' : 'FIELD_MAX_SORT';
		if ($after !== null)
		{
			$query
				->addSelect($dateField, 'AGGREGATED_DATE')
				->setOrder([])
				->setLimit(null)
				->setOffset(null)
			;
			// An outer LIMIT lets the database bound the sort after grouping every visible copy.
			$query = (new Query(ORM\Entity::getInstanceByQuery($query)))
				->registerRuntimeField(
					(new ExpressionField('PAGE_SORT_DATE', '%s', ['AGGREGATED_DATE']))
						->configureValueType(DatetimeField::class),
				)
				->addSelect('DISTINCT_ID')
				->addOrder('PAGE_SORT_DATE', 'DESC')
				->addOrder('DISTINCT_ID', 'DESC')
				->setLimit($limit)
			;
			self::applyFlatPageBoundary($query, $after);
			$dateField = 'PAGE_SORT_DATE';
		}

		if ($includeSortDate)
		{
			$query->addSelect($dateField, 'SORT_DATE');
		}

		return $query;
	}

	private static function applyFlatPageBoundary(Query $query, FlatPageCursor $after): void
	{
		if ($after->date === null)
		{
			$query->whereNull('PAGE_SORT_DATE')->where('DISTINCT_ID', '<', $after->id);

			return;
		}

		$query->where(
			Query::filter()
				->logic('or')
				->where('PAGE_SORT_DATE', '<', $after->date)
				->where(Query::filter()->where('PAGE_SORT_DATE', $after->date)->where('DISTINCT_ID', '<', $after->id))
				->whereNull('PAGE_SORT_DATE'),
		);
	}

	private static function isUidOnlyFilter(array $filter, bool $inGroup = false): bool
	{
		foreach ($filter as $key => $value)
		{
			if (is_int($key) && is_array($value))
			{
				if (!self::isUidOnlyFilter($value, true))
				{
					return false;
				}

				continue;
			}

			if ($inGroup && $key === 'LOGIC')
			{
				continue;
			}

			// Marks narrow the uid driver by message id without joining the message table.
			if (!$inGroup && ($key === self::FILTER_KEY_CLASSIFICATION || $key === self::FILTER_KEY_LABEL))
			{
				continue;
			}

			$cleanKey = ltrim((string)$key, "@!*<=>");
			// An unqualified ID inside a group may refer to the message rather than its placement.
			if ($inGroup && !str_starts_with($cleanKey, 'MESSAGE_UID.'))
			{
				return false;
			}

			$cleanKey = preg_replace('/^MESSAGE_UID\./', '', $cleanKey);

			if (!in_array($cleanKey, self::UID_DRIVER_FIELDS, true))
			{
				return false;
			}
		}

		return true;
	}

	/**
	 * Extracts and unsets a bindings pseudo-key from $filter.
	 *
	 * @param array $filter passed by reference; the pseudo-key is removed.
	 * @return string[] List of ENTITY_TYPE values; empty when no exclusion is requested.
	 */
	private static function extractBindings(array &$filter, string $key): array
	{
		$raw = $filter[$key] ?? null;
		unset($filter[$key]);

		if (!is_array($raw))
		{
			return [];
		}

		return array_values(array_filter($raw, 'is_string'));
	}

	/**
	 * @return string[]
	 */
	private static function extractIncludeBindings(array &$filter): array
	{
		return self::extractBindings($filter, self::FILTER_KEY_INCLUDE_BINDINGS);
	}

	/**
	 * @return string[]
	 */
	private static function extractExcludeBindings(array &$filter): array
	{
		return self::extractBindings($filter, self::FILTER_KEY_EXCLUDE_BINDINGS);
	}

	/**
	 * Extracts and unsets the label pseudo-key from $filter.
	 *
	 * @param array $filter passed by reference; the pseudo-key is removed.
	 * @return array{id: int, userId: int}|null Label id with its owner, or null when no label filter is requested.
	 */
	private static function extractLabel(array &$filter): ?array
	{
		$raw = $filter[self::FILTER_KEY_LABEL] ?? null;
		unset($filter[self::FILTER_KEY_LABEL]);

		if (!is_array($raw))
		{
			return null;
		}

		$labelId = (int)($raw['id'] ?? 0);
		$userId = (int)($raw['userId'] ?? 0);

		return $labelId > 0 ? ['id' => $labelId, 'userId' => $userId] : null;
	}

	/**
	 * @param array $filter passed by reference; the pseudo-key is removed.
	 * @return int User id whose favorites are requested; 0 when not requested.
	 */
	private static function extractFavoriteUserId(array &$filter): int
	{
		$raw = $filter[self::FILTER_KEY_IS_FAVORITE] ?? null;
		unset($filter[self::FILTER_KEY_IS_FAVORITE]);

		return (int)$raw;
	}

	/**
	 * @return bool|null null when the pseudo-key is absent.
	 */
	private static function extractUnanswered(array &$filter): ?bool
	{
		$raw = $filter[self::FILTER_KEY_UNANSWERED] ?? null;
		unset($filter[self::FILTER_KEY_UNANSWERED]);

		return is_bool($raw) ? $raw : null;
	}

	/**
	 * @return int[] List of classification mark codes; empty when not requested.
	 */
	private static function extractClassificationCodes(array &$filter): array
	{
		$raw = $filter[self::FILTER_KEY_CLASSIFICATION] ?? null;
		unset($filter[self::FILTER_KEY_CLASSIFICATION]);

		if (!is_array($raw))
		{
			return [];
		}

		return array_values(array_filter($raw, 'is_int'));
	}

	/**
	 * Keeps a read inside the visible uid rows of the ACTIVE source generation of every
	 * mailbox it names. The rows a previous physical source left behind are the technical
	 * identity history of the mailbox, not a fallback source of visibility: a message that
	 * exists in the retained generation only is not listed, searched or counted. A message
	 * present in both stays one row, because the uid of the new generation points at the
	 * same b_mail_message.ID.
	 *
	 * The generations are resolved once per query - and, thanks to the pointer cache of the
	 * scope, once per request - so the condition costs no lookup per message.
	 *
	 * Public so that a read path built outside this class - the search, the thread of the
	 * assistant tools, the chain of the mobile client - states the same condition in the
	 * same words instead of a copy of it.
	 *
	 * The shape of the placements only: a folder joined to the query has a shape of its own, and
	 * a filter given no query cannot tell the tables apart, so it takes the paths to the
	 * placements alone. Any other entity is scoped by {@see addGenerationScope()}.
	 *
	 * @param int[] $mailboxIds Mailboxes the filter is limited to.
	 * @param string $fieldPrefix Path to the uid entity: '', 'MESSAGE_UID.' or 'UID.'.
	 * @return array Conditions to merge into the filter. Empty for a mailbox whose pointer
	 *               names no generation yet, so its read keeps the shape it had before.
	 * @throws ArgumentException For a path that does not lead to the placements.
	 */
	public static function generationScopeFilter(array $mailboxIds, string $fieldPrefix): array
	{
		if (!in_array($fieldPrefix, self::MESSAGE_PLACEMENT_PATHS, true))
		{
			throw new ArgumentException(
				sprintf(
					'The filter of the letters scopes the placements only, "%s" is not a path to them;'
					. ' state the scope of another entity through addGenerationScope()',
					$fieldPrefix,
				),
				'fieldPrefix',
			);
		}

		if ($mailboxIds === [])
		{
			return [];
		}

		return self::scopeConditions(GenerationScope::forMailboxes($mailboxIds), $fieldPrefix, 'MAILBOX_ID');
	}

	/**
	 * Adds the generation scope of the mailboxes to the query, in the shape of the table the
	 * path leads to: the placements are scoped by the pointer of every mailbox, the folders by
	 * the generation serving it - a mailbox without a pointer does not see the folders of the
	 * generation it prepares. The caller names the entity, the layer picks the shape.
	 *
	 * The conditions follow the ones already added, so placeholders bound by position keep
	 * their order.
	 *
	 * @param int[] $mailboxIds Mailboxes the query is limited to.
	 * @param string $entityPath Path to the scoped entity, '' for the entity of the query itself.
	 * @throws ArgumentException When the path is not a chain of references, or leads to a table
	 *                           that has no generation scope.
	 */
	public static function addGenerationScope(Query $query, array $mailboxIds, string $entityPath = ''): Query
	{
		$dataClass = self::resolveScopedDataClass($query, $entityPath);

		if ($mailboxIds === [])
		{
			return $query;
		}

		$scopes = $dataClass === MailboxDirectoryTable::class
			? GenerationScope::servingMailboxes($mailboxIds)
			: GenerationScope::forMailboxes($mailboxIds)
		;

		foreach (self::scopeConditions($scopes, $entityPath, $entityPath . 'MAILBOX_ID') as $key => $condition)
		{
			$query->addFilter(is_int($key) ? null : $key, $condition);
		}

		return $query;
	}

	/**
	 * @return string Data class of the entity the path leads to, one of the scoped tables.
	 * @throws ArgumentException
	 */
	private static function resolveScopedDataClass(Query $query, string $entityPath): string
	{
		if ($entityPath !== '' && !str_ends_with($entityPath, '.'))
		{
			throw new ArgumentException(
				sprintf('"%s" does not end with a dot, a non-empty path to an entity must', $entityPath),
				'entityPath',
			);
		}

		// The entity of the query carries its runtime references, so a joined alias resolves too
		$entity = $query->getEntity();

		foreach (array_filter(explode('.', $entityPath), 'strlen') as $fieldName)
		{
			$field = $entity->hasField($fieldName) ? $entity->getField($fieldName) : null;
			if (!$field instanceof Reference)
			{
				throw new ArgumentException(
					sprintf(
						'"%s" of the path "%s" is not a reference of %s',
						$fieldName,
						$entityPath,
						$entity->getName(),
					),
					'entityPath',
				);
			}

			$entity = $field->getRefEntity();
		}

		$dataClass = ltrim($entity->getDataClass(), '\\');
		if ($dataClass !== MailMessageUidTable::class && $dataClass !== MailboxDirectoryTable::class)
		{
			throw new ArgumentException(
				sprintf('%s has no generation scope', $dataClass),
				'entityPath',
			);
		}

		return $dataClass;
	}

	/**
	 * Lays the scopes of the mailboxes out as a filter. One mailbox gets its condition flat; several
	 * get a branch each, and a branch for the mailboxes the scope does not narrow only when there
	 * are such mailboxes.
	 *
	 * @param array<int, GenerationScope> $scopes Normalized: one scope per distinct positive mailbox.
	 * @param string $fieldPrefix Path to the entity the generation column belongs to.
	 * @param string $mailboxField Field the branch of a mailbox is selected by.
	 */
	private static function scopeConditions(array $scopes, string $fieldPrefix, string $mailboxField): array
	{
		$narrowed = array_filter(
			$scopes,
			static fn (GenerationScope $scope): bool => !$scope->isUnfiltered(),
		);

		if ($narrowed === [])
		{
			return [];
		}

		if (count($scopes) === 1)
		{
			return reset($narrowed)->apply([], $fieldPrefix);
		}

		$branches = ['LOGIC' => 'OR'];

		foreach ($narrowed as $mailboxId => $scope)
		{
			$branches[] = $scope->apply(['=' . $mailboxField => $mailboxId], $fieldPrefix);
		}

		if (count($narrowed) < count($scopes))
		{
			// A mailbox that has never been switched keeps every row it has
			$branches[] = ['!@' . $mailboxField => array_keys($narrowed)];
		}

		return [$branches];
	}

	/**
	 * Mailbox ids the filter is limited to. Only a positive constraint counts, and only a
	 * top-level one: that is the shape {@see MessageFilter} always produces.
	 *
	 * @return int[]
	 */
	private static function extractMailboxIds(array $filter): array
	{
		$ids = [];

		foreach ($filter as $key => $value)
		{
			if (!is_string($key) || !preg_match('/^(=|==|@)?(MESSAGE_UID\.)?MAILBOX_ID$/', $key))
			{
				continue;
			}

			foreach ((array)$value as $mailboxId)
			{
				$ids[] = (int)$mailboxId;
			}
		}

		return array_values(array_unique(array_filter($ids)));
	}

	/**
	 * The same conditions for a read that names its messages rather than their mailboxes.
	 *
	 * @param array $itemIds b_mail_message ids
	 * @throws ArgumentException
	 * @throws SystemException
	 */
	public static function generationScopeFilterOfMessages(array $itemIds, string $fieldPrefix): array
	{
		return self::generationScopeFilter(self::resolveMailboxIdsOfMessages($itemIds), $fieldPrefix);
	}

	/**
	 * The mailboxes of the requested messages, for the details entries that address a
	 * message directly and carry no mailbox constraint of their own. Not asked for while
	 * the schema of the feature is missing: there would be nothing to scope by.
	 *
	 * @param array $itemIds b_mail_message ids
	 * @return int[]
	 * @throws ArgumentException
	 * @throws SystemException
	 */
	private static function resolveMailboxIdsOfMessages(array $itemIds): array
	{
		if (empty($itemIds) || !GenerationScope::isSchemaInstalled())
		{
			return [];
		}

		$rows = MailMessageTable::query()
			->addSelect('MAILBOX_ID')
			->whereIn('ID', $itemIds)
			->setDistinct()
			->fetchAll()
		;

		return array_map('intval', array_column($rows, 'MAILBOX_ID'));
	}

	private static function stripUidPrefix(array $filter): array
	{
		$result = [];
		foreach ($filter as $key => $value)
		{
			if (is_int($key) && is_array($value))
			{
				$result[$key] = self::stripUidPrefix($value);

				continue;
			}

			$newKey = preg_replace(
				'/^([!=<>@*]*)MESSAGE_UID\.(.+)$/',
				'$1$2',
				(string)$key,
			);
			$result[$newKey] = $value;
		}

		return $result;
	}

	/**
	 * @throws ArgumentException
	 * @throws SystemException
	 */
	private static function buildListQueryFromUid(
		array $filter,
		int $limit,
		int $offset,
	): Query
	{
		$label = self::extractLabel($filter);
		$classificationCodes = self::extractClassificationCodes($filter);
		$driverFilter = self::stripUidPrefix($filter);

		$query = MailMessageUidTable::query()
			->registerRuntimeField(
				'MAX_INTERNALDATE',
				(new ExpressionField(
					'MAX_INTERNALDATE',
					'MAX(%s)',
					['INTERNALDATE'],
				))->configureValueType(DatetimeField::class),
			)
			->addSelect('MESSAGE_ID', 'DISTINCT_ID')
			->setFilter(array_merge(
				self::VISIBLE_UID_FILTERS_DRIVER,
				$driverFilter,
				self::generationScopeFilter(self::extractMailboxIds($driverFilter), ''),
			))
			->addGroup('MESSAGE_ID')
			->addOrder('MAX_INTERNALDATE', 'DESC')
			->addOrder('MESSAGE_ID', 'DESC')
			->setLimit($limit)
			->setOffset($offset)
		;

		if ($classificationCodes !== [])
		{
			$query->whereIn(
				'MESSAGE_ID',
				self::classifiedMessageIdsQuery($classificationCodes, self::mailboxIdsFromFilter($driverFilter)),
			);
		}

		self::addLabelBindingFilter($query, $label, self::mailboxIdsFromFilter($driverFilter), 'MESSAGE_ID');

		return $query;
	}

	/**
	 * @return int[] Mailbox ids the outer filter is already limited to; empty when it names none.
	 */
	private static function mailboxIdsFromFilter(array $filter): array
	{
		$raw = $filter['@MAILBOX_ID'] ?? $filter['=MAILBOX_ID'] ?? null;
		$ids = array_map('intval', (array)$raw);

		return array_values(array_filter($ids, static fn(int $id): bool => $id > 0));
	}

	/**
	 * Narrowed from the marks and not from the letters. The mailbox is repeated here on purpose: it keeps the
	 * subquery a range scan over the marks of that mailbox, while without it the scan spans the marks of the
	 * whole portal and most of what it reads belongs to other mailboxes.
	 *
	 * @param int[] $classificationCodes
	 * @param int[] $mailboxIds
	 */
	private static function classifiedMessageIdsQuery(array $classificationCodes, array $mailboxIds): Query
	{
		$query = MailMessageMarkTable::query()
			->addSelect('MESSAGE_ID')
			->where('USER_ID', MailMessageMarkTable::SHARED_USER_ID)
			->whereIn('CODE', $classificationCodes)
		;

		if ($mailboxIds !== [])
		{
			$query->whereIn('MAILBOX_ID', $mailboxIds);
		}

		return $query;
	}

	/**
	 * The favorite marks of the user, joined to the letters as a derived table by the pair of mailbox and
	 * letter. DISTINCT does not change the rows (the pair is unique for one user and one code): it keeps the
	 * table from being merged into the outer query, so the marks are read once instead of being looked up
	 * for every placement. The mailbox is repeated for the reason given at {@see classifiedMessageIdsQuery()}.
	 *
	 * @param int[] $mailboxIds
	 */
	private static function favoriteMarksQuery(int $userId, array $mailboxIds): Query
	{
		$query = MailMessageMarkTable::query()
			->setDistinct()
			->addSelect('MAILBOX_ID')
			->addSelect('MESSAGE_ID')
			->where('USER_ID', $userId)
			->where('CODE', MailMessageMarkTable::CODE_FAVORITES)
		;

		if ($mailboxIds !== [])
		{
			$query->whereIn('MAILBOX_ID', $mailboxIds);
		}

		return $query;
	}

	/**
	 * DISTINCT keeps MySQL 5.6 from merging the binding set into a per-placement lookup.
	 *
	 * @param int[] $mailboxIds
	 */
	private static function addLabelBindingFilter(
		Query $query,
		?array $label,
		array $mailboxIds,
		string $messageIdField,
	): void
	{
		if ($label === null)
		{
			return;
		}

		$bindings = MessageLabelTable::query()
			->setDistinct()
			->addSelect('MAILBOX_ID')
			->addSelect('MESSAGE_ID')
			->registerRuntimeField(new Reference(
				'USER_LABEL',
				UserLabelTable::class,
				['=this.LABEL_ID' => 'ref.ID'],
				['join_type' => 'INNER'],
			))
			->where('LABEL_ID', $label['id'])
			->where('USER_LABEL.USER_ID', $label['userId'])
		;
		if ($mailboxIds !== [])
		{
			$bindings->whereIn('MAILBOX_ID', $mailboxIds);
		}

		$query->registerRuntimeField(new Reference(
			'LABEL_BINDING',
			ORM\Entity::getInstanceByQuery($bindings),
			[
				'=this.MAILBOX_ID' => 'ref.MAILBOX_ID',
				'=this.' . $messageIdField => 'ref.MESSAGE_ID',
			],
			['join_type' => 'INNER'],
		));
	}

	/**
	 * @throws ArgumentException
	 * @throws SystemException
	 */
	private static function buildListQueryFromMessage(
		array $filter,
		int $limit,
		int $offset,
	): Query
	{
		$includeBindings = self::extractIncludeBindings($filter);
		$excludeBindings = self::extractExcludeBindings($filter);
		$label = self::extractLabel($filter);
		$favoriteUserId = self::extractFavoriteUserId($filter);
		$unanswered = self::extractUnanswered($filter);
		$classificationCodes = self::extractClassificationCodes($filter);

		$accessSubquery = (new Query(MessageAccessTable::getEntity()))
			->addFilter('=MAILBOX_ID', new SqlExpression('%s'))
			->addFilter('=MESSAGE_ID', new SqlExpression('%s'))
		;

		$closureSubquery = (new Query(MessageClosureTable::getEntity()))
			->addFilter('=PARENT_ID', new SqlExpression('%s'))
			->addFilter('!=MESSAGE_ID', new SqlExpression('%s'))
		;

		$query = MailMessageTable::query()
			->registerRuntimeField(
				new Reference(
					'MESSAGE_UID',
					MailMessageUidTable::class,
					[
						'=this.MAILBOX_ID' => 'ref.MAILBOX_ID',
						'=this.ID' => 'ref.MESSAGE_ID',
					],
					[ 'join_type' => 'INNER' ],
				),
			)
			->registerRuntimeField(
				new Reference(
					'MESSAGE_ACCESS',
					MessageAccessTable::class,
					[
						'=this.MAILBOX_ID' => 'ref.MAILBOX_ID',
						'=this.ID' => 'ref.MESSAGE_ID',
					],
				),
			)
			->registerRuntimeField(
				'MESSAGE_ACCESS_EXISTS',
				new ExpressionField(
					'MESSAGE_ACCESS_EXISTS',
					"EXISTS(" . $accessSubquery->getQuery() . ")",
					['MAILBOX_ID', 'ID'],
				),
			)
			->registerRuntimeField(
				'MESSAGE_CLOSURE',
				new ExpressionField(
					'MESSAGE_CLOSURE',
					"EXISTS(" . $closureSubquery->getQuery() . ")",
					['ID', 'ID'],
				),
			)
			->registerRuntimeField(
				'FIELD_MAX_SORT',
				(new ExpressionField(
					'FIELD_MAX_SORT',
					'MAX(%s)',
					['MESSAGE_UID.INTERNALDATE'],
				))->configureValueType(DatetimeField::class),
			)
			->addSelect('ID', 'DISTINCT_ID')
		;

		$finalFilter = array_merge(
			self::VISIBLE_UID_FILTERS,
			$filter,
			self::generationScopeFilter(self::extractMailboxIds($filter), 'MESSAGE_UID.'),
		);

		if ($includeBindings !== [])
		{
			if (in_array(MessageAccessTable::ENTITY_TYPE_NO_BIND, $includeBindings, true))
			{
				$finalFilter['==MESSAGE_ACCESS_EXISTS'] = false;
			}
			else
			{
				$includeSubquery = (new Query(MessageAccessTable::getEntity()))
					->addFilter('=MAILBOX_ID', new SqlExpression('%s'))
					->addFilter('=MESSAGE_ID', new SqlExpression('%s'))
					->addFilter('@ENTITY_TYPE', array_values($includeBindings))
				;

				$query->registerRuntimeField(
					'INCLUDED_BINDING_EXISTS',
					new ExpressionField(
						'INCLUDED_BINDING_EXISTS',
						"EXISTS(" . $includeSubquery->getQuery() . ")",
						['MAILBOX_ID', 'ID'],
					),
				);

				$finalFilter['==INCLUDED_BINDING_EXISTS'] = true;
			}
		}

		if ($excludeBindings !== [])
		{
			$excludeSubquery = (new Query(MessageAccessTable::getEntity()))
				->addFilter('=MAILBOX_ID', new SqlExpression('%s'))
				->addFilter('=MESSAGE_ID', new SqlExpression('%s'))
				->addFilter('@ENTITY_TYPE', array_values($excludeBindings))
			;

			$query->registerRuntimeField(
				'EXCLUDED_BINDING_EXISTS',
				new ExpressionField(
					'EXCLUDED_BINDING_EXISTS',
					"EXISTS(" . $excludeSubquery->getQuery() . ")",
					['MAILBOX_ID', 'ID'],
				),
			);

			$finalFilter['==EXCLUDED_BINDING_EXISTS'] = false;
		}

		self::addLabelBindingFilter($query, $label, self::mailboxIdsFromFilter($filter), 'ID');

		if ($favoriteUserId > 0)
		{
			$query->registerRuntimeField(
				new Reference(
					'FAVORITE_MARK',
					ORM\Entity::getInstanceByQuery(
						self::favoriteMarksQuery($favoriteUserId, self::mailboxIdsFromFilter($filter)),
					),
					[
						'=this.MAILBOX_ID' => 'ref.MAILBOX_ID',
						'=this.ID' => 'ref.MESSAGE_ID',
					],
					['join_type' => 'INNER'],
				),
			);
		}

		if ($classificationCodes !== [])
		{
			$classificationSubquery = (new Query(MailMessageMarkTable::getEntity()))
				->addFilter('=MAILBOX_ID', new SqlExpression('%s'))
				->addFilter('=MESSAGE_ID', new SqlExpression('%s'))
				->addFilter('==USER_ID', MailMessageMarkTable::SHARED_USER_ID)
				->addFilter('@CODE', array_values($classificationCodes))
			;

			$query->registerRuntimeField(
				'CLASSIFICATION_EXISTS',
				new ExpressionField(
					'CLASSIFICATION_EXISTS',
					"EXISTS(" . $classificationSubquery->getQuery() . ")",
					['MAILBOX_ID', 'ID'],
				),
			);

			$finalFilter['==CLASSIFICATION_EXISTS'] = true;
		}

		if ($unanswered !== null)
		{
			$outgoingReplySubquery = (new Query(MailMessageUidTable::getEntity()))
				->registerRuntimeField(
					new Reference(
						'CLOSURE',
						MessageClosureTable::class,
						[
							'=this.MESSAGE_ID' => 'ref.MESSAGE_ID',
						],
						['join_type' => 'INNER'],
					),
				)
				->registerRuntimeField(
					new Reference(
						'DIR',
						MailboxDirectoryTable::class,
						[
							'=this.MAILBOX_ID' => 'ref.MAILBOX_ID',
							'=this.DIR_MD5' => 'ref.DIR_MD5',
						],
						['join_type' => 'INNER'],
					),
				)
				->addFilter('=CLOSURE.PARENT_ID', new SqlExpression('%s'))
				->addFilter('!=CLOSURE.MESSAGE_ID', new SqlExpression('%s'))
				->addFilter('=MAILBOX_ID', new SqlExpression('%s'))
				->addFilter('=DIR.IS_OUTCOME', MailboxDirectoryTable::ACTIVE)
				->addFilter('==DELETE_TIME', 0)
				->addFilter('!@IS_OLD', MailMessageUidTable::HIDDEN_STATUSES)
			;

			/*
				After the conditions carrying the placeholders: they are bound in the order they
				appear. The folder is scoped as well as the placement - both generations keep a
				folder of the same path, and the roles are picked for the prepared one, so an
				unscoped join would read IS_OUTCOME from the folder of the retained generation.
			*/
			$subqueryMailboxIds = self::extractMailboxIds($filter);
			self::addGenerationScope($outgoingReplySubquery, $subqueryMailboxIds, '');
			self::addGenerationScope($outgoingReplySubquery, $subqueryMailboxIds, 'DIR.');

			$query->registerRuntimeField(
				'HAS_OUTGOING_REPLY',
				new ExpressionField(
					'HAS_OUTGOING_REPLY',
					'EXISTS(' . $outgoingReplySubquery->getQuery() . ')',
					['ID', 'ID', 'MAILBOX_ID'],
				),
			);

			$finalFilter['==HAS_OUTGOING_REPLY'] = !$unanswered;
		}

		return $query
			->setFilter($finalFilter)
			->addGroup('ID')
			->addOrder('FIELD_MAX_SORT', 'DESC')
			->addOrder('ID', 'DESC')
			->setLimit($limit)
			->setOffset($offset)
		;
	}

	/**
	 * Counts distinct messages matching the filter, applying the same visibility
	 * constraints as {@see self::buildMailMessageListQuery}.
	 *
	 * @throws ArgumentException
	 * @throws SystemException
	 */
	public static function countMailMessages(array $filter): int
	{
		$query = self::buildMailMessageListQuery($filter);
		$query->setLimit(null);
		$query->setOffset(null);

		return (int)$query->queryCountTotal();
	}

	/**
	 * @param array $itemIds
	 * @param array $filter
	 * @return Query
	 * @throws ArgumentException
	 * @throws LoaderException
	 * @throws SystemException
	 */
	public static function buildDefaultMessagesDetailsQuery(
		array $itemIds,
		array $filter,
		bool $withBindings = true,
	): Query
	{
		self::extractIncludeBindings($filter);
		self::extractExcludeBindings($filter);
		self::extractLabel($filter);
		self::extractFavoriteUserId($filter);
		self::extractUnanswered($filter);
		self::extractClassificationCodes($filter);
		if (!$withBindings)
		{
			unset(
				$filter['=MESSAGE_ACCESS.ENTITY_TYPE'],
				$filter['==MESSAGE_ACCESS.ENTITY_TYPE'],
			);
		}

		$mailboxIds = self::extractMailboxIds($filter);
		if ($mailboxIds === [])
		{
			$mailboxIds = self::resolveMailboxIdsOfMessages($itemIds);
		}

		$query = MailMessageTable::query()
			->setSelect([
				'UID_ID' => 'MESSAGE_UID.ID',
				'IS_SEEN' => 'MESSAGE_UID.IS_SEEN',
				'MSG_UID' => 'MESSAGE_UID.MSG_UID',
				'IS_OLD' => 'MESSAGE_UID.IS_OLD',
				'DIR_MD5' => 'MESSAGE_UID.DIR_MD5',
				'MESSAGE_ID' => 'ID',
				'OPTIONS',
				'SUBJECT',
				'FIELD_FROM',
				'FIELD_TO',
				'FIELD_DATE',
				'INTERNALDATE' => 'MESSAGE_UID.INTERNALDATE',
				'ATTACHMENTS',
				'BODY',
				'HEADER',
				'MAILBOX_ID',
				'MAILBOX_EMAIL' =>'MAILBOX.EMAIL',
			])
			->registerRuntimeField(
				'MESSAGE_UID',
				new Reference(
					'MESSAGE_UID',
					MailMessageUidTable::class,
					[
						'=this.MAILBOX_ID' => 'ref.MAILBOX_ID',
						'=this.ID' => 'ref.MESSAGE_ID',
					],
					['join_type' => 'INNER'],
				),
			)
			->registerRuntimeField(
				new Reference(
					'MAILBOX',
					MailboxTable::class,
					[
						'=this.MAILBOX_ID' => 'ref.ID',
					],
					['join_type' => 'INNER'],
				)
			)
			->setFilter(array_merge(
				['@ID' => $itemIds],
				self::VISIBLE_UID_FILTERS,
				$filter,
				self::generationScopeFilter($mailboxIds, 'MESSAGE_UID.'),
			))
			->addOrder('MESSAGE_UID.INTERNALDATE', 'DESC')
			->addOrder('MESSAGE_ID', 'DESC')
			->addOrder('MSG_UID')
		;

		if ($withBindings)
		{
			$query
				->addSelect('MESSAGE_ACCESS.ENTITY_TYPE', 'BIND_ENTITY_TYPE')
				->addSelect('MESSAGE_ACCESS.ENTITY_ID', 'BIND_ENTITY_ID')
				->addSelect('BIND')
				->registerRuntimeField(
					'MESSAGE_ACCESS',
					new Reference(
						'MESSAGE_ACCESS',
						MessageAccessTable::class,
						[
							'=this.MAILBOX_ID' => 'ref.MAILBOX_ID',
							'=this.ID' => 'ref.MESSAGE_ID',
						],
					)
				)
			;

			$sqlHelper = Application::getConnection()->getSqlHelper();
			$query->registerRuntimeField(
				'BIND',
				new ExpressionField(
					'BIND',
					$sqlHelper->getConcatFunction('%s', "'-'", '%s'),
					[
						'MESSAGE_ACCESS.ENTITY_TYPE',
						'MESSAGE_ACCESS.ENTITY_ID',
					]
				)
			);

			if (Main\Loader::includeModule('crm'))
			{
				$query
					->addSelect('MESSAGE_ACCESS.CRM_ACTIVITY.OWNER_TYPE_ID', 'CRM_ACTIVITY_OWNER_TYPE_ID')
					->addSelect('MESSAGE_ACCESS.CRM_ACTIVITY.OWNER_ID', 'CRM_ACTIVITY_OWNER_ID')
					->addSelect('CRM_ACTIVITY_OWNER')
					->registerRuntimeField(
						'CRM_ACTIVITY_OWNER',
						new ORM\Fields\ExpressionField(
							'CRM_ACTIVITY_OWNER',
							$sqlHelper->getConcatFunction('%s', "'-'", '%s'),
							[
								'MESSAGE_ACCESS.CRM_ACTIVITY.OWNER_TYPE_ID',
								'MESSAGE_ACCESS.CRM_ACTIVITY.OWNER_ID',
							],
						)
					)
				;
			}
		}

		return $query;
	}

	/**
	 * @throws LoaderException
	 * @throws SystemException
	 * @throws ArgumentException
	 */
	public static function buildWebMessagesDetailsQuery(
		array $itemIds,
		array $filter
	): Query
	{
		$query = self::buildDefaultMessagesDetailsQuery($itemIds, $filter, false);

		$query
			->addSelect('MESSAGE_UID.IS_OLD', 'IS_OLD')
			->addSelect('MESSAGE_UID.DIR_MD5', 'DIR_MD5')
		;

		return $query;
	}

	/**
	 * @throws LoaderException
	 * @throws ArgumentException
	 * @throws SystemException
	 */
	public static function buildMobileMessagesDetailsQuery(
		array $itemIds,
		array $filter
	): Query
	{
		$query = self::buildDefaultMessagesDetailsQuery($itemIds, $filter);

		$query
			->addSelect('BODY')
			->addSelect('HEADER')
			->addSelect('MAILBOX_ID')
			->addSelect('MAILBOX.EMAIL', 'MAILBOX_EMAIL')
			->addSelect('MESSAGE_ACCESS.ENTITY_TYPE', 'BIND_ENTITY_TYPE')
			->addSelect('MESSAGE_ACCESS.ENTITY_ID', 'BIND_ENTITY_ID')
			->registerRuntimeField(
				new Reference(
					'MAILBOX',
					MailboxTable::class,
					[
						'=this.MAILBOX_ID' => 'ref.ID',
					],
					['join_type' => 'INNER'],
				)
			)
		;

		return $query;
	}

}
