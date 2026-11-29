<?php

namespace Bitrix\Sign\Service\HandOut;

use Bitrix\Main;
use Bitrix\Main\ORM\Query\Query;
use Bitrix\Sign\Item;
use Bitrix\Sign\Item\Document\CreationSource;
use Bitrix\Sign\Item\HandOut\HandOut;
use Bitrix\Sign\Item\HandOut\Source;
use Bitrix\Sign\Operation;
use Bitrix\Sign\Repository\DocumentRepository;
use Bitrix\Sign\Repository\HandOut\SourceRepository;
use Bitrix\Sign\Repository\MemberRepository;
use Bitrix\Sign\Service;
use Bitrix\Sign\Type\Document\CreationSourceType;
use Bitrix\Sign\Type\DocumentStatus;
use Bitrix\Sign\Type\Member\EntityType;

/**
 * Service documents of a hand-out and the members standing for their recipients.
 *
 * One document per pair of the operation and the template, reused by every position of that operation:
 * the substitution layer of the signing service keeps the values of one member apart from another, so
 * forty employees and five templates give five documents and not two hundred. The document is found
 * back by the entity of its creation source - the operation it belongs to - because that pair of
 * columns is the only indexed way into it.
 */
class ServiceDocumentService
{
	/** The one party of the scenario of a hand-out document: every recipient is a member of it. */
	public const RECIPIENT_PARTY = 1;

	/**
	 * Documents one batch read of a kit may bring. One per template of the operation, and the request
	 * that starts a hand-out names at most `Controllers\V1\B2e\HandOut::MAX_TEMPLATE_COUNT` of them.
	 */
	public const KIT_DOCUMENT_LIMIT = 200;
	private readonly SourceRepository $sourceRepository;

	public function __construct(
		private readonly DocumentRepository $documentRepository,
		private readonly MemberRepository $memberRepository,
		private readonly Service\Sign\MemberService $memberService,
		private readonly Service\UserService $userService,
		?SourceRepository $sourceRepository = null,
	)
	{
		$this->sourceRepository = $sourceRepository ?? new SourceRepository();
	}

	/**
	 * The name of the person who started the hand-out: their legal one, and the profile one behind it.
	 * The service refuses a configuration whose owner has no name at all, so the run of the operation
	 * asks the same question before writing anything.
	 */
	public function resolveInitiatorName(int $userId): string
	{
		if ($userId < 1)
		{
			return '';
		}

		$name = trim($this->memberService->getUserRepresentedName($userId));
		if ($name !== '')
		{
			return $name;
		}

		$user = $this->userService->getUserById($userId);

		return $user === null ? '' : trim($this->userService->getUserName($user));
	}

	/**
	 * The service documents of the operation and the members of one recipient on them, read for the
	 * whole kit at once.
	 *
	 * A step of a position does not have to finish the kit: the budget of copies stops it between two
	 * templates and the next pass walks the same list of templates again. Asked pair by pair, that walk
	 * costs three index reads per template that is already built, and an operation may carry a hundred
	 * templates - a pass would spend itself on finding out that there is nothing left to do (AC-039).
	 *
	 * What comes back is a hint and never a verdict: a template the answer says nothing about goes down
	 * the single-pair path, which reads the same rows for itself.
	 *
	 * @return array{documents: array<int, Item\Document>, members: array<int, Item\Member>}
	 *         documents by the identifier of their template, members by the identifier of their document
	 */
	public function listKit(HandOut $handOut, int $userId): array
	{
		$empty = ['documents' => [], 'members' => []];
		if ($userId < 1)
		{
			return $empty;
		}

		$documents = $this->listKitDocuments($handOut);
		if ($documents === [])
		{
			return $empty;
		}

		$documentIds = array_values(array_map(
			static fn(Item\Document $document): int => (int)$document->id,
			$documents,
		));

		return ['documents' => $documents, 'members' => $this->listRecipientMembers($documentIds, $userId)];
	}

	/**
	 * The service documents of the operation addressed by the template each was made from.
	 *
	 * The hint of the step of a position, which asks by template and goes down the single-pair path for
	 * anything the answer says nothing about. A pair whose template document has since been deleted has
	 * no key to be found under here and is not one: such a pair cannot be issued any more either.
	 *
	 * @return array<int, Item\Document> by the identifier of their template, in the order of the templates
	 *         of the operation
	 */
	public function listKitDocuments(HandOut $handOut): array
	{
		return $this->readKit($handOut)['byTemplateId'];
	}

	/**
	 * Everything the operation has handed out, in the order its templates were chosen and with the
	 * documents whose template is gone at the tail.
	 *
	 * What the archive of a recipient packs. It is the composition and not the plan: deleting a template
	 * takes its document away from `listKitDocuments()`, while the copies handed out of it stay with
	 * their recipients - addressed by them through the member, which no template is involved in. An
	 * archive built off the templates would silently drop those copies, and on an operation of a single
	 * template would answer that nothing was ever handed out.
	 *
	 * @return list<Item\Document>
	 */
	public function listKitComposition(HandOut $handOut): array
	{
		$kit = $this->readKit($handOut);
		$documents = array_merge(array_values($kit['byTemplateId']), $kit['orphans']);
		if ($handOut->documentIds === [])
		{
			return $documents;
		}

		$byId = [];
		$bySourceDocumentId = [];
		foreach ($documents as $document)
		{
			if ($document->id !== null)
			{
				$byId[$document->id] = $document;
			}
			if ($document->createdFromDocumentId !== null)
			{
				$bySourceDocumentId[$document->createdFromDocumentId] = $document;
			}
		}

		$ordered = [];
		foreach ($this->sourceRepository->listByHandOutId($handOut->getId()) as $source)
		{
			if (!$source->isDocumentSnapshot())
			{
				continue;
			}

			$document = $source->serviceDocumentId === null ? null : ($byId[$source->serviceDocumentId] ?? null);
			$document ??= $bySourceDocumentId[$source->sourceDocumentId] ?? null;
			if ($document !== null)
			{
				$ordered[$document->getId()] = $document;
			}
		}

		foreach ($documents as $document)
		{
			$ordered[$document->getId()] ??= $document;
		}

		return array_values($ordered);
	}

	/**
	 * Members of the requested recipients on the service documents of an operation. The document keys
	 * let callers prove that every recipient has exactly one member per document without relying on row
	 * order. An empty recipient list reads all recipients for the prebuilt operation archive.
	 *
	 * @param list<int> $userIds
	 *
	 * @return array{
	 *     documentIds: list<int>,
	 *     memberIdsByUser: array<int, array<int, int>>,
	 *     invalidUserIds: list<int>
	 * }
	 */
	public function listIssuedSnapshotMembers(int $handOutId, array $userIds = []): array
	{
		if ($handOutId < 1)
		{
			return $this->emptySnapshotMembers();
		}

		$documents = $this->documentRepository->listByCreationSourceEntityIds(
			self::getSourceEntityTypeId(),
			[$handOutId],
			self::getConfiguredStatuses(),
			self::KIT_DOCUMENT_LIMIT,
		);
		$documentIds = [];
		foreach ($documents as $document)
		{
			if ($document->id !== null && $document->creationSourceType === CreationSourceType::HAND_OUT)
			{
				$documentIds[] = $document->id;
			}
		}

		if ($documentIds === [])
		{
			return $this->emptySnapshotMembers();
		}

		return $this->listIssuedSnapshotMembersByDocumentIds($documentIds, $userIds);
	}

	/**
	 * The selected download uses the logical composition: one unique source document per template of the
	 * immutable operation plan. A deleted template remains represented by its orphan service document.
	 *
	 * @param list<int> $userIds
	 *
	 * @return array{
	 *     documentIds: list<int>,
	 *     memberIdsByUser: array<int, array<int, int>>,
	 *     invalidUserIds: list<int>
	 * }
	 */
	public function listIssuedSnapshotMembersForHandOut(HandOut $handOut, array $userIds): array
	{
		$kit = $this->readKit($handOut);
		if (!$kit['isComplete'])
		{
			return $this->emptySnapshotMembers();
		}

		$documentIds = array_map(
			static fn(Item\Document $document): int => (int)$document->id,
			array_merge(array_values($kit['byTemplateId']), $kit['orphans']),
		);

		return $this->listIssuedSnapshotMembersByDocumentIds($documentIds, $userIds);
	}

	/**
	 * @param list<int> $documentIds
	 * @param list<int> $userIds
	 *
	 * @return array{
	 *     documentIds: list<int>,
	 *     memberIdsByUser: array<int, array<int, int>>,
	 *     invalidUserIds: list<int>
	 * }
	 */
	public function listIssuedSnapshotMembersByDocumentIds(array $documentIds, array $userIds): array
	{
		$documentIds = array_values(array_unique(array_filter(
			array_map('intval', $documentIds),
			static fn(int $documentId): bool => $documentId > 0,
		)));
		if ($documentIds === [])
		{
			return $this->emptySnapshotMembers();
		}

		$userIds = array_values(array_unique(array_filter(
			array_map('intval', $userIds),
			static fn(int $userId): bool => $userId > 0,
		)));

		$filter = Query::filter()
			->whereIn('DOCUMENT_ID', $documentIds)
			->where('ENTITY_TYPE', EntityType::USER)
			->where('PART', self::RECIPIENT_PARTY)
		;
		if ($userIds !== [])
		{
			$filter->whereIn('ENTITY_ID', $userIds);
		}
		$membersByDocument = [];
		$invalidUserIds = [];
		foreach ($this->memberRepository->listWithFilter($filter, loadEntityNames: false) as $member)
		{
			if ($member->id !== null && $member->documentId !== null && $member->entityId > 0)
			{
				if (isset($membersByDocument[$member->documentId][$member->entityId]))
				{
					$invalidUserIds[$member->entityId] = true;
				}
				$membersByDocument[$member->documentId][$member->entityId] = $member->id;
			}
		}

		$membersByUser = [];
		foreach ($documentIds as $documentId)
		{
			foreach ($membersByDocument[$documentId] ?? [] as $userId => $memberId)
			{
				$membersByUser[$userId][$documentId] = $memberId;
			}
		}

		return [
			'documentIds' => $documentIds,
			'memberIdsByUser' => $membersByUser,
			'invalidUserIds' => array_keys($invalidUserIds),
		];
	}

	/**
	 * @return array{
	 *     documentIds: list<int>,
	 *     memberIdsByUser: array<int, array<int, int>>,
	 *     invalidUserIds: list<int>
	 * }
	 */
	private function emptySnapshotMembers(): array
	{
		return ['documentIds' => [], 'memberIdsByUser' => [], 'invalidUserIds' => []];
	}

	/**
	 * Statuses a service document may stand in once it has been configured - the states in which copies
	 * of it may already be with their recipients.
	 *
	 * Everything that reads what was handed out asks by these and never by `ready` alone. The deadline
	 * of the signing is written on a hand-out document by its registration and stops it like any other
	 * document once it passes (`Operation\ChangeDocumentStatus`), while what was handed out belongs to
	 * the employee and outlives that: read by `ready`, the kit and the personal list lost every copy of
	 * an operation on the day its documents expired. The service document itself is never signed, so the
	 * remaining statuses are unreachable for it and cost the reading nothing.
	 *
	 * Told apart by the states a document can still be edited in and not by a list of its own: a status
	 * added to the module later belongs to a document that has left `uploaded` behind, and so to one
	 * whose copies may exist.
	 *
	 * @return list<string>
	 */
	public static function getConfiguredStatuses(): array
	{
		return array_values(array_diff(DocumentStatus::getAll(), DocumentStatus::getEditable()));
	}

	/**
	 * The one reading of the kit of an operation there is: the step of a position takes the members of
	 * its recipient on top of it, and the archive of a recipient walks the whole of it. Two readings of
	 * the same rows drift apart on the first change of what counts as a document of a hand-out, and
	 * there is nothing such a drift would show up on - the two callers are covered by tests of their own.
	 *
	 * The composition comes from the documents of the operation and never from its templates: the pair
	 * of source columns is the indexed way into them, and the template is only what orders them.
	 *
	 * @return array{byTemplateId: array<int, Item\Document>, orphans: list<Item\Document>, isComplete: bool}
	 */
	private function readKit(HandOut $handOut): array
	{
		$empty = ['byTemplateId' => [], 'orphans' => [], 'isComplete' => false];
		if ($handOut->getId() < 1)
		{
			return $empty;
		}

		$byTemplateDocumentId = [];
		$serviceDocuments = $this->documentRepository->listByCreationSourceEntityIds(
			self::getSourceEntityTypeId(),
			[$handOut->getId()],
			self::getConfiguredStatuses(),
			self::KIT_DOCUMENT_LIMIT,
		);
		foreach ($serviceDocuments as $document)
		{
			// the column of the source entity is shared with the CRM entity types of the other sources,
			// so the kind of the source is asked for along with it
			if (
				$document->id === null
				|| (int)$document->createdFromDocumentId < 1
				|| $document->creationSourceType !== CreationSourceType::HAND_OUT
			)
			{
				continue;
			}

			// the rows come oldest first, so the last one of a pair wins - the same one getOrCreate()
			// would answer with
			$byTemplateDocumentId[$document->createdFromDocumentId] = $document;
		}

		if ($byTemplateDocumentId === [])
		{
			return $empty;
		}

		$templateIds = array_values(array_unique(array_filter(
			array_map('intval', $handOut->templateIds),
			static fn(int $templateId): bool => $templateId > 0,
		)));

		$documentIdByTemplateId = [];
		if ($templateIds !== [])
		{
			foreach ($this->documentRepository->getByTemplateIds(...$templateIds) as $templateDocument)
			{
				if ($templateDocument->id !== null && $templateDocument->templateId !== null)
				{
					$documentIdByTemplateId[$templateDocument->templateId] = $templateDocument->id;
				}
			}
		}

		$byTemplateId = [];
		$ordered = [];
		foreach ($templateIds as $templateId)
		{
			$templateDocumentId = $documentIdByTemplateId[$templateId] ?? null;
			$document = $templateDocumentId === null
				? null
				: ($byTemplateDocumentId[$templateDocumentId] ?? null);
			if ($document !== null)
			{
				$byTemplateId[$templateId] = $document;
				$ordered[$templateDocumentId] = true;
			}
		}

		$orphans = [];
		foreach ($byTemplateDocumentId as $templateDocumentId => $document)
		{
			if (!isset($ordered[$templateDocumentId]))
			{
				$orphans[] = $document;
			}
		}

		$missingCurrentTemplate = array_diff_key($documentIdByTemplateId, $byTemplateId) !== [];
		$deletedTemplateCount = count($templateIds) - count($documentIdByTemplateId);
		$isComplete = !$missingCurrentTemplate
			&& count($orphans) === $deletedTemplateCount
			&& count($byTemplateId) + count($orphans) === count($templateIds)
		;

		return ['byTemplateId' => $byTemplateId, 'orphans' => $orphans, 'isComplete' => $isComplete];
	}

	/**
	 * The members standing for one recipient on the given documents of a hand-out.
	 *
	 * @param list<int> $documentIds
	 *
	 * @return array<int, Item\Member> by the identifier of the document
	 */
	public function listRecipientMembers(array $documentIds, int $userId): array
	{
		if ($documentIds === [] || $userId < 1)
		{
			return [];
		}

		$filter = Query::filter()
			->whereIn('DOCUMENT_ID', $documentIds)
			->where('ENTITY_TYPE', EntityType::USER)
			->where('ENTITY_ID', $userId)
			->where('PART', self::RECIPIENT_PARTY)
		;

		$members = [];
		foreach ($this->memberRepository->listWithFilter($filter) as $member)
		{
			if ($member->id !== null && $member->documentId !== null)
			{
				$members[$member->documentId] = $member;
			}
		}

		return $members;
	}

	/**
	 * The document of the pair, created on the first position that reaches it.
	 *
	 * Asks for `ready` and not for the statuses the readings of a kit ask for: a copy is built into this
	 * document, and only a ready one takes values and gives a copy back.
	 *
	 * @return Main\Result data: `document` - the ready service document of the pair
	 */
	public function getOrCreate(HandOut $handOut, int $templateId): Main\Result
	{
		$result = new Main\Result();
		$templateDocument = $this->documentRepository->getByTemplateId($templateId);
		if ($templateDocument?->id === null)
		{
			return $result->addError(new Main\Error("Document of template `$templateId` not found"));
		}

		$document = $this->documentRepository->getByCreationSourceEntityAndCreatedFromDocumentId(
			self::getSourceEntityTypeId(),
			$handOut->getId(),
			$templateDocument->id,
			DocumentStatus::READY,
		);
		if ($document !== null && $document->creationSourceType === CreationSourceType::HAND_OUT)
		{
			return $result->setData(['document' => $document]);
		}

		// a pair that already holds an early document is continued by the operation itself: the rule of
		// what a failed configuration rolls back is one, and it lives there
		return (new Operation\HandOut\CreateServiceDocument($handOut, $templateDocument))->launch();
	}

	/**
	 * @return Main\Result data: `document` - the ready carrier of the immutable current-document source
	 */
	public function getOrCreateSource(HandOut $handOut, Source $source): Main\Result
	{
		$result = new Main\Result();
		if ($handOut->getId() < 1 || $source->handOutId !== $handOut->getId())
		{
			return $result->addError(new Main\Error('Hand-out source belongs to another operation'));
		}
		if (!$source->isDocumentSnapshot())
		{
			return $result->addError(new Main\Error('Hand-out document source is invalid'));
		}
		if (!$this->lockSourceCarrier($handOut->getId(), $source->sourceDocumentId))
		{
			return $result->addError(new Main\Error('Hand-out source carrier is busy'));
		}

		try
		{
			$currentSource = $this->sourceRepository->findByHandOutAndDocument(
				$handOut->getId(),
				$source->sourceDocumentId,
			);
			if ($currentSource === null || !$currentSource->isDocumentSnapshot())
			{
				return $result->addError(new Main\Error('Hand-out source is missing'));
			}

			if ($currentSource->serviceDocumentId !== null)
			{
				$document = $this->documentRepository->getById($currentSource->serviceDocumentId);
				if ($this->isSourceCarrier($document, $handOut, $currentSource))
				{
					return $result->setData(['document' => $document]);
				}
			}

			$document = $this->documentRepository->getByCreationSourceEntityAndCreatedFromDocumentId(
				self::getSourceEntityTypeId(),
				$handOut->getId(),
				$currentSource->sourceDocumentId,
				DocumentStatus::READY,
			);
			if ($document !== null && $document->creationSourceType === CreationSourceType::HAND_OUT)
			{
				$linkResult = $this->sourceRepository->setServiceDocumentId($currentSource, (int)$document->id);

				return $linkResult->isSuccess()
					? $result->setData(['document' => $document])
					: $result->addErrors($linkResult->getErrors());
			}

			return $this->createSourceCarrier($handOut, $currentSource);
		}
		finally
		{
			$this->unlockSourceCarrier($handOut->getId(), $source->sourceDocumentId);
		}
	}

	private function isSourceCarrier(?Item\Document $document, HandOut $handOut, Source $source): bool
	{
		return $document !== null
			&& $document->creationSourceType === CreationSourceType::HAND_OUT
			&& $document->creationSourceEntityTypeId === self::getSourceEntityTypeId()
			&& $document->creationSourceEntityId === $handOut->getId()
			&& $document->createdFromDocumentId === $source->sourceDocumentId
			&& in_array($document->status, self::getConfiguredStatuses(), true);
	}

	protected function createSourceCarrier(HandOut $handOut, Source $source): Main\Result
	{
		return (new Operation\HandOut\CreateServiceDocument(
			handOut: $handOut,
			templateDocument: null,
			source: $source,
		))->launch();
	}

	protected function lockSourceCarrier(int $handOutId, int $sourceDocumentId): bool
	{
		return Main\Application::getConnection()->lock($this->getSourceCarrierLockName($handOutId, $sourceDocumentId), 5);
	}

	protected function unlockSourceCarrier(int $handOutId, int $sourceDocumentId): void
	{
		Main\Application::getConnection()->unlock($this->getSourceCarrierLockName($handOutId, $sourceDocumentId));
	}

	private function getSourceCarrierLockName(int $handOutId, int $sourceDocumentId): string
	{
		return "sign_hand_out_source_{$handOutId}_{$sourceDocumentId}";
	}

	/**
	 * The document of the pair whose configuration did not go through because the service had not
	 * finished assembling its blank. It is whole and only early, so the pass that meets it finishes it
	 * instead of registering a second document beside it.
	 */
	public function findUploadedDocument(HandOut $handOut, int $templateDocumentId): ?Item\Document
	{
		$document = $this->documentRepository->getByCreationSourceEntityAndCreatedFromDocumentId(
			self::getSourceEntityTypeId(),
			$handOut->getId(),
			$templateDocumentId,
			DocumentStatus::UPLOADED,
		);

		return $document !== null && $document->creationSourceType === CreationSourceType::HAND_OUT
			? $document
			: null;
	}

	/**
	 * The member standing for one recipient on one service document. Created together with the document
	 * for every position of the operation: the service creates its members by the configuration alone,
	 * and the configuration of a document runs once.
	 *
	 * No name is written on the member. `b_sign_member` has no column for one: the name of a member is
	 * assembled from the row of the person every time a member is read, and the configuration sent to the
	 * signing service carries the name of that read. Asking the provider for the legal name here cost
	 * three reads of the user field table per recipient and reached nothing.
	 *
	 * @return Main\Result data: `member`
	 */
	public function getOrCreateMember(Item\Document $document, int $userId): Main\Result
	{
		$result = new Main\Result();
		if ($document->id === null)
		{
			return $result->addError(new Main\Error('Document is not saved'));
		}

		if ($userId < 1)
		{
			return $result->addError(new Main\Error('Recipient is not set'));
		}

		$member = $this->memberRepository->getByDocumentAndPartAndEntityTypeAndEntityId(
			$document->id,
			self::RECIPIENT_PARTY,
			EntityType::USER,
			$userId,
		);
		// a member nobody stored comes back as an empty item and not as null, so the identifier is what
		// tells the two apart
		if ($member?->id !== null)
		{
			return $result->setData(['member' => $member]);
		}

		$member = $this->memberService->makeSignerByDocumentAndEntityId($document, $userId);
		$member->party = self::RECIPIENT_PARTY;

		return $this->memberRepository->add($member);
	}

	/**
	 * The members of a batch of recipients on one service document, written in one go. The composition of
	 * the operation is the composition of the document and is written when the document is created, so
	 * this runs over hundreds of people at once: a read of the member and an insert per person would make
	 * the creation of one document cost the queue two queries per recipient, and a document is created
	 * per template of the operation.
	 *
	 * A recipient who already has a member is left alone. The batch is walked again by every attempt to
	 * create the document, and a second member of the same person on the same document would hand them a
	 * second copy of the same paper.
	 *
	 * @param list<int> $userIds recipients this batch stands for
	 *
	 * @return Main\Result data: `created` - members written by this call
	 */
	public function addRecipientMembers(Item\Document $document, array $userIds): Main\Result
	{
		$result = new Main\Result();
		if ($document->id === null)
		{
			return $result->addError(new Main\Error('Document is not saved'));
		}

		$recipients = array_values(array_unique(array_filter(
			array_map('intval', $userIds),
			static fn(int $userId): bool => $userId > 0,
		)));
		if ($recipients === [])
		{
			return $result->setData(['created' => 0]);
		}

		$standing = $this->listRecipientIdsWithMember($document->id, $recipients);

		$members = new Item\MemberCollection();
		foreach ($recipients as $userId)
		{
			if (isset($standing[$userId]))
			{
				continue;
			}

			$member = $this->memberService->makeSignerByDocumentAndEntityId($document, $userId);
			$member->party = self::RECIPIENT_PARTY;
			$members->add($member);
		}

		if ($members->isEmpty())
		{
			return $result->setData(['created' => 0]);
		}

		$addResult = $this->memberRepository->addMany($members);

		return $addResult->isSuccess()
			? $result->setData(['created' => $members->count()])
			: $result->addErrors($addResult->getErrors());
	}

	/**
	 * @param list<int> $userIds
	 *
	 * @return array<int, true> recipients of the batch who already have their member on the document
	 */
	private function listRecipientIdsWithMember(int $documentId, array $userIds): array
	{
		$filter = Query::filter()
			->where('DOCUMENT_ID', $documentId)
			->where('PART', self::RECIPIENT_PARTY)
			->where('ENTITY_TYPE', EntityType::USER)
			->whereIn('ENTITY_ID', $userIds)
		;

		$standing = [];
		foreach ($this->memberRepository->listWithFilter($filter) as $member)
		{
			$standing[(int)$member->entityId] = true;
		}

		return $standing;
	}

	/**
	 * The origin written on a service document: the kind of the source, the operation it was made
	 * within, and the same operation as the entity behind the indexed pair of source columns.
	 */
	public function makeCreationSource(HandOut $handOut): CreationSource
	{
		return new CreationSource(
			type: CreationSourceType::HAND_OUT,
			id: (string)$handOut->getId(),
			entityTypeId: self::getSourceEntityTypeId(),
			entityId: $handOut->getId(),
		);
	}

	/**
	 * The kind of the entity a hand-out document is created from. The column is shared with the CRM
	 * entity types of the other sources, so the kind of the source is checked along with it.
	 */
	private static function getSourceEntityTypeId(): int
	{
		return CreationSourceType::HAND_OUT->toInt();
	}
}
