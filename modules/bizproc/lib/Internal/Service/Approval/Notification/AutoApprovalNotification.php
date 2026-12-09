<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\Approval\Notification;

use Bitrix\Bizproc\Internal\Model\Approval\RuleTable;
use Bitrix\Bizproc\Internal\Service\Approval\Dto\Outcome;
use Bitrix\Bizproc\Workflow\Entity\WorkflowStateTable;
use Bitrix\Main\Diag\LoggerFactory;
use Bitrix\Main\Loader;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\Web\Uri;
use Psr\Log\LoggerInterface;

/**
 * Telling the employee what the automation decided for them. The decision of a set of rules is still
 * their decision, so it must not happen silently: an approval cannot be taken back, and an unnoticed one
 * costs more than a message too many (ADR, "Уведомление сотрудника").
 *
 * The message names the process, the decision and the rule that gave it, and leads to the task itself.
 * Rules have no names of their own - the editor of the rules names none either - so a rule is named by
 * its number in the set it belongs to, and the set is named beside it: a rule of a set of the head
 * decides for the employee just as their own does.
 *
 * The decision of the automation has no sender, so the notification is a system one. It is sent after the
 * decision was applied and cannot be taken back, which is why nothing that goes wrong here leaves the
 * sending: a message that did not reach its recipient is worth a line of diagnostics and nothing more.
 *
 * The messenger is an optional module: a portal without it simply has nowhere to put the message.
 */
class AutoApprovalNotification
{
	/**
	 * The type of the notification in the settings of a person ({@see \Bitrix\Bizproc\Integration\NotifySchema}).
	 */
	public const NOTIFY_EVENT = 'auto_approval';

	private const NOTIFY_MODULE = 'bizproc';
	private const TAG_PREFIX = 'BIZPROC|AUTO|';
	private const TASK_PATH = '/company/personal/bizproc/';
	private const LOGGER_ID = 'bizproc.approval_auto';

	/** The phrase of every outcome that is worth a message; "leave this one to me" is not one of them. */
	private const PHRASES = [
		Outcome::APPROVE => 'BIZPROC_APPROVAL_AUTO_NOTIFY_APPROVED',
		Outcome::REJECT => 'BIZPROC_APPROVAL_AUTO_NOTIFY_REJECTED',
	];

	public function send(int $userId, string $workflowId, int $taskId, Outcome $outcome): void
	{
		try
		{
			$this->notify($userId, $workflowId, $taskId, $outcome);
		}
		catch (\Throwable $error)
		{
			$this->getLogger()?->warning(
				'Bizproc: the employee was not told about an automatic approval: {message}',
				[
					'taskId' => $taskId,
					'userId' => $userId,
					'verdict' => $outcome->verdict,
					'message' => $error->getMessage(),
					'errorClass' => get_class($error),
				],
			);
		}
	}

	/** The only member a test replaces: everything above it is the message itself. */
	protected function add(array $fields): void
	{
		\CIMNotify::Add($fields);
	}

	private function notify(int $userId, string $workflowId, int $taskId, Outcome $outcome): void
	{
		$phrase = self::PHRASES[$outcome->verdict] ?? null;

		if ($userId <= 0 || $taskId <= 0 || $phrase === null || !Loader::includeModule('im'))
		{
			return;
		}

		$process = $this->processNameOf($workflowId);
		$rule = $this->ruleOf($outcome);
		$url = $this->taskUrl($taskId, $userId);

		$this->add([
			'TO_USER_ID' => $userId,
			// the messenger reads the sender of every message it is not told to treat as its own, so the
			// decision of the automation states the absence of one instead of leaving the field out
			'FROM_USER_ID' => 0,
			'NOTIFY_TYPE' => IM_NOTIFY_SYSTEM,
			'NOTIFY_MODULE' => self::NOTIFY_MODULE,
			'NOTIFY_EVENT' => self::NOTIFY_EVENT,
			'NOTIFY_TAG' => self::TAG_PREFIX . $taskId,
			// the messenger resolves both closures in the language of the recipient; the text for the
			// channels outside the portal carries no markup, so no BBCode leaks into a letter
			'NOTIFY_MESSAGE' => fn(?string $languageId = null): string => $this->text(
				$phrase,
				$process,
				$rule,
				$languageId,
				$url,
			),
			'NOTIFY_MESSAGE_OUT' => fn(?string $languageId = null): string => $this->text(
				$phrase,
				$process,
				$rule,
				$languageId,
			),
		]);
	}

	/**
	 * @param array{number: int|null, set: string} $rule the rule that decided, as {@see self::ruleOf()}
	 *        reads it
	 * @param string $url the task the message leads to, empty for the text of the channels outside the
	 *        portal
	 */
	private function text(
		string $phrase,
		string $process,
		array $rule,
		?string $languageId,
		string $url = '',
	): string
	{
		$text = (string)Loc::getMessage(
			$phrase,
			[
				'#PROCESS#' => $process === ''
					? (string)Loc::getMessage('BIZPROC_APPROVAL_AUTO_NOTIFY_PROCESS_UNKNOWN', null, $languageId)
					: $process
				,
				'#RULE#' => $rule['number'] === null
					? (string)Loc::getMessage('BIZPROC_APPROVAL_AUTO_NOTIFY_RULE_UNKNOWN', null, $languageId)
					: (string)Loc::getMessage(
						'BIZPROC_APPROVAL_AUTO_NOTIFY_RULE',
						['#NUMBER#' => $rule['number'], '#SET#' => $rule['set']],
						$languageId,
					)
				,
			],
			$languageId,
		);

		if ($url === '')
		{
			return $text;
		}

		$label = (string)Loc::getMessage('BIZPROC_APPROVAL_AUTO_NOTIFY_LINK', null, $languageId);

		return $text . ' [URL=' . $url . ']' . $label . '[/URL]';
	}

	/**
	 * The name of the process as the employee knows it - the name of its template - and the title of the
	 * state it is in for a process whose template is gone.
	 */
	private function processNameOf(string $workflowId): string
	{
		if (trim($workflowId) === '')
		{
			return '';
		}

		$row = WorkflowStateTable::query()
			->setSelect(['STATE_TITLE', 'TEMPLATE_NAME' => 'TEMPLATE.NAME'])
			->where('ID', $workflowId)
			->setLimit(1)
			->fetch()
		;

		$name = trim((string)($row['TEMPLATE_NAME'] ?? ''));

		return $name === '' ? trim((string)($row['STATE_TITLE'] ?? '')) : $name;
	}

	/**
	 * The rule that decided, in the order the employee sees it: its number among the rules of its set and
	 * the name of that set.
	 *
	 * @return array{number: int|null, set: string} number null for a rule the storage no longer has: the
	 *         set could have been rewritten between the decision and this message, and a number counted
	 *         from rules that are gone would name the wrong rule
	 */
	private function ruleOf(Outcome $outcome): array
	{
		$unknown = ['number' => null, 'set' => ''];

		if ($outcome->setId <= 0 || $outcome->ruleId <= 0)
		{
			return $unknown;
		}

		$rows = RuleTable::getList([
			'select' => ['ID', 'SET_NAME' => 'SET.NAME'],
			'filter' => ['=SET_ID' => $outcome->setId],
			'order' => ['SORT' => 'ASC', 'ID' => 'ASC'],
		])->fetchAll();

		foreach ($rows as $position => $row)
		{
			$setName = trim((string)($row['SET_NAME'] ?? ''));

			if ((int)$row['ID'] === $outcome->ruleId && $setName !== '')
			{
				return ['number' => $position + 1, 'set' => $setName];
			}
		}

		return $unknown;
	}

	private function taskUrl(int $taskId, int $userId): string
	{
		$uri = new Uri(self::TASK_PATH . $taskId . '/');
		$uri->addParams(['USER_ID' => $userId]);

		return $uri->getUri();
	}

	/**
	 * Null while the logger is switched off in the registry: there is nothing to write the diagnostics
	 * to, and the sending must not pay for the attempt.
	 */
	private function getLogger(): ?LoggerInterface
	{
		return (new LoggerFactory(alwaysReturnLogger: false))->createById(self::LOGGER_ID);
	}
}
