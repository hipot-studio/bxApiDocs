<?php

namespace Bitrix\BIConnector\Infrastructure\Rest\Exception\Builder;

use Bitrix\BIConnector\Internal\Operation\Builder\Dataset\WriteDatasetOperations;
use Bitrix\BIConnector\Internal\Operation\Builder\FailureCode;

/**
 * The dashboard cannot be used right now: it is still loading, has failed or is not synced with Superset yet.
 * A query SQL Lab could not run in time or at all names its reason, `sql_timeout` or `sql_unavailable`.
 *
 * BI Builder switched off on the portal plan is FailureCode::FeatureDisabled, not this conflict.
 */
class ReportUnavailableException extends BuilderRestException
{
	protected const STATUS = \CRestServer::STATUS_CONFLICT;

	public function getFailureCode(): FailureCode
	{
		return FailureCode::Unavailable;
	}

	protected function getLocalMessage(string $languageCode): string
	{
		$data = $this->getData();
		if (($data['reason'] ?? null) === WriteDatasetOperations::TABLE_UNAVAILABLE_REASON)
		{
			$message = WriteDatasetOperations::unavailableTableMessage($data['tableName']);

			return $message->localize($languageCode) ?? $message->localize('ru') ?? parent::getLocalMessage($languageCode);
		}

		return parent::getLocalMessage($languageCode);
	}

	protected function getMessagePhraseCode(): string
	{
		return match ($this->getData()['reason'] ?? null) {
			'write_unknown' => 'BICONNECTOR_REST_BUILDER_EXCEPTION_LAYOUT_WRITE_UNKNOWN',
			'sql_timeout' => 'BICONNECTOR_REST_BUILDER_EXCEPTION_SQL_TIMEOUT',
			'sql_unavailable' => 'BICONNECTOR_REST_BUILDER_EXCEPTION_SQL_UNAVAILABLE',
			default => 'BICONNECTOR_REST_BUILDER_EXCEPTION_REPORT_UNAVAILABLE',
		};
	}
}
