<?php

namespace Bitrix\BIConnector\DataSourceConnector\Rls;

/**
 * The condition on the rows could not be applied to the reading of a table.
 */
final class RlsApplyException extends \RuntimeException
{
	/**
	 * @param string $reason One of RlsScope::REASON_*.
	 */
	public function __construct(private readonly string $reason)
	{
		parent::__construct($reason);
	}

	public function getReason(): string
	{
		return $this->reason;
	}
}
