<?php

namespace Bitrix\Sign\Operation\HandOut;

use Bitrix\Main;
use Bitrix\Sign\Contract;
use Bitrix\Sign\Item;
use Bitrix\Sign\Item\Api\Document\FilledFile\BuildRequest;
use Bitrix\Sign\Item\Api\Document\FilledFile\BuildResponse;
use Bitrix\Sign\Item\HandOut\HandOut;
use Bitrix\Sign\Item\HandOut\HandOutItem;
use Bitrix\Sign\Operation\Result\FillFieldsResult;
use Bitrix\Sign\Operation\SigningService\FillFields;
use Bitrix\Sign\Repository\HandOut\HandOutRepository;
use Bitrix\Sign\Repository\HandOut\SourceRepository;
use Bitrix\Sign\Repository\MemberRepository;
use Bitrix\Sign\Service;
use Bitrix\Sign\Type;
use Bitrix\Sign\Type\HandOut\FailureReason;
use Bitrix\Sign\Type\HandOut\HandOutItemStatus;
use Psr\Log\LoggerInterface;

/**
 * One position of a hand-out operation taken from its recipient to the snapshots of their copies.
 *
 * The position leaves the queue in one of three ways and the reached state is written into it: skipped
 * when the data of the recipient does not allow an issue at all, failed when a copy cannot be built for
 * them, issued when every template of the operation gave its snapshot. A position the next pass can still
 * take further keeps waiting, and the result tells which of the two reasons left it there: a failure that
 * a repeat may fix comes back unsuccessful, while a kit stopped by a budget of the pass comes back
 * successful and carries RESULT_KIT_INCOMPLETE. Neither of the two touches the neighbouring positions and
 * neither rolls the operation back.
 *
 * The kit of a recipient does not have to be built in one step. Both budgets of the pass - the copies it
 * may build and the time it may spend - stop the step between two templates, and the position keeps
 * waiting with what it already has: an operation may carry a hundred templates while a pass is allowed
 * twenty copies and three minutes. The next pass continues from the first template without a snapshot
 * and rebuilds none of the earlier ones (AC-039).
 *
 * The clock stops the step inside a template as well, between two batches of the filling of its fields:
 * a document of a thousand recipients takes thirty-four of them and every one is a request to the
 * signing service. What the batches did reach is marked as configured on the members themselves, so a
 * step that left in the middle of the filling loses nothing either - the next pass counts the members
 * still open and continues the same document.
 */
final class IssueForRecipient implements Contract\Operation
{
	/**
	 * What the step spent of the budget of the pass and how long the builds of its copies took. The queue
	 * charges its budget by the first and logs the second: the whole waiting term of an operation is
	 * counted on the time one copy takes.
	 */
	public const RESULT_COPIES_BUILT = 'copiesBuilt';
	public const RESULT_BUILD_SECONDS = 'buildSeconds';

	/**
	 * That the step ended on a budget and not on the last template of the kit - between two templates, or
	 * between two batches of the filling of one. A successful result alone does not tell that from a
	 * finished kit, and everything that follows an issue - the card of the recipient above all - belongs
	 * to a whole kit and not to a part of one.
	 */
	public const RESULT_KIT_INCOMPLETE = 'kitIncomplete';

	/**
	 * A dash takes the place of a placeholder the service could not resolve: an employee outside
	 * electronic signing has no insurance number and no address to put there, and the symbolic code of
	 * the placeholder in a document handed out on paper is a defect.
	 */
	private const UNRESOLVED_PLACEHOLDER_FILLER = '—';

	/** The build of a copy will not succeed on a repeat, so the position closes as failed (ERR-005). */
	private const BUILD_FAILED_ERROR_CODE = 'SIGN_HAND_OUT_BUILD_FAILED';

	/**
	 * The service was asked to fill a field the document does not carry. The next pass sends the same
	 * value into the same document and is answered the same way, so the position closes here instead
	 * of waiting out the term of the operation over a repeat that cannot come out differently.
	 */
	private const UNKNOWN_FIELD_ERROR_CODE = 'UNKNOWN_FIELD_NAME';

	private readonly Service\HandOut\RecipientEligibilityService $eligibilityService;
	private readonly Service\HandOut\ServiceDocumentService $serviceDocumentService;
	private readonly Service\HandOut\IssuedFileService $issuedFileService;
	private readonly Service\Api\Document\FilledFileService $filledFileService;
	private readonly Service\HandOut\ProfileCache $profileCache;
	private readonly HandOutRepository $handOutRepository;
	private readonly SourceRepository $sourceRepository;
	private readonly MemberRepository $memberRepository;
	private readonly LoggerInterface $logger;

	private int $copiesBuilt = 0;
	private float $buildSeconds = 0.0;

	/**
	 * The state of the kit as the step found it: the service documents of the operation by template,
	 * the member of this recipient on each of them, and whether that member already holds their copy.
	 * Read once at the start of the step - a pass that continues a kit would otherwise ask about every
	 * template it has already built.
	 *
	 * @var array<int, Item\Document> by template identifier
	 */
	private array $kitDocuments = [];

	/** @var array<int, Item\Member> by the identifier of the document */
	private array $kitMembers = [];

	/** @var array<int, bool> whether the member already holds their copy, by member identifier */
	private array $kitSnapshots = [];

	/**
	 * @param int|null $copyBudget copies this step may build before it leaves the rest of the kit to the
	 *                             next pass of the queue; the whole kit at once when not given
	 * @param \Closure(): bool|null $outOfTime tells whether the pass that gave the step its budget has
	 *                             spent its time; the clock belongs to the pass, so the step asks it
	 *                             instead of keeping one of its own
	 * @param list<Item\HandOut\Source>|null $sources immutable sources cached by the queue for this pass
	 */
	public function __construct(
		private readonly HandOut $handOut,
		private readonly HandOutItem $item,
		private readonly ?int $copyBudget = null,
		private readonly ?\Closure $outOfTime = null,
		?SourceRepository $sourceRepository = null,
		private readonly ?array $sources = null,
	)
	{
		$container = Service\Container::instance();
		$this->eligibilityService = $container->getHandOutRecipientEligibilityService();
		$this->serviceDocumentService = $container->getHandOutServiceDocumentService();
		$this->issuedFileService = $container->getHandOutIssuedFileService();
		$this->filledFileService = $container->getFilledFileService();
		$this->profileCache = new Service\HandOut\ProfileCache($container->getServiceProfileProvider());
		$this->handOutRepository = $container->getHandOutRepository();
		$this->sourceRepository = $sourceRepository ?? new SourceRepository();
		$this->memberRepository = $container->getMemberRepository();
		$this->logger = $container->getLogger('HandOut');
	}

	public function launch(): Main\Result
	{
		$result = $this->checkPosition();
		if (!$result->isSuccess())
		{
			return $result;
		}

		if ($this->handOut->documentIds !== [])
		{
			$reason = $this->eligibilityService->checkActive($this->item->userId);
			if ($reason !== null)
			{
				return $this->withSpent($this->skip($reason));
			}

			return $this->withSpent($this->issueCurrentDocuments());
		}

		// the eligibility of the recipient asks the provider for their legal fields one by one, and every
		// one of them falls back to the whole row of the employee
		$this->profileCache->warmUp($this->item->userId);

		$reason = $this->eligibilityService->check($this->item->userId);
		if ($reason !== null)
		{
			return $this->withSpent($this->skip($reason));
		}

		$this->prefetchKit();

		foreach ($this->handOut->templateIds as $templateId)
		{
			if ($this->isCopyBudgetSpent() || $this->isPassOutOfTime())
			{
				// the rest of the kit is left to the next pass: the position keeps waiting, and what it
				// already holds is never built again (AC-039)
				return $this->withSpent((new Main\Result())->setData([self::RESULT_KIT_INCOMPLETE => true]));
			}

			$templateResult = $this->issueTemplate((int)$templateId);
			if ($this->isKitIncomplete($templateResult))
			{
				// the filling of this template ran into the clock of the pass: the batches it did send are
				// marked on the side of the service, and the next pass carries on from there
				return $this->withSpent($templateResult);
			}

			if ($templateResult->isSuccess())
			{
				continue;
			}

			if ($this->isBuildFailure($templateResult))
			{
				return $this->withSpent($this->fail($templateResult));
			}

			// everything else is repeatable: the position stays in the queue for the next pass
			return $this->withSpent($templateResult);
		}

		$this->item->status = HandOutItemStatus::Issued;
		$this->item->dateIssued = new Type\DateTime();

		return $this->withSpent($this->handOutRepository->updateItem($this->item));
	}

	private function issueCurrentDocuments(): Main\Result
	{
		$result = new Main\Result();
		$sources = $this->sources ?? $this->sourceRepository->listByHandOutId($this->handOut->getId());
		foreach ($sources as $source)
		{
			if (!$source->isDocumentSnapshot())
			{
				return $result->addError(new Main\Error('Hand-out document source is invalid'));
			}
		}
		if (
			array_map(static fn(Item\HandOut\Source $source): int => $source->sourceDocumentId, $sources)
			!== array_values($this->handOut->documentIds)
		)
		{
			return $result->addError(new Main\Error('Hand-out current document sources are incomplete'));
		}

		$terminalErrors = [];
		$eligibilityFailures = 0;
		$otherTerminalFailures = 0;
		$eligibilityReason = null;
		foreach ($sources as $source)
		{
			if (
				!$this->item->hasCompletedDocumentResult($source->sourceDocumentId)
				&& $this->sourceNeedsPersonalization($source)
			)
			{
				$this->profileCache->warmUp($this->item->userId);
				$eligibilityReason = $this->eligibilityService->check($this->item->userId);

				break;
			}
		}
		foreach ($sources as $source)
		{
			if ($this->item->hasCompletedDocumentResult($source->sourceDocumentId))
			{
				if (!$this->item->isDocumentResultSuccessful($source->sourceDocumentId))
				{
					$error = (string)(
						$this->item->documentResults[$source->sourceDocumentId]['error']
						?? 'Current document was not handed out'
					);
					$terminalErrors[] = new Main\Error($error, self::BUILD_FAILED_ERROR_CODE);
					if ($this->failureReasonFromDocumentError($error) !== null)
					{
						$eligibilityFailures++;
					}
					else
					{
						$otherTerminalFailures++;
					}
				}

				continue;
			}
			if ($this->isCopyBudgetSpent() || $this->isPassOutOfTime())
			{
				return $result->setData([self::RESULT_KIT_INCOMPLETE => true]);
			}
			if ($this->sourceNeedsPersonalization($source) && $eligibilityReason !== null)
			{
				$error = $eligibilityReason->value;
				$saveResult = $this->handOutRepository->saveDocumentResult(
					$this->item,
					$source->sourceDocumentId,
					[
						'state' => HandOutItem::DOCUMENT_RESULT_STATE_ERROR,
						'memberId' => null,
						'error' => $error,
					],
				);
				if (!$saveResult->isSuccess())
				{
					return $saveResult;
				}
				$terminalErrors[] = new Main\Error($error, self::BUILD_FAILED_ERROR_CODE);
				$eligibilityFailures++;

				continue;
			}

			$documentResult = $this->serviceDocumentService->getOrCreateSource($this->handOut, $source);
			if (!$documentResult->isSuccess())
			{
				return $documentResult;
			}
			$document = $documentResult->getData()['document'] ?? null;
			if (!$document instanceof Item\Document)
			{
				return $result->addError(new Main\Error('Service document of the hand-out is missing'));
			}

			$documentResult = $this->issueDocument($document, $source);
			if ($this->isKitIncomplete($documentResult))
			{
				return $documentResult;
			}

			if ($documentResult->isSuccess())
			{
				$saveResult = $this->handOutRepository->saveDocumentResult(
					$this->item,
					$source->sourceDocumentId,
					[
						'state' => HandOutItem::DOCUMENT_RESULT_STATE_DONE,
						'memberId' => (int)($documentResult->getData()['memberId'] ?? 0) ?: null,
						'error' => null,
					],
				);
				if (!$saveResult->isSuccess())
				{
					return $saveResult;
				}

				continue;
			}

			if (!$this->isBuildFailure($documentResult))
			{
				return $documentResult;
			}

			$this->logger->error('sign hand-out current document failed: sourceDocumentId={sourceDocumentId}, errors={errors}', [
				'sourceDocumentId' => $source->sourceDocumentId,
				'errors' => $this->joinErrorMessages($documentResult->getErrors()),
			]);
			$error = self::BUILD_FAILED_ERROR_CODE;
			$saveResult = $this->handOutRepository->saveDocumentResult(
				$this->item,
				$source->sourceDocumentId,
				[
					'state' => HandOutItem::DOCUMENT_RESULT_STATE_ERROR,
					'memberId' => null,
					'error' => $error,
				],
			);
			if (!$saveResult->isSuccess())
			{
				return $saveResult;
			}
			$terminalErrors[] = new Main\Error($error, self::BUILD_FAILED_ERROR_CODE);
			$otherTerminalFailures++;
		}

		if ($terminalErrors !== [])
		{
			if (
				!$this->item->hasSuccessfulDocumentResult()
				&& $eligibilityFailures > 0
				&& $otherTerminalFailures === 0
			)
			{
				$reason = $eligibilityReason;
				if ($reason === null)
				{
					foreach ($this->item->documentResults as $documentResult)
					{
						$reason = $this->failureReasonFromDocumentError((string)($documentResult['error'] ?? ''));
						if ($reason !== null)
						{
							break;
						}
					}
				}

				if ($reason !== null)
				{
					return $this->skip($reason);
				}
			}
			if ($this->item->hasSuccessfulDocumentResult())
			{
				$this->item->dateIssued = new Type\DateTime();
			}

			return $this->fail((new Main\Result())->addErrors($terminalErrors));
		}
		if (!$this->item->isDocumentKitComplete($this->handOut->documentIds))
		{
			return $result->setData([self::RESULT_KIT_INCOMPLETE => true]);
		}

		$this->item->status = HandOutItemStatus::Issued;
		$this->item->dateIssued = new Type\DateTime();

		return $this->handOutRepository->updateItem($this->item);
	}

	private function isCopyBudgetSpent(): bool
	{
		return $this->copyBudget !== null && $this->copiesBuilt >= $this->copyBudget;
	}

	/**
	 * The clock is read between two templates and, inside one template, between two batches of the filling
	 * of its fields. What is left uninterruptible is one batch - a call to the signing service and the mark
	 * it writes on the members it configured - and the build of one copy. So a pass overruns its budget by
	 * at most one of those and never by a whole template: on the contract maximum of a hundred templates
	 * and a thousand recipients the filling of one document alone is thirty-four batches, every one of them
	 * a request over the network.
	 *
	 * What the registration and the upload of a service document cost is still charged to the pass whole:
	 * they run before there is anything to interrupt between. Making that preparation a step of the queue
	 * of its own is the way out of it, and it is not this fix.
	 */
	private function isPassOutOfTime(): bool
	{
		return $this->outOfTime !== null && ($this->outOfTime)();
	}

	/**
	 * Whether the step stopped on a budget instead of on the last template of the kit. Carried by a
	 * successful result, so the two are told apart by the mark and never by success alone.
	 */
	private function isKitIncomplete(Main\Result $result): bool
	{
		return ($result->getData()[self::RESULT_KIT_INCOMPLETE] ?? false) === true;
	}

	/**
	 * What the step cost the pass travels back with its result: the queue charges its budget of copies by
	 * it and cannot count the templates of the operation instead - a template whose snapshot is already
	 * there builds nothing.
	 */
	private function withSpent(Main\Result $result): Main\Result
	{
		return $result->setData($result->getData() + [
			self::RESULT_COPIES_BUILT => $this->copiesBuilt,
			self::RESULT_BUILD_SECONDS => $this->buildSeconds,
		]);
	}

	/**
	 * Reads the whole kit of this recipient before the walk over the templates: the documents of the
	 * operation, the member of the recipient on each of them and the copies they already hold. Three
	 * queries here take the place of three per template, and a pass that continues a kit meets one
	 * already built template after another before it reaches the one it has to build.
	 */
	private function prefetchKit(): void
	{
		$kit = $this->serviceDocumentService->listKit($this->handOut, $this->item->userId);
		$this->kitDocuments = $kit['documents'];
		$this->kitMembers = $kit['members'];

		$memberIds = [];
		foreach ($this->kitMembers as $member)
		{
			$memberIds[] = (int)$member->id;
		}

		if ($memberIds === [])
		{
			return;
		}

		$holders = $this->issuedFileService->listMembersWithSnapshot($memberIds);
		foreach ($memberIds as $memberId)
		{
			$this->kitSnapshots[$memberId] = isset($holders[$memberId]);
		}
	}

	/**
	 * The members read at the start of the step and their copies were read in full, so a member that
	 * came from there is answered from there. A member created within this very step - the first
	 * position of an operation makes them - is asked about on its own.
	 */
	private function hasSnapshot(Item\Member $member): bool
	{
		return $this->kitSnapshots[(int)$member->id] ?? $this->issuedFileService->hasSnapshot($member);
	}

	private function issueTemplate(int $templateId): Main\Result
	{
		// the filling of the fields of the previous template puts a cache of its own under the provider
		// and leaves it there, so the profiles of this step are placed back before they are read again
		$this->profileCache->warmUp($this->item->userId);

		$document = $this->kitDocuments[$templateId] ?? null;
		if ($document === null)
		{
			$documentResult = $this->serviceDocumentService->getOrCreate($this->handOut, $templateId);
			if (!$documentResult->isSuccess())
			{
				return $documentResult;
			}

			$document = $documentResult->getData()['document'] ?? null;
			if (!$document instanceof Item\Document)
			{
				return (new Main\Result())->addError(new Main\Error('Service document of the hand-out is missing'));
			}
		}

		return $this->issueDocument($document);
	}

	private function issueDocument(Item\Document $document, ?Item\HandOut\Source $source = null): Main\Result
	{
		$member = $document->id === null ? null : ($this->kitMembers[$document->id] ?? null);
		if ($member === null)
		{
			$memberResult = $this->serviceDocumentService->getOrCreateMember($document, $this->item->userId);
			if (!$memberResult->isSuccess())
			{
				return $memberResult;
			}

			$member = $memberResult->getData()['member'] ?? null;
			if (!$member instanceof Item\Member)
			{
				return (new Main\Result())->addError(new Main\Error('Member of the recipient is missing'));
			}
		}

		// AC-039: what has been handed out once is never built again, whatever changed in the meantime
		if ($this->hasSnapshot($member))
		{
			return (new Main\Result())->setData(['memberId' => $member->id]);
		}
		if ($source?->isDocumentSnapshot() && !$this->sourceNeedsPersonalization($source))
		{
			$this->copiesBuilt++;
			$saveResult = $this->issuedFileService->saveOriginalSnapshot(
				$document,
				$member,
				is_array($source->snapshot['files'] ?? null) ? $source->snapshot['files'] : [],
			);

			return $saveResult->isSuccess()
				? $saveResult->setData($saveResult->getData() + ['memberId' => $member->id])
				: $saveResult;
		}

		$this->profileCache->warmUp($this->item->userId);

		$fillResult = $this->fillFields($document);
		if (!$fillResult->isSuccess() || $this->isKitIncomplete($fillResult))
		{
			return $fillResult;
		}

		$startedAt = microtime(true);
		$response = $this->filledFileService->build(new BuildRequest(
			documentUid: (string)$document->uid,
			memberUid: (string)$member->uid,
			unresolvedPlaceholderFiller: self::UNRESOLVED_PLACEHOLDER_FILLER,
		));
		$seconds = microtime(true) - $startedAt;

		$this->copiesBuilt++;
		$this->buildSeconds += $seconds;
		$this->logSlowBuild($document, $member, $seconds);

		if ($response->isSuccess() && $response->content !== null)
		{
			$saveResult = $this->issuedFileService->saveSnapshot($document, $member, $response->content);

			return $saveResult->isSuccess()
				? $saveResult->setData($saveResult->getData() + ['memberId' => $member->id])
				: $saveResult;
		}

		if ($response->isRetryable())
		{
			return (new Main\Result())->addErrors($response->getErrors());
		}

		if ($response->isRouteMissing())
		{
			// A service older than the portal is the window between two deployments and not a state of the
			// pair: the position goes back to the queue and meets the deployed service on one of the next
			// passes. The waiting term of the operation bounds the repeats.
			$this->logRouteMissing($document, $member);

			return (new Main\Result())->addErrors($response->getErrors());
		}

		$this->logBuildFailure($document, $member, $response);

		// A terminal answer: a repeat of the pair meets the same one, so the position closes as failed.
		return (new Main\Result())->addError(new Main\Error(
			self::BUILD_FAILED_ERROR_CODE,
			self::BUILD_FAILED_ERROR_CODE,
		));
	}

	private function sourceNeedsPersonalization(Item\HandOut\Source $source): bool
	{
		return ($source->snapshot['blank']['hasPlaceholders'] ?? false) === true
			|| ($source->snapshot['blocks'] ?? []) !== [];
	}

	/**
	 * The values reach the service in batches of the configured size, so the pass repeats until the
	 * filling reports itself finished. A pass that reports neither finished nor progress means the
	 * document is held by something else - the position waits for the next run of the agent instead of
	 * spinning here.
	 *
	 * The clock of the pass is read between two batches. A document of a thousand recipients is filled in
	 * thirty-four of them, each a request to the signing service, and a loop that never looked at the
	 * clock held the lock of the queue for as long as the service took - one template of one position
	 * delaying every other hand-out standing behind it. Leaving between two batches loses nothing: a
	 * batch that went through is marked as configured on its members, so the next pass counts the ones
	 * left and carries on from there.
	 *
	 * @return Main\Result data: `kitIncomplete` when the clock stopped the filling; the position keeps
	 *         waiting the same way it does on a kit the budget of copies did not finish
	 */
	private function fillFields(Item\Document $document): Main\Result
	{
		$result = new Main\Result();
		$documentId = (int)$document->id;

		// the usual answer is "nothing left": the position that made the document filled its members,
		// and every position after it only asks whether anything is still open. The number itself is
		// needed for the progress of the filling alone and is read once there is something to fill.
		if (!$this->memberRepository->hasNotConfiguredByDocumentId($documentId))
		{
			return $result;
		}

		$remaining = $this->memberRepository->countNotConfiguredByDocumentId($documentId);

		while ($remaining > 0)
		{
			$fillResult = (new FillFields($document))->launch();
			if (!$fillResult instanceof FillFieldsResult)
			{
				return $fillResult;
			}

			if ($fillResult->completed)
			{
				return $result;
			}

			$left = $this->memberRepository->countNotConfiguredByDocumentId($documentId);
			if ($left >= $remaining)
			{
				return $result->addError(
					new Main\Error("Filling the fields of document `$documentId` made no progress"),
				);
			}

			$remaining = $left;

			if ($this->isPassOutOfTime())
			{
				return $result->setData([self::RESULT_KIT_INCOMPLETE => true]);
			}
		}

		return $result;
	}

	private function checkPosition(): Main\Result
	{
		$result = new Main\Result();
		if ($this->item->id === null || $this->handOut->id === null)
		{
			return $result->addError(new Main\Error('Hand-out position is not saved'));
		}

		if ($this->item->handOutId !== $this->handOut->getId())
		{
			return $result->addError(new Main\Error('Hand-out position belongs to another operation'));
		}

		if ($this->item->status !== HandOutItemStatus::Waiting)
		{
			return $result->addError(new Main\Error('Hand-out position has left the queue already'));
		}

		if ($this->handOut->templateIds === [] && $this->handOut->documentIds === [])
		{
			return $result->addError(new Main\Error('Hand-out operation has no documents'));
		}

		return $result;
	}

	private function skip(FailureReason $reason): Main\Result
	{
		$this->item->status = HandOutItemStatus::Skipped;
		$this->item->failureReason = $reason;

		return $this->handOutRepository->updateItem($this->item);
	}

	private function fail(Main\Result $buildResult): Main\Result
	{
		$this->item->status = HandOutItemStatus::Failed;
		$this->item->failureReason = FailureReason::BuildFailed;
		$this->logger->error('sign hand-out recipient failed: handOutItemId={itemId}, errors={errors}', [
			'itemId' => $this->item->getId(),
			'errors' => $this->joinErrorMessages($buildResult->getErrors()),
		]);
		$this->item->failureDetails = self::BUILD_FAILED_ERROR_CODE;

		return $this->handOutRepository->updateItem($this->item);
	}

	private function isBuildFailure(Main\Result $result): bool
	{
		foreach ($result->getErrors() as $error)
		{
			if (
				$error->getCode() === self::BUILD_FAILED_ERROR_CODE
				|| $error->getCode() === self::UNKNOWN_FIELD_ERROR_CODE
				|| $error->getCode() === Service\HandOut\IssuedFileService::ERROR_CODE_CONTENT_INVALID
				|| $error->getCode() === Service\HandOut\IssuedFileService::ERROR_CODE_ARCHIVE_UNAVAILABLE
				|| $error->getCode() === Service\HandOut\IssuedFileService::ERROR_CODE_ORIGINAL_SNAPSHOT_INVALID
			)
			{
				return true;
			}
		}

		return false;
	}

	private function failureReasonFromDocumentError(string $error): ?FailureReason
	{
		return match ($error)
		{
			FailureReason::IncompleteProfile->value => FailureReason::IncompleteProfile,
			FailureReason::UserInactive->value => FailureReason::UserInactive,
			default => null,
		};
	}

	/**
	 * @param Main\Error[] $errors
	 */
	private function joinErrorMessages(array $errors): string
	{
		return implode('; ', array_map(static fn(Main\Error $error): string => $error->getMessage(), $errors));
	}

	/**
	 * The waiting term of every operation of the queue is counted on a copy that fits into the envelope
	 * of a pass, and nothing on the side of the signing service holds a copy to it. A copy that outlives
	 * the envelope is the first thing to look at when operations start running out of their term (Q-3).
	 */
	private function logSlowBuild(Item\Document $document, Item\Member $member, float $seconds): void
	{
		if ($seconds <= Service\HandOut\HandOutQueueService::COPY_TIME_ENVELOPE_SECONDS)
		{
			return;
		}

		$this->logger->warning(
			'sign hand-out: the build of a copy outlived the envelope of the queue, documentId={documentId},'
			. ' memberId={memberId}, handOutItemId={itemId}, seconds={seconds}, envelope={envelope}',
			[
				'documentId' => $document->id,
				'memberId' => $member->id,
				'itemId' => $this->item->getId(),
				'seconds' => round($seconds, 3),
				'envelope' => Service\HandOut\HandOutQueueService::COPY_TIME_ENVELOPE_SECONDS,
			],
		);
	}

	private function logBuildFailure(Item\Document $document, Item\Member $member, BuildResponse $response): void
	{
		$this->logger->error(
			'sign hand-out build failed: documentId=' . $document->id
			. ', memberId=' . $member->id
			. ', handOutItemId=' . $this->item->id
			. ', errors=' . $this->joinErrorMessages($response->getErrors()),
		);
	}

	/**
	 * The route of the build appears in the signing service before the portal starts asking for it, so an
	 * answer of "no such route" names the deployment order and not a broken pair.
	 */
	private function logRouteMissing(Item\Document $document, Item\Member $member): void
	{
		$this->logger->warning(
			'sign hand-out: the signing service knows no filled file route, documentId={documentId},'
			. ' memberId={memberId}, handOutItemId={itemId}',
			[
				'documentId' => $document->id,
				'memberId' => $member->id,
				'itemId' => $this->item->getId(),
			],
		);
	}
}
