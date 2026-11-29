<?php

namespace Bitrix\BIConnector\DataSourceConnector;

use Bitrix\BIConnector\DataSourceConnector\Rls\RlsMasker;

final class ConnectorDto
{
	public function __construct(
		public readonly array $schema,
		public readonly string $query,
		public readonly array $queryRowCallbacks,
		public readonly array $filter,
		public readonly bool $filtersApplied,
		public readonly array $shadowFields,
		public readonly bool $aggregationApplied = false,
		/** SHA-256 of the canonical form of the received aggregation block; null when there was none. */
		public readonly ?string $aggregationFingerprint = null,
		/** SHA-256 of the canonical form of the WHERE that actually compiled (design §5.11.3). */
		public readonly ?string $whereFingerprint = null,
		/**
		 * Names of the dataset fields the query touched, as the usage log should name them.
		 *
		 * The answer of a delegated aggregation is described by protocol aliases, and an alias says
		 * nothing to a person reading the usage statistics. The field names travel here instead. Empty
		 * means the schema already names the fields, which is the case on the raw path.
		 *
		 * @var string[]
		 */
		public readonly array $usageStatFields = [],
		/**
		 * The condition on the rows in the shape of the filter of the client, for the query journal; null without one.
		 *
		 * @var list<array>|null
		 */
		public readonly ?array $rlsLogFilter = null,
		/** Hides the condition on the rows in the SQL and the error texts; null without one. */
		public readonly ?RlsMasker $rlsMasker = null,
		/** The condition on the rows as a group of the filter of the source, for the connectors that send one. */
		public readonly ?array $rlsFilter = null,
		/** The condition on the rows leaves nothing to read, so the source is not asked at all. */
		public readonly bool $rlsEmpty = false,
	)
	{
	}

	/**
	 * @return array
	 */
	public function getColumns(): array
	{
		return array_column($this->schema, 'ID');
	}


	/**
	 * @param string $code
	 * @return mixed
	 */
	public function getFilterValue(string $code): mixed
	{
		return $this->filter[$code] ?? null;
	}
}
