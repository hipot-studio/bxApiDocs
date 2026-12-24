<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\Approval\Suggestion;

use Bitrix\Bizproc\Internal\Entity\Document\DocumentComplexType;
use Bitrix\Bizproc\Internal\Service\Approval\Ai\RuleDraftService;
use Bitrix\Bizproc\Internal\Service\Approval\AvailabilityService;
use Bitrix\Bizproc\Internal\Service\Approval\Suggestion\Dto\Candidate;
use Bitrix\Bizproc\Internal\Service\Approval\Suggestion\Dto\Decision;
use Bitrix\Bizproc\Internal\Service\Approval\Suggestion\Dto\Evidence;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\Type\DateTime;

/**
 * Rules of automatic approval the own manual decisions of an employee suggest for one document type.
 *
 * The decisions are read ({@see DecisionHistoryReader}), the documents they were taken on are read as they are
 * now - only those the employee may read now, so no value of a document closed to him reaches the suggestions
 * or the model - and the statistics turns them into candidates of one condition ({@see CandidateBuilder}).
 * The candidates are what the form is given at once; with the AI on, the model is also asked to group them, and
 * its answer, brought back with the signed package of the candidates, is reduced to them ({@see AiRuleReconciler}).
 *
 * The order of the candidates is the order of their labels for the model: the same list goes into the rules of
 * the answer, the package and the question. Nothing is written.
 */
class SuggestionService
{
	public const STATUS_OK = 'ok';
	public const STATUS_NOT_ENOUGH_HISTORY = 'not_enough_history';

	public const MAX_DOCUMENTS = 200;
	public const DOCUMENT_BUDGET_SECONDS = 10;
	/** the fewest decisions with a readable document the suggestions are made of */
	public const MIN_HISTORY = 10;

	private readonly RuleDraftService $draftService;

	/** @var string[] the fields of the type a candidate may be written on, the only ones a document is read for */
	private array $documentFields = [];

	public function __construct(
		private readonly DecisionHistoryReader $reader = new DecisionHistoryReader(),
		private readonly CandidateBuilder $builder = new CandidateBuilder(),
		private readonly CandidatePackage $package = new CandidatePackage(),
		private readonly AiRuleReconciler $reconciler = new AiRuleReconciler(),
		private readonly AvailabilityService $availability = new AvailabilityService(),
		?RuleDraftService $draftService = null,
	)
	{
		$this->draftService = $draftService ?? self::defaultDraftService();
	}

	/**
	 * @param array $fields the fields of the document type as the editor is given them: id, name, type, multiple
	 * @return array{
	 *     status: string,
	 *     rules: list<array{rule: array, basis: int}>,
	 *     package: string|null,
	 *     hash: string|null,
	 * } the rules in the format of save, each with the number of decisions behind it; the package of the
	 *   candidates for the reconciliation; the hash of the question to the model when it was taken
	 */
	public function suggest(int $userId, DocumentComplexType $type, array $fields): array
	{
		$this->documentFields = $this->builder->fieldIdsOf($fields);
		$evidence = $this->evidenceOf($this->reader->read($userId, $type, new DateTime()), $type, $userId);
		$candidates = count($evidence) < self::MIN_HISTORY ? [] : $this->builder->build($evidence, $fields, $type);

		if (!$candidates)
		{
			return [
				'status' => self::STATUS_NOT_ENOUGH_HISTORY,
				'rules' => [],
				'package' => null,
				'hash' => null,
			];
		}

		$signedType = \CBPDocument::signDocumentType($type->toArray());

		$rules = [];
		foreach ($candidates as $index => $candidate)
		{
			$rules[] = [
				'rule' => $candidate->toRule($signedType, ($index + 1) * 10),
				'basis' => $candidate->basisCount(),
			];
		}

		return [
			'status' => self::STATUS_OK,
			'rules' => $rules,
			'package' => $this->package->sign($candidates, $userId, $type->getKey()),
			'hash' => $this->askModel($candidates, $fields, $userId),
		];
	}

	/**
	 * @param mixed $answer what the pull event of the ai module carried, handed back whole
	 * @return list<array{rule: array, basis: int}>|null the rules of the model reduced to the candidates of the
	 *         package; null when the package is not the one signed for this employee and type
	 */
	public function reconcile(int $userId, DocumentComplexType $type, string $package, mixed $answer): ?array
	{
		$read = $this->package->read($package, $userId, $type->getKey());
		if ($read === null)
		{
			return null;
		}

		$rawRules = $this->draftService->readRawRules($answer);
		if (!$rawRules)
		{
			return [];
		}

		return $this->reconciler->reconcile(
			$rawRules,
			$read['candidates'],
			\CBPDocument::signDocumentType($type->toArray()),
			legacyPackage: $read['version'] < CandidatePackage::VERSION,
		);
	}

	protected function maxDocuments(): int
	{
		return self::MAX_DOCUMENTS;
	}

	/**
	 * Seconds of the clock the budget of reading documents is measured by.
	 */
	protected function now(): float
	{
		return microtime(true);
	}

	/**
	 * Whether the employee may read the document of a decision now, as the module of the document decides it.
	 * May throw: such a decision is left out unread.
	 */
	protected function canReadDocument(int $userId, Decision $decision): bool
	{
		return (bool)\CBPDocument::canUserOperateDocument(
			\CBPCanUserOperateOperation::ReadDocument,
			$userId,
			$decision->documentId,
		);
	}

	/**
	 * The document a decision was taken on, as it reads now. May throw: such a decision is left out.
	 */
	protected function readDocument(Decision $decision, DocumentComplexType $type): array
	{
		return $this->fieldsOf($this->loadDocument($decision, $type, $this->documentFields));
	}

	/**
	 * The document as the document service gives it: a list of fields or an object that reads them.
	 *
	 * @param string[] $select the fields needed of it
	 */
	protected function loadDocument(Decision $decision, DocumentComplexType $type, array $select): mixed
	{
		return \CBPRuntime::getRuntime()
			->getDocumentService()
			->getDocument($decision->documentId, $type->toArray(), $select)
		;
	}

	/**
	 * The fields of a document as a list. A document given as an object (a document of CRM reads each field
	 * on demand) is asked only for the fields a candidate may be written on, the way the conditions of the
	 * automation ask it, so a field it does not carry reads as empty there.
	 *
	 * @param mixed $document what the document service returned
	 * @return array<string, mixed>
	 */
	private function fieldsOf(mixed $document): array
	{
		if (is_array($document))
		{
			return $document;
		}

		if ($document instanceof \ArrayAccess)
		{
			$fields = [];
			foreach ($this->documentFields as $field)
			{
				$fields[$field] = $document[$field] ?? null;
			}

			return $fields;
		}

		if ($document instanceof \Traversable)
		{
			return array_intersect_key(iterator_to_array($document), array_flip($this->documentFields));
		}

		return [];
	}

	/**
	 * The newest decisions next to their documents, within the limit of documents and the budget of time;
	 * a decision whose document the employee may not read is left out unread, one whose document fails to read
	 * or reads empty is left out too, and a spent budget leaves what was read by then.
	 *
	 * @param Decision[] $decisions newest first
	 * @return Evidence[]
	 */
	private function evidenceOf(array $decisions, DocumentComplexType $type, int $userId): array
	{
		$deadline = $this->now() + self::DOCUMENT_BUDGET_SECONDS;

		$evidence = [];
		foreach (array_slice($decisions, 0, $this->maxDocuments()) as $decision)
		{
			if ($this->now() >= $deadline)
			{
				break;
			}

			try
			{
				if (!$this->canReadDocument($userId, $decision))
				{
					continue;
				}

				$document = $this->readDocument($decision, $type);
			}
			catch (\Throwable)
			{
				continue;
			}

			if ($document)
			{
				$evidence[] = new Evidence($decision->taskId, $decision->approve, $document, $decision->decidedAt);
			}
		}

		return $evidence;
	}

	/**
	 * The hash of the question about the candidates, null when the AI is off or the queue did not take it:
	 * without the model the candidates of the statistics are the suggestions all the same.
	 *
	 * @param Candidate[] $candidates in the order of their labels
	 */
	private function askModel(array $candidates, array $fields, int $userId): ?string
	{
		if (!$this->availability->isAiEnabled())
		{
			return null;
		}

		$asked = $this->draftService->draftFromCandidates($candidates, $fields, $userId);
		$hash = $asked->isSuccess() ? (string)($asked->getData()['hash'] ?? '') : '';

		return $hash === '' ? null : $hash;
	}

	/**
	 * The draft service from the locator when something put it there, the seam the tests of the AI substitute
	 * so that no test reaches the model of a portal, and built here otherwise.
	 */
	private static function defaultDraftService(): RuleDraftService
	{
		$locator = ServiceLocator::getInstance();

		return $locator->has(RuleDraftService::class)
			? $locator->get(RuleDraftService::class)
			: new RuleDraftService()
		;
	}
}
