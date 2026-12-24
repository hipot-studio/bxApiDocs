<?php

namespace Bitrix\BIConnector\ExternalSource\Source;

use Bitrix\BIConnector\ExternalSource\Internal\ExternalSourceSettingsCollection;
use Bitrix\Main;

abstract class Base
{
	protected int $id;
	protected bool $readErrorsThrown = false;

	/**
	 * @param int $id source id
	 */
	public function __construct(int $id)
	{
		$this->id = $id;
	}

	/**
	 * A caller that must tell a failed read from an empty table gets the read error;
	 * the interface preview keeps showing an empty table.
	 */
	public function throwReadErrors(): static
	{
		$this->readErrorsThrown = true;

		return $this;
	}

	/**
	 * Connects to external source
	 */
	abstract public function connect(ExternalSourceSettingsCollection $settings): Main\Result;

	/**
	 * @return array
	 */
	abstract public function getEntityList(?string $searchString = null): Main\Result;

	/**
	 * @param string $entityName
	 * @return array
	 */
	abstract public function getDescription(string $entityName): array;

	/**
	 * @param string $entityName
	 * @param int $n
	 * @param array $fields
	 * @return array
	 */
	abstract public function getFirstNData(string $entityName, int $n, array $fields = []): array;
}
