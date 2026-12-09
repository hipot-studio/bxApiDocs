<?php

declare(strict_types=1);

namespace Bitrix\Vibecodeconnector\Internal\Service\Catalog\Delete;

final class CatalogApplicationDeleteClassifier
{
	private const OUTCOME_COMPLETE = 'complete';
	private const OUTCOME_PARTIAL = 'partial';
	private const OUTCOME_ALREADY_DELETED = 'already_deleted';

	private const ERROR_GROUPS = [
		'AUTH_REQUIRED' => CatalogApplicationDeleteGroup::AccessDenied,
		'FORBIDDEN' => CatalogApplicationDeleteGroup::AccessDenied,
		'APPLICATION_OP_IN_PROGRESS' => CatalogApplicationDeleteGroup::Temporary,
		'GALAXY_HOST_UNREACHABLE' => CatalogApplicationDeleteGroup::Temporary,
		'GALAXY_APP_BUSY' => CatalogApplicationDeleteGroup::Temporary,
		'GALAXY_APP_NOT_FOUND' => CatalogApplicationDeleteGroup::Temporary,
		'RESULT_UNKNOWN' => CatalogApplicationDeleteGroup::Unknown,
		'APPLICATION_SERVER_DELETE_FAILED' => CatalogApplicationDeleteGroup::Unknown,
		'DELETE_FAILED' => CatalogApplicationDeleteGroup::Unknown,
		'INTERNAL_ERROR' => CatalogApplicationDeleteGroup::Unknown,
	];

	private const FACT_FLAGS = [
		'application_deleted',
		'server_deleted',
		'keys_revoked',
		'catalog_delete_queued',
	];

	public function classify(
		CatalogApplicationDeleteReply $reply,
		int $catalogItemId,
	): CatalogApplicationDeleteDecision
	{
		if ($reply->isSuccess())
		{
			return $this->classifySuccess($reply->getData(), $catalogItemId);
		}

		if ($reply->isError())
		{
			return $this->classifyError($reply->getErrorCodes());
		}

		return $this->unknown();
	}

	private function classifySuccess(array $data, int $catalogItemId): CatalogApplicationDeleteDecision
	{
		if (($data['catalog_item_id'] ?? null) !== $catalogItemId)
		{
			return $this->unknown();
		}

		$outcome = $data['outcome'] ?? null;
		if ($outcome === self::OUTCOME_ALREADY_DELETED)
		{
			return new CatalogApplicationDeleteDecision(CatalogApplicationDeleteGroup::AlreadyDeleted, true);
		}

		$isFactOutcome = $outcome === self::OUTCOME_COMPLETE || $outcome === self::OUTCOME_PARTIAL;
		if (!$isFactOutcome || !$this->hasAllBooleanFacts($data))
		{
			return $this->unknown();
		}

		$allFactsConfirmed = !in_array(false, array_intersect_key($data, array_flip(self::FACT_FLAGS)), true);
		$isComplete = $outcome === self::OUTCOME_COMPLETE && $allFactsConfirmed;

		return new CatalogApplicationDeleteDecision(
			$isComplete ? CatalogApplicationDeleteGroup::Complete : CatalogApplicationDeleteGroup::Partial,
			$data['application_deleted'] && $data['server_deleted'],
			$data['keys_revoked'],
		);
	}

	private function hasAllBooleanFacts(array $data): bool
	{
		foreach (self::FACT_FLAGS as $flag)
		{
			if (!is_bool($data[$flag] ?? null))
			{
				return false;
			}
		}

		return true;
	}

	/**
	 * @param list<string> $errorCodes
	 */
	private function classifyError(array $errorCodes): CatalogApplicationDeleteDecision
	{
		$code = $errorCodes[0] ?? null;

		return new CatalogApplicationDeleteDecision(
			self::ERROR_GROUPS[$code] ?? CatalogApplicationDeleteGroup::Failed,
			false,
			vibecodeCode: $code,
		);
	}

	private function unknown(): CatalogApplicationDeleteDecision
	{
		return new CatalogApplicationDeleteDecision(CatalogApplicationDeleteGroup::Unknown, false);
	}
}
