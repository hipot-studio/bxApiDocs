<?php

namespace Bitrix\Sign\Operation\HandOut;

use Bitrix\Main;
use Bitrix\Sign\Contract;
use Bitrix\Sign\Internal\DocumentTable;
use Bitrix\Sign\Internal\MemberTable;
use Bitrix\Sign\Item\HandOut\HandOut;
use Bitrix\Sign\Item\HandOut\Source;
use Bitrix\Sign\Repository\Document\WizardOperationRepository;
use Bitrix\Sign\Repository\HandOut\SourceRepository;
use Bitrix\Sign\Service\Container;
use Bitrix\Sign\Service\HandOut\SourceSnapshotService;
use Bitrix\Sign\Type\DateTime;
use Bitrix\Sign\Type\HandOut\DeliveryMethod;
use Bitrix\Sign\Type\Member\EntityType;
use Bitrix\Sign\Type\Member\Role;

/**
 * One press of the hand-out button: the recipients already expanded from the selector turn into an
 * operation whose positions wait for their copies. Nothing is built here - the operation is only
 * written, so that a hand-out to a whole department does not have to fit into the request (AC-037).
 *
 * The composition never grows afterwards: the service document of a template is configured with the
 * members of every position at once, so a recipient added later would get no copy.
 */
class Run implements Contract\Operation
{
	public const ERROR_NO_RECIPIENTS = 'SIGN_HAND_OUT_RECIPIENTS_EMPTY';
	public const ERROR_NO_TEMPLATES = 'SIGN_HAND_OUT_TEMPLATES_EMPTY';
	public const ERROR_NO_DOCUMENTS = 'SIGN_HAND_OUT_DOCUMENTS_EMPTY';
	public const ERROR_MIXED_SOURCES = 'SIGN_HAND_OUT_SOURCE_CONTEXT_AMBIGUOUS';
	public const ERROR_INVALID_WIZARD_OPERATION = 'SIGN_HAND_OUT_WIZARD_OPERATION_INVALID';
	public const ERROR_NO_DELIVERY = 'SIGN_HAND_OUT_DELIVERY_EMPTY';

	/**
	 * @param list<int> $templateIds templates every recipient gets a copy of
	 * @param list<int> $recipientIds employees the documents are handed out to
	 * @param list<DeliveryMethod> $deliveryMethods
	 */
	public function __construct(
		private readonly int $createdById,
		private readonly array $templateIds,
		private readonly array $recipientIds,
		private readonly array $deliveryMethods,
		private readonly array $documentIds = [],
		private readonly ?int $wizardOperationId = null,
	)
	{
	}

	/**
	 * @return Main\Result data: `operationId`, `recipientCount`, `documentCount`
	 */
	public function launch(): Main\Result
	{
		$result = new Main\Result();
		if ($this->createdById < 1)
		{
			return $result->addError(new Main\Error('Hand-out has no author'));
		}

		$templateIds = $this->normalizeIds($this->templateIds);
		$documentIds = $this->normalizeIds($this->documentIds);
		if ($templateIds !== [] && $documentIds !== [])
		{
			return $result->addError(new Main\Error('Hand-out source is ambiguous', self::ERROR_MIXED_SOURCES));
		}
		if ($templateIds === [] && $documentIds === [])
		{
			$errorCode = $this->wizardOperationId === null ? self::ERROR_NO_TEMPLATES : self::ERROR_NO_DOCUMENTS;

			return $result->addError(new Main\Error('No documents to hand out', $errorCode));
		}

		$recipientIds = $this->normalizeIds($this->recipientIds);
		$sources = [];
		$snapshotService = null;
		if ($documentIds !== [])
		{
			$wizardOperation = $this->getWizardOperationRepository()->findById((int)$this->wizardOperationId);
			if (!$this->matchesWizardOperation($wizardOperation, $documentIds, $recipientIds))
			{
				return $result->addError(new Main\Error(
					'Wizard operation does not own current documents',
					self::ERROR_INVALID_WIZARD_OPERATION,
				));
			}

			$snapshotService = $this->getSourceSnapshotService();
			$snapshotResult = $snapshotService->capture($documentIds, $this->createdById);
			if (!$snapshotResult->isSuccess())
			{
				return $result->addErrors($snapshotResult->getErrors());
			}
			$sources = array_values(array_filter(
				$snapshotResult->getData()['sources'] ?? [],
				static fn(mixed $source): bool => $source instanceof Source,
			));
			if (count($sources) !== count($documentIds))
			{
				$snapshotService->release($sources);

				return $result->addError(new Main\Error('Current document snapshots are incomplete'));
			}
		}
		if ($recipientIds === [])
		{
			$snapshotService?->release($sources);

			return $result->addError(new Main\Error('No recipients to hand out to', self::ERROR_NO_RECIPIENTS));
		}

		$deliveryMethods = $this->normalizeDeliveryMethods();
		if ($deliveryMethods === [])
		{
			$snapshotService?->release($sources);

			return $result->addError(new Main\Error('No delivery method chosen', self::ERROR_NO_DELIVERY));
		}

		if ($templateIds !== [])
		{
			$snapshotService = $this->getSourceSnapshotService();
			$snapshotResult = $snapshotService->captureTemplates($templateIds, $this->createdById);
			if (!$snapshotResult->isSuccess())
			{
				return $result->addErrors($snapshotResult->getErrors());
			}
			$sources = array_values(array_filter(
				$snapshotResult->getData()['sources'] ?? [],
				static fn(mixed $source): bool => $source instanceof Source,
			));
			if (count($sources) !== count($templateIds))
			{
				$snapshotService->release($sources);

				return $result->addError(new Main\Error('Hand-out template fillings are incomplete'));
			}
		}

		try
		{
			$handOut = $this->createHandOut($templateIds, $documentIds, $recipientIds, $deliveryMethods);
		}
		catch (\Throwable $exception)
		{
			$snapshotService?->release($sources);

			throw $exception;
		}
		$addResult = $this->add($handOut, $recipientIds, $sources, $snapshotService, $documentIds);
		if (!$addResult->isSuccess())
		{
			return $result->addErrors($addResult->getErrors());
		}

		return $result->setData([
			'operationId' => $handOut->getId(),
			'recipientCount' => $handOut->recipientCount,
			'documentCount' => $handOut->documentCount,
		]);
	}

	/**
	 * @param list<int> $templateIds
	 * @param list<int> $recipientIds
	 * @param list<DeliveryMethod> $deliveryMethods
	 */
	private function createHandOut(
		array $templateIds,
		array $documentIds,
		array $recipientIds,
		array $deliveryMethods,
	): HandOut
	{
		// one copy per pair of a recipient and a template: that is what the queue spends its passes on,
		// so the waiting term of the operation is counted from it and not from the number of recipients
		$documentCount = count($recipientIds) * count($templateIds !== [] ? $templateIds : $documentIds);
		$queuedAt = new DateTime();
		$waitingTerm = Container::instance()->getHandOutQueueService()->getWaitingTermSeconds($documentCount);

		return new HandOut(
			createdById: $this->createdById,
			templateIds: $templateIds,
			deliveryMethods: $deliveryMethods,
			recipientCount: count($recipientIds),
			documentCount: $documentCount,
			queuedAt: $queuedAt,
			expiresAt: $queuedAt->withAddSeconds($waitingTerm),
			documentIds: $documentIds,
			wizardOperationId: $documentIds === [] ? null : $this->wizardOperationId,
		);
	}

	/**
	 * The operation and its positions are written inside one transaction: an operation without positions
	 * would wait for copies nobody is going to build, and positions without an operation would hand out
	 * documents nobody asked for. The repository opens no transaction of its own, so this is the only
	 * boundary.
	 *
	 * @param list<int> $recipientIds
	 */
	private function add(
		HandOut $handOut,
		array $recipientIds,
		array $sources,
		?SourceSnapshotService $snapshotService,
		array $documentIds,
	): Main\Result
	{
		$connection = Main\Application::getConnection();
		$releaseAfterCommit = false;
		$transactionStarted = false;
		try
		{
			$connection->startTransaction();
			$transactionStarted = true;
			if ($documentIds !== [])
			{
				$this->lockSourceDocumentIds($documentIds);
				$actualSigners = array_fill_keys($this->lockActualSignerIds($documentIds), true);
				$recipientIds = array_values(array_filter(
					$recipientIds,
					static fn(int $recipientId): bool => !isset($actualSigners[$recipientId]),
				));
				if ($recipientIds === [])
				{
					$addResult = (new Main\Result())->addError(new Main\Error(
						'No recipients to hand out to',
						self::ERROR_NO_RECIPIENTS,
					));
				}
				else
				{
					$handOut->recipientCount = count($recipientIds);
					$handOut->documentCount = count($recipientIds) * count($documentIds);
				}
			}

			$addResult ??= Container::instance()->getHandOutRepository()->add($handOut, $recipientIds);
			if ($addResult->isSuccess() && $sources !== [])
			{
				$sourceRepository = $this->getSourceRepository();
				if ($sourceRepository->listByHandOutId($handOut->getId()) === [])
				{
					$verifyResult = $documentIds === []
						? $snapshotService?->verifyTemplates($sources)
						: $snapshotService?->verifyCurrent($sources, true);
					$verifyResult ??= new Main\Result();
					if (!$verifyResult->isSuccess())
					{
						$addResult->addErrors($verifyResult->getErrors());
					}
					else
					{
						foreach ($sources as $source)
						{
							$source->handOutId = $handOut->getId();
							$sourceResult = $sourceRepository->add($source);
							if (!$sourceResult->isSuccess())
							{
								$addResult->addErrors($sourceResult->getErrors());

								break;
							}
						}
					}
				}
				else
				{
					$releaseAfterCommit = true;
				}
			}
			if (!$addResult->isSuccess())
			{
				$transactionStarted = false;
				$connection->rollbackTransaction();
				$snapshotService?->release($sources);

				return $addResult;
			}

			$connection->commitTransaction();
			$transactionStarted = false;
		}
		catch (\Throwable $exception)
		{
			try
			{
				if ($transactionStarted)
				{
					$connection->rollbackTransaction();
				}
			}
			finally
			{
				$snapshotService?->release($sources);
			}

			throw $exception;
		}

		if ($releaseAfterCommit)
		{
			$snapshotService?->release($sources);
		}

		return $addResult;
	}

	private function matchesWizardOperation(?array $operation, array $documentIds, array $recipientIds): bool
	{
		return $this->wizardOperationId !== null
			&& $this->wizardOperationId > 0
			&& $operation !== null
			&& (int)($operation['id'] ?? 0) === $this->wizardOperationId
			&& (int)($operation['createdById'] ?? 0) === $this->createdById
			&& $this->normalizeIds($operation['documentIds'] ?? []) === $documentIds
			&& $this->normalizeIds($operation['recipientIds'] ?? []) === $recipientIds;
	}

	/**
	 * @param list<int> $documentIds
	 */
	protected function lockSourceDocumentIds(array $documentIds): void
	{
		sort($documentIds, SORT_NUMERIC);
		$connection = DocumentTable::getEntity()->getConnection();
		$sqlHelper = $connection->getSqlHelper();
		$connection->query(
			'SELECT ' . $sqlHelper->quote('ID')
			. ' FROM ' . $sqlHelper->quote(DocumentTable::getTableName())
			. ' WHERE ' . $sqlHelper->quote('ID') . ' IN (' . implode(',', $documentIds) . ')'
			. ' ORDER BY ' . $sqlHelper->quote('ID')
			. ' FOR UPDATE',
		)->fetchAll();
	}

	/**
	 * The ordered locking read is part of the acceptance transaction. It closes the gap between preview
	 * and run without taking the long source capture into the transaction.
	 *
	 * @param list<int> $documentIds
	 * @return list<int>
	 */
	protected function lockActualSignerIds(array $documentIds): array
	{
		sort($documentIds, SORT_NUMERIC);
		$connection = MemberTable::getEntity()->getConnection();
		$sqlHelper = $connection->getSqlHelper();
		$table = $sqlHelper->quote(MemberTable::getTableName());
		$documentColumn = $sqlHelper->quote('DOCUMENT_ID');
		$idColumn = $sqlHelper->quote('ID');
		$entityIdColumn = $sqlHelper->quote('ENTITY_ID');
		$entityTypeColumn = $sqlHelper->quote('ENTITY_TYPE');
		$roleColumn = $sqlHelper->quote('ROLE');
		$rows = $connection->query(
			"SELECT {$entityIdColumn} FROM {$table}"
			. " WHERE {$documentColumn} IN (" . implode(',', $documentIds) . ')'
			. " AND {$entityTypeColumn} = '" . $sqlHelper->forSql(EntityType::USER) . "'"
			. " AND {$roleColumn} = " . Role::convertRoleToInt(Role::SIGNER)
			. " ORDER BY {$documentColumn}, {$idColumn} FOR UPDATE",
		)->fetchAll();

		return $this->normalizeIds(array_column($rows, 'ENTITY_ID'));
	}

	protected function getSourceSnapshotService(): SourceSnapshotService
	{
		return new SourceSnapshotService();
	}

	protected function getWizardOperationRepository(): WizardOperationRepository
	{
		return new WizardOperationRepository();
	}

	protected function getSourceRepository(): SourceRepository
	{
		return new SourceRepository();
	}

	/**
	 * @param array $ids
	 *
	 * @return list<int>
	 */
	private function normalizeIds(array $ids): array
	{
		$normalized = [];
		foreach ($ids as $id)
		{
			$id = (int)$id;
			if ($id > 0)
			{
				$normalized[$id] = $id;
			}
		}

		return array_values($normalized);
	}

	/**
	 * @return list<DeliveryMethod>
	 */
	private function normalizeDeliveryMethods(): array
	{
		$methods = [];
		foreach ($this->deliveryMethods as $method)
		{
			if ($method instanceof DeliveryMethod)
			{
				$methods[$method->value] = $method;
			}
		}

		return array_values($methods);
	}
}
