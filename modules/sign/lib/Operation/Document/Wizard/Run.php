<?php

namespace Bitrix\Sign\Operation\Document\Wizard;

use Bitrix\Main;
use Bitrix\Sign\Contract;
use Bitrix\Sign\Internal\DocumentTable;
use Bitrix\Sign\Internal\MemberTable;
use Bitrix\Sign\Repository\Document\WizardOperationRepository;
use Bitrix\Sign\Service\HandOut\SourceSnapshotService;
use Bitrix\Sign\Service\Sign\Wizard\AcceptedDocumentGuard;
use Bitrix\Sign\Type\HandOut\DeliveryMethod;
use Bitrix\Sign\Type\Member\EntityType;
use Bitrix\Sign\Type\Member\Role;

final class Run implements Contract\Operation
{
	public const ERROR_INVALID_REQUEST = 'SIGN_WIZARD_REQUEST_INVALID';
	public const ERROR_REQUEST_CONFLICT = 'SIGN_WIZARD_REQUEST_CONFLICT';
	public const ERROR_RECIPIENTS_EMPTY = 'SIGN_WIZARD_RECIPIENTS_EMPTY';
	public const ERROR_COMPOSITION_CHANGED = 'SIGN_WIZARD_COMPOSITION_CHANGED';
	public const WARNING_HAND_OUT_EMPTY = 'SIGN_WIZARD_HAND_OUT_EMPTY';

	private ?\Closure $actualSignerResolver;
	private ?\Closure $documentAvailabilityChecker;

	/**
	 * @param list<int> $documentIds
	 * @param list<int> $signerIds
	 * @param list<int> $recipientIds
	 * @param list<DeliveryMethod> $deliveryMethods
	 */
	public function __construct(
		private readonly int $createdById,
		private readonly string $requestId,
		private readonly array $documentIds,
		private readonly array $signerIds,
		private readonly array $recipientIds,
		private readonly array $deliveryMethods,
		private readonly ?WizardOperationRepository $repository = null,
		private readonly ?AcceptedDocumentGuard $acceptedDocumentGuard = null,
		private readonly ?SourceSnapshotService $sourceSnapshotService = null,
		?callable $actualSignerResolver = null,
		?callable $documentAvailabilityChecker = null,
	)
	{
		$this->actualSignerResolver = $actualSignerResolver !== null
			? \Closure::fromCallable($actualSignerResolver)
			: null;
		$this->documentAvailabilityChecker = $documentAvailabilityChecker !== null
			? \Closure::fromCallable($documentAvailabilityChecker)
			: null;
	}

	public function launch(): Main\Result
	{
		$documentIds = $this->normalizeIds($this->documentIds, 100);
		$signerIds = $this->normalizeIds($this->signerIds, 1000);
		$recipientIds = $this->normalizeIds($this->recipientIds, 1000);
		$deliveryMethods = $this->normalizeDeliveryMethods($this->deliveryMethods);
		if (
			$this->createdById < 1
			|| !$this->isUuid($this->requestId)
			|| $documentIds === null
			|| $signerIds === null
			|| $recipientIds === null
			|| $documentIds === []
			|| $deliveryMethods === null
		)
		{
			return $this->error('Invalid wizard request', self::ERROR_INVALID_REQUEST);
		}

		$payloadHash = $this->makePayloadHash($documentIds, $signerIds, $recipientIds, $deliveryMethods);
		$repository = $this->repository ?? new WizardOperationRepository();
		$acceptedRequest = $this->resolveAcceptedRequest($repository, $payloadHash);
		if ($acceptedRequest !== null)
		{
			return $acceptedRequest;
		}
		$claimsResult = ($this->sourceSnapshotService ?? new SourceSnapshotService())->captureClaims(
			$documentIds,
			$this->createdById,
		);
		if (!$claimsResult->isSuccess())
		{
			return $this->resolveAcceptedRequest($repository, $payloadHash) ?? $claimsResult;
		}
		$claims = $claimsResult->getData()['claims'] ?? [];
		if (count($claims) !== count($documentIds))
		{
			return $this->resolveAcceptedRequest($repository, $payloadHash)
				?? $this->error('Wizard composition changed', self::ERROR_COMPOSITION_CHANGED);
		}

		$guard = $this->acceptedDocumentGuard ?? new AcceptedDocumentGuard();

		$result = $guard->withAcceptanceLocks(
			$documentIds,
			function() use ($repository, $documentIds, $signerIds, $recipientIds, $deliveryMethods, $payloadHash, $claims): Main\Result {
				$acceptedRequest = $this->resolveAcceptedRequest($repository, $payloadHash);
				if ($acceptedRequest !== null)
				{
					return $acceptedRequest;
				}

				if (!$this->documentsAreAvailable($documentIds))
				{
					return $this->error('Wizard composition changed', self::ERROR_COMPOSITION_CHANGED);
				}
				$claimsCheck = ($this->sourceSnapshotService ?? new SourceSnapshotService())->verifyClaims(
					$claims,
					$this->createdById,
				);
				if (!$claimsCheck->isSuccess())
				{
					return $this->error('Wizard composition changed', self::ERROR_COMPOSITION_CHANGED);
				}
				$actualSignerIds = $this->resolveActualSignerIds($documentIds);
				if ($actualSignerIds === null || $actualSignerIds !== $signerIds)
				{
					return $this->error('Wizard composition changed', self::ERROR_COMPOSITION_CHANGED);
				}
				$recipientIds = array_values(array_diff($recipientIds, $actualSignerIds));
				if ($signerIds === [] && $recipientIds === [])
				{
					return $this->error('Wizard recipient composition is empty', self::ERROR_RECIPIENTS_EMPTY);
				}
				if ($recipientIds !== [] && $deliveryMethods === [])
				{
					return $this->error('Invalid wizard request', self::ERROR_INVALID_REQUEST);
				}

				$fields = [
					'createdById' => $this->createdById,
					'requestId' => $this->requestId,
					'payloadHash' => $payloadHash,
					'signerIds' => $signerIds,
					'recipientIds' => $recipientIds,
					'status' => 'queued',
					'signingState' => $signerIds === [] ? 'skipped' : 'pending',
					'handOutState' => $recipientIds === [] ? 'skipped' : 'pending',
					'deliveryMethods' => array_map(static fn(DeliveryMethod $method): string => $method->value, $deliveryMethods),
					'contextHashes' => $claims,
				];
				$accept = $repository->accept($fields, $documentIds);
				if (!$accept->isSuccess())
				{
					return $accept;
				}
				$acceptedOperation = $accept->getData()['operation'];
				if (!hash_equals((string)$acceptedOperation['payloadHash'], $payloadHash))
				{
					return $this->error(
						'Wizard request payload conflicts with the accepted request',
						self::ERROR_REQUEST_CONFLICT,
					);
				}

				return (new Main\Result())->setData(self::makeResponse($acceptedOperation));
			},
		);
		if (!$result->isSuccess())
		{
			$acceptedRequest = $this->resolveAcceptedRequest($repository, $payloadHash);
			if ($acceptedRequest !== null)
			{
				return $acceptedRequest;
			}
		}

		return $result;
	}

	public static function makeResponse(array $operation): array
	{
		$signerIds = $operation['signerIds'] ?? [];
		$recipientIds = $operation['recipientIds'] ?? [];
		$documents = is_array($operation['documents'] ?? null) ? $operation['documents'] : [];
		$documentStates = array_column($documents, 'signingState');
		$allDocumentsSent = $documents === []
			? $operation['signingState'] === 'done'
			: array_diff($documentStates, ['done']) === [];
		$hasFailedDocument = $documents === []
			? $operation['signingState'] === 'error'
			: in_array('error', $documentStates, true);
		$signingErrors = array_values(array_filter(array_map(
			static fn(array $document): ?string => is_string($document['signingError'] ?? null)
				&& $document['signingError'] !== ''
					? $document['signingError']
					: null,
			$documents,
		)));
		if ($signingErrors === [] && is_string($operation['signingError'] ?? null))
		{
			$signingErrors[] = $operation['signingError'];
		}
		$warnings = $recipientIds === [] && $signerIds !== []
			? [['code' => self::WARNING_HAND_OUT_EMPTY, 'message' => '']]
			: [];

		return [
			'requestId' => (string)$operation['requestId'],
			'signing' => [
				'state' => (string)$operation['signingState'],
				'documentIds' => array_values($operation['documentIds'] ?? []),
				'recipientCount' => count($signerIds),
				'sentCount' => $allDocumentsSent ? count(array_unique($signerIds)) : 0,
				'failedCount' => $hasFailedDocument ? count(array_unique($signerIds)) : 0,
				'errors' => $signingErrors,
			],
			'handOut' => [
				'state' => (string)$operation['handOutState'],
				'operationId' => $operation['handOutId'] ?? null,
				'recipientCount' => count($recipientIds),
				'issuedCount' => 0,
				'deliveredCount' => 0,
				'failedCount' => $operation['handOutState'] === 'error' ? count($recipientIds) : 0,
				'errors' => isset($operation['handOutError']) ? [(string)$operation['handOutError']] : [],
			],
			'warnings' => $warnings,
		];
	}

	private function resolveActualSignerIds(array $documentIds): ?array
	{
		if ($this->actualSignerResolver !== null)
		{
			return $this->normalizeIds(($this->actualSignerResolver)($documentIds), 1000);
		}

		$rows = MemberTable::query()
			->setSelect(['DOCUMENT_ID', 'ENTITY_ID'])
			->whereIn('DOCUMENT_ID', $documentIds)
			->where('ENTITY_TYPE', EntityType::USER)
			->where('ROLE', Role::convertRoleToInt(Role::SIGNER))
			->addOrder('DOCUMENT_ID')
			->addOrder('ID')
			->fetchAll()
		;
		$byDocument = array_fill_keys($documentIds, []);
		foreach ($rows as $row)
		{
			$byDocument[(int)$row['DOCUMENT_ID']][] = (int)$row['ENTITY_ID'];
		}
		foreach ($byDocument as $ids)
		{
			if ($this->normalizeIds($ids, 1000) !== $this->normalizeIds($this->signerIds, 1000))
			{
				return null;
			}
		}

		return $this->normalizeIds($this->signerIds, 1000);
	}

	private function documentsAreAvailable(array $documentIds): bool
	{
		if ($this->documentAvailabilityChecker !== null)
		{
			return (bool)($this->documentAvailabilityChecker)($documentIds);
		}

		return (int)DocumentTable::query()
			->whereIn('ID', $documentIds)
			->queryCountTotal() === count($documentIds)
		;
	}

	private function makePayloadHash(array $documentIds, array $signerIds, array $recipientIds, array $deliveryMethods): string
	{
		return hash('sha256', Main\Web\Json::encode([
			'documentIds' => $documentIds,
			'signerIds' => $signerIds,
			'recipientIds' => $recipientIds,
			'deliveryMethods' => array_map(static fn(DeliveryMethod $method): string => $method->value, $deliveryMethods),
		]));
	}

	private function resolveAcceptedRequest(
		WizardOperationRepository $repository,
		string $payloadHash,
	): ?Main\Result
	{
		$existing = $repository->findByAuthorAndRequestId($this->createdById, $this->requestId);
		if ($existing === null)
		{
			return null;
		}

		return hash_equals((string)$existing['payloadHash'], $payloadHash)
			? (new Main\Result())->setData(self::makeResponse($existing))
			: $this->error(
				'Wizard request payload conflicts with the accepted request',
				self::ERROR_REQUEST_CONFLICT,
			);
	}

	private function normalizeIds(array $ids, int $limit): ?array
	{
		if (!array_is_list($ids) || count($ids) > $limit)
		{
			return null;
		}
		$normalized = [];
		foreach ($ids as $id)
		{
			if (!is_int($id) || $id < 1)
			{
				return null;
			}
			$normalized[$id] = $id;
		}
		$ids = array_values($normalized);
		sort($ids, SORT_NUMERIC);

		return $ids;
	}

	private function normalizeDeliveryMethods(array $methods): ?array
	{
		$normalized = [];
		foreach ($methods as $method)
		{
			if ($method !== DeliveryMethod::Chat)
			{
				return null;
			}
			$normalized[$method->value] = $method;
		}
		ksort($normalized, SORT_STRING);

		return array_values($normalized);
	}

	private function isUuid(string $value): bool
	{
		return (bool)preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[1-5][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/Di', $value);
	}

	private function error(string $message, string $code): Main\Result
	{
		return (new Main\Result())->addError(new Main\Error($message, $code));
	}
}
