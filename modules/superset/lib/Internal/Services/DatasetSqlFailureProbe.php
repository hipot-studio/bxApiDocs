<?php

namespace Bitrix\Superset\Internal\Services;

use Bitrix\Main\Result;
use Bitrix\Superset\Internal\HttpStatus;
use Bitrix\Superset\Internal\SqlLab\SqlLabErrorCode;
use Bitrix\Superset\Internal\Support\AbstractSupersetContext;
use Bitrix\Superset\Internal\Support\RequestRejection;
use Bitrix\Superset\Internal\Support\SqlReadOnlyClassifier;

final class DatasetSqlFailureProbe extends AbstractSupersetContext
{
	/** Call only after confirming that the failed write left no new source behind. */
	public function rejectQuery(string $sql, ?string $actAsLogin): ?Result
	{
		$sql = "SELECT * FROM (\n" . rtrim($sql, " \t\n\r\0\x0B;") . "\n) AS dataset_probe LIMIT 0";
		if (!(new SqlReadOnlyClassifier())->classify($sql)->isReadOnly)
		{
			return null;
		}

		try
		{
			$probe = (new SqlLabService($this->server, $this->connector))->execute($sql, 1, $actAsLogin);
		}
		catch (\Throwable)
		{
			return null;
		}
		$error = $probe->getError();
		$reason = $error?->getCustomData()['queryError'] ?? null;
		if ($error?->getCode() !== SqlLabErrorCode::INVALID_QUERY || !is_string($reason) || $reason === '')
		{
			return null;
		}

		return RequestRejection::create(
			$reason, HttpStatus::UNPROCESSABLE_ENTITY, $probe->getData()['sourceError'],
		);
	}
}
