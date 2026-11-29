<?php

namespace Bitrix\Sign\Service\B2e\GoskeyReplacement;

use Bitrix\Main\Application;
use Bitrix\Main\DB\Connection;
use Bitrix\Main\DB\TransactionException;
use Bitrix\Main\Result;
use Bitrix\Sign\Debug\Logger;
use Bitrix\Sign\Item\Document;
use Bitrix\Sign\Repository\DocumentRepository;
use Bitrix\Sign\Repository\MemberRepository;
use Bitrix\Sign\Repository\RequiredFieldRepository;
use Bitrix\Sign\Service\Container;
use Bitrix\Sign\Service\Sign\LegalLogService;
use Bitrix\Sign\Type\B2e\GoskeyReplacementStage;
use Bitrix\Sign\Type\ProviderCode;
use Throwable;

/**
 * One page of template carriers of an already opened company, against that company's replacement map.
 */
final class CompanyReplacementService
{
	public const PAGE_SIZE = 50;

	public function __construct(
		private readonly DocumentRepository $documentRepository,
		private readonly MemberRepository $memberRepository,
		private readonly RequiredFieldRepository $requiredFieldRepository,
		private readonly LegalLogService $legalLogService,
	)
	{
	}

	/**
	 * @param array<string, array{uid: string, code: string}> $replacements
	 */
	public function processPage(int $companyId, int $afterId, array $replacements): Result
	{
		$carriers = $this->documentRepository->listTemplateCarriersOnGoskeyByCompany(
			$companyId,
			$afterId,
			self::PAGE_SIZE,
		);

		$lastId = $afterId;
		$replacedCount = 0;
		$keptCount = 0;
		$failures = [];

		foreach ($carriers as $carrier)
		{
			$documentId = (int)$carrier['ID'];
			$documentUid = (string)($carrier['UID'] ?? '');
			$lastId = $documentId;
			$expectedCompanyUid = (string)($carrier['COMPANY_UID'] ?? '');
			$target = $replacements[$expectedCompanyUid] ?? null;
			if ($target === null)
			{
				$keptCount++;

				continue;
			}

			$this->logCarrierDecision($documentId, $expectedCompanyUid, $target);

			$outcome = $this->replaceCarrier($documentId, $documentUid, $companyId, $expectedCompanyUid, $target);
			if ($outcome !== null)
			{
				$failures[] = $outcome;

				continue;
			}

			$this->logReplacement(
				$documentId,
				$documentUid,
				$expectedCompanyUid,
				$target['uid'],
				$target['code'],
			);
			$this->logJournalEntry(
				$documentId,
				$target['code'],
				$target['code'] !== ProviderCode::GOS_KEY_LITE,
			);
			$replacedCount++;
		}

		$this->logPageSummary($companyId, count($carriers), $replacedCount, $keptCount, count($failures));

		$result = new Result();
		$result->setData([
			'lastId' => $lastId,
			'fetchedCount' => count($carriers),
			'replacedCount' => $replacedCount,
			'failures' => $failures,
		]);

		return $result;
	}

	/**
	 * Only a carrier that has a target is named: a page holds up to PAGE_SIZE carriers, and the
	 * ones that keep their connection are counted in the page summary instead. The record stands
	 * before the conditional write, which may still refuse it, so it names the target rather than
	 * claiming the move; the move itself is confirmed by the journal stage.
	 *
	 * @param array{uid: string, code: string} $target
	 */
	private function logCarrierDecision(int $documentId, string $companyUid, array $target): void
	{
		$this->getLogger()->debug(
			'[{stage}] Goskey replacement: document {documentId} on connection {fromCompanyUid},'
			. ' target {toCompanyUid} ({providerCode})',
			[
				'stage' => GoskeyReplacementStage::Replacement->value,
				'documentId' => $documentId,
				'fromCompanyUid' => $companyUid,
				'toCompanyUid' => $target['uid'],
				'providerCode' => $target['code'],
			],
		);
	}

	private function logPageSummary(
		int $companyId,
		int $fetched,
		int $replaced,
		int $kept,
		int $failed,
	): void
	{
		$this->getLogger()->debug(
			'[{stage}] Goskey replacement: company {companyId} page done, carriers {fetched},'
			. ' replaced {replaced}, kept {kept}, failed {failed}',
			[
				'stage' => GoskeyReplacementStage::Replacement->value,
				'companyId' => $companyId,
				'fetched' => $fetched,
				'replaced' => $replaced,
				'kept' => $kept,
				'failed' => $failed,
			],
		);
	}

	private function logJournalEntry(int $documentId, string $providerCode, bool $signingMethodCleared): void
	{
		$this->getLogger()->debug(
			'[{stage}] Goskey replacement: document {documentId} journalled ({providerCode}),'
			. ' signing method cleared {signingMethodCleared}',
			[
				'stage' => GoskeyReplacementStage::Journal->value,
				'documentId' => $documentId,
				'providerCode' => $providerCode,
				'signingMethodCleared' => $signingMethodCleared,
			],
		);
	}

	/**
	 * The write and the cleanup of one carrier go in one transaction: a carrier that moved must be
	 * a carrier whose required fields and signing method are gone. A half-done replacement would
	 * never be repaired: the next pass sees the carrier on a live connection and passes it by.
	 *
	 * @param array{uid: string, code: string} $target
	 * @return string|null the failure to name, or null when the carrier moved
	 */
	private function replaceCarrier(
		int $documentId,
		string $documentUid,
		int $companyId,
		string $expectedCompanyUid,
		array $target,
	): ?string
	{
		$connection = Application::getConnection();
		$connection->startTransaction();

		try
		{
			$failure = $this->writeAndClean($documentId, $documentUid, $companyId, $expectedCompanyUid, $target);
		}
		catch (Throwable $exception)
		{
			$this->rollback($connection);

			return $this->describeCleanupFailure($documentId) . ': ' . $exception->getMessage();
		}

		if ($failure !== null)
		{
			$this->rollback($connection);

			return $failure;
		}

		// The commit stands outside the try on purpose: once it has started, the transaction is
		// no longer ours to roll back. A second rollback would take the transaction counter of the
		// connection below zero and break every transaction of this process, ours and other
		// agents' alike. A failing commit ends the page instead, one company at a time.
		$connection->commitTransaction();

		return null;
	}

	/**
	 * The work of one carrier inside the open transaction.
	 *
	 * @param array{uid: string, code: string} $target
	 * @return string|null the failure to name, or null when everything went through
	 */
	private function writeAndClean(
		int $documentId,
		string $documentUid,
		int $companyId,
		string $expectedCompanyUid,
		array $target,
	): ?string
	{
		$written = $this->documentRepository->replaceGoskeyConnectionForCarrier(
			$documentId,
			$companyId,
			$expectedCompanyUid,
			$target['uid'],
			$target['code'],
		);
		if (!$written)
		{
			return $this->describeWriteFailure($documentId);
		}

		$fieldsResult = $this->requiredFieldRepository->deleteAllByDocumentId($documentId);
		$methodResult = new Result();
		if ($target['code'] !== ProviderCode::GOS_KEY_LITE)
		{
			$methodResult = $this->memberRepository->clearSigningMethodForAssignees($documentId);
		}
		if (!$fieldsResult->isSuccess() || !$methodResult->isSuccess())
		{
			return $this->describeCleanupFailure($documentId);
		}

		// The record names the document by id and uid only, and the carrier row already holds both:
		// the conditional write has just matched that row, so it is not read again.
		$this->legalLogService->registerTemplateGoskeyConnectionReplaced(
			new Document(id: $documentId, uid: $documentUid),
			$expectedCompanyUid,
			$target['uid'],
			$target['code'],
		);

		return null;
	}

	/**
	 * Inside another transaction the kernel rolls back to its savepoint and only then reports the
	 * nesting by an exception: the carrier is already back where it was, so the pass goes on to the
	 * next one instead of dying on a report. Any other transaction error means the bookkeeping of
	 * the connection is broken, and hiding it would break the rest of the process silently.
	 */
	private function rollback(Connection $connection): void
	{
		try
		{
			$connection->rollbackTransaction();
		}
		catch (TransactionException $exception)
		{
			if (!str_contains($exception->getMessage(), 'Nested rollbacks'))
			{
				throw $exception;
			}
		}
	}

	private function describeWriteFailure(int $documentId): string
	{
		return 'document ' . $documentId . ': conditional write refused';
	}

	private function describeCleanupFailure(int $documentId): string
	{
		return 'document ' . $documentId . ': post-write cleanup refused';
	}

	private function logReplacement(
		int $documentId,
		string $documentUid,
		string $fromCompanyUid,
		string $toCompanyUid,
		string $providerCode,
	): void
	{
		$this->getLogger()->info(
			'[{stage}] Goskey connection replaced for document {documentId} ({documentUid}):'
			. ' {fromCompanyUid} -> {toCompanyUid} ({providerCode})',
			[
				'stage' => GoskeyReplacementStage::Journal->value,
				'documentId' => $documentId,
				'documentUid' => $documentUid,
				'fromCompanyUid' => $fromCompanyUid,
				'toCompanyUid' => $toCompanyUid,
				'providerCode' => $providerCode,
			],
		);
	}

	private function getLogger(): Logger
	{
		return Container::instance()->getLogger('Agent');
	}
}
