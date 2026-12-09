<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\Approval\Ai;

use Bitrix\AI\Context as AiContext;
use Bitrix\AI\Engine;
use Bitrix\AI\Engine\ResponseFormat;
use Bitrix\AI\Payload\Text;
use Bitrix\AI\Result as AiResult;
use Bitrix\Bizproc\Internal\Service\Approval\AvailabilityService;
use Bitrix\Main\Error;
use Bitrix\Main\Loader;

/**
 * One question of a rule and what came of it: the question was accepted by the queue of the module ai,
 * the answer is already in hand, or there is no verdict and never will be ({@see AskResult}).
 *
 * The answer is not waited for. A portal engine answers elsewhere - by a callback of the queue of the
 * module ai - so the question is sent into that queue and the run stops on it, carrying the hash the
 * answer will come back with. The cache of the engine and an engine that does not go through the queue
 * at all answer within the same stage, and then the run reads the answer on the spot.
 *
 * "No verdict" is not "no". A model that answered `unknown`, an answer that cannot be read, a refusal,
 * a portal without the ai module, an engine the portal does not give out, an agreement the employee has
 * not accepted and the AI flag being off all mean the same thing here, and the rule that asked gives no
 * outcome at all (ADR, "ИИ-условие"). A decision on behalf of the employee is never made on a guess.
 *
 * The feature keeps no channel to the model of its own: the engine is the one the portal hands out for
 * text, and the agreement is the one the engine carries.
 */
class VerdictService
{
	public const MODULE_ID = 'bizproc';
	public const CONTEXT_ID = 'approval_rule';

	private const VERDICT_FIELD = 'verdict';
	private const VERDICT_YES = 'yes';
	private const VERDICT_NO = 'no';

	public function __construct(
		private readonly AvailabilityService $availability = new AvailabilityService(),
		private readonly PromptBuilder $prompts = new PromptBuilder(),
	)
	{
	}

	/**
	 * @param array<int, array{id: string, name: string, value: string}> $documentSlice fields of the
	 *        document the condition sends, as {@see PromptBuilder::buildSlice()} gives them
	 */
	public function ask(string $question, array $documentSlice, int $userId): AskResult
	{
		if (trim($question) === '' || !$this->availability->isAiEnabled() || !$this->isAiModuleAvailable())
		{
			return AskResult::none();
		}

		$queueHash = null;
		$answer = $this->completion($this->prompts->buildPrompt($question, $documentSlice), $userId, $queueHash);

		if (is_string($queueHash) && $queueHash !== '')
		{
			return AskResult::queued($queueHash);
		}

		return $answer === null ? AskResult::none() : AskResult::verdict($this->readAnswer($answer));
	}

	/**
	 * Whether a verdict may be used on behalf of this employee at all, asked without a call to the model.
	 *
	 * A verdict found in the state of the task is shared by every performer of it who asked the same
	 * question about the same document, and only the one who asked went through {@see self::ask()}. The
	 * checks of the asking are therefore made again for each of the others: an employee who has not
	 * accepted the agreement of the engine gets no verdict, whoever received it.
	 */
	public function canAnswerFor(int $userId): bool
	{
		if (!$this->availability->isAiEnabled() || !$this->isAiModuleAvailable())
		{
			return false;
		}

		return $this->engineFor($userId) !== null;
	}

	/**
	 * The contract is a single field: `{"verdict": "yes"|"no"|"unknown"}`. An engine that answered in
	 * plain text instead of json is read the same way, and anything that is not one of the two
	 * affirmative words leaves the condition without a verdict.
	 *
	 * The answer of the queue is read here too, whatever shape the event of the module ai carried it in:
	 * two readings of one contract would drift apart, and the handler of the callback owns the hash and
	 * not the words of the model.
	 *
	 * @return bool|null null when the answer carries no verdict
	 */
	public function readAnswer(AiResult|array|string $answer): ?bool
	{
		$data = $answer;

		if ($data instanceof AiResult)
		{
			$json = $data->getJsonData();
			$data = (is_array($json) && $json) ? $json : (string)$data->getPrettifiedData();
		}

		if (is_string($data))
		{
			$data = json_decode($data, true);
		}

		if (!is_array($data) || !is_scalar($data[self::VERDICT_FIELD] ?? null))
		{
			return null;
		}

		return match (mb_strtolower(trim((string)$data[self::VERDICT_FIELD])))
		{
			self::VERDICT_YES => true,
			self::VERDICT_NO => false,
			default => null,
		};
	}

	protected function isAiModuleAvailable(): bool
	{
		return Loader::includeModule('ai');
	}

	/**
	 * The one place the feature talks to the model, and the seam every test of the verdict substitutes:
	 * an engine belongs to a portal that hands one out and cannot be built beside it.
	 *
	 * A queued question has no answer to bring back: the engine passes the hash of the job its answer
	 * will arrive with as the second argument of the success callback, and that is what `$queueHash`
	 * carries. An answer the engine already had calls the same callback without it.
	 *
	 * @param string|null $queueHash out: hash of the queue job the answer will arrive with
	 */
	protected function completion(string $prompt, int $userId, ?string &$queueHash = null): ?AiResult
	{
		$queueHash = null;

		$engine = $this->engineFor($userId);
		if ($engine === null)
		{
			return null;
		}

		$completion = null;
		$hash = null;
		$failed = false;

		$engine
			->setPayload(new Text($prompt))
			->setResponseJsonMode(true)
			->setHistoryState(false)
			->onSuccess(static function (AiResult $result, ?string $jobHash = null) use (&$completion, &$hash): void {
				$completion = $result;
				$hash = $jobHash;
			})
			->onError(static function (Error $error) use (&$failed): void {
				$failed = true;
			})
		;

		try
		{
			$engine->completionsInQueue();
		}
		catch (\Throwable)
		{
			return null;
		}

		if ($failed)
		{
			return null;
		}

		$queueHash = $hash;

		return $completion;
	}

	/**
	 * The engine the portal hands out for text in the context of this employee, and only while its
	 * agreement is accepted for them.
	 */
	protected function engineFor(int $userId): ?Engine
	{
		$engine = Engine::getByCategory(
			Engine::CATEGORIES['text'],
			new AiContext(self::MODULE_ID, self::CONTEXT_ID, $userId, ResponseFormat::JSON),
		);

		return ($engine !== null && $engine->isAvailableByAgreement()) ? $engine : null;
	}
}
