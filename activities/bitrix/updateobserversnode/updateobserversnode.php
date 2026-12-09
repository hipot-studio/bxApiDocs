<?php

declare(strict_types=1);

if (!defined('B_PROLOG_INCLUDED') || B_PROLOG_INCLUDED !== true)
{
	die();
}

use Bitrix\Bizproc\Activity\BaseActivity;
use Bitrix\Bizproc\Activity\PropertiesDialog;
use Bitrix\Bizproc\FieldType;
use Bitrix\Bizproc\Public\Activity\Interface\NodeFailureReporter;
use Bitrix\Bizproc\Public\Activity\Mixins\NodeFailureReporting;
use Bitrix\Bizproc\Public\Command\WorkflowObserver\AddWorkflowObserversCommand;
use Bitrix\Bizproc\Public\Command\WorkflowObserver\DeleteWorkflowObserversCommand;
use Bitrix\Bizproc\Public\Command\WorkflowObserver\SetWorkflowObserversCommand;
use Bitrix\Bizproc\Public\Command\WorkflowObserver\WorkflowObserversResult;
use Bitrix\Main\Error;
use Bitrix\Main\ErrorCollection;
use Bitrix\Main\Localization\Loc;

/**
 * @property-read mixed $Mode
 * @property-read mixed $Users
 */
class CBPUpdateObserversNode extends BaseActivity implements IBPConfigurableActivity, NodeFailureReporter
{
	use NodeFailureReporting;

	public const MODE_ADD = 'add';
	public const MODE_DELETE = 'delete';
	public const MODE_REPLACE = 'replace';

	private const MODES = [self::MODE_ADD, self::MODE_DELETE, self::MODE_REPLACE];

	private const ERROR_UNKNOWN_MODE = 'BPUON_UNKNOWN_MODE';
	private const ERROR_EMPTY_REPLACE = 'BPUON_EMPTY_REPLACE';

	public function __construct($name)
	{
		parent::__construct($name);
		$this->arProperties = [
			'Title' => '',
			'Mode' => self::MODE_ADD,
			'Users' => null,
		];
	}

	protected static function getFileName(): string
	{
		return __FILE__;
	}

	public static function getPropertiesMap(array $documentType, array $context = []): array
	{
		return [
			'Mode' => [
				'Name' => Loc::getMessage('BPUON_FIELD_MODE') ?? '',
				'FieldName' => 'mode',
				'Type' => FieldType::SELECT,
				'Options' => [
					self::MODE_ADD => Loc::getMessage('BPUON_MODE_ADD') ?? '',
					self::MODE_DELETE => Loc::getMessage('BPUON_MODE_DELETE') ?? '',
					self::MODE_REPLACE => Loc::getMessage('BPUON_MODE_REPLACE') ?? '',
				],
				'Required' => true,
				'Default' => self::MODE_ADD,
				'AllowSelection' => false,
			],
			'Users' => [
				'Name' => Loc::getMessage('BPUON_FIELD_USERS') ?? '',
				'FieldName' => 'users',
				'Type' => FieldType::USER,
				'Multiple' => true,
				'Required' => true,
			],
		];
	}

	public static function getPropertiesDialogMap(?PropertiesDialog $dialog = null): array
	{
		return static::getPropertiesMap($dialog?->getDocumentType() ?? []);
	}

	/**
	 * The base form always offers a value of the process; a property that disallows selection gets a plain control.
	 */
	protected static function renderBizprocProperty(PropertiesDialog $dialog, array $field): string
	{
		$controlHtml = $dialog->renderFieldControl(
			$field,
			$dialog->getCurrentValue($field),
			CBPHelper::getBool($field['AllowSelection'] ?? true),
			FieldType::RENDER_MODE_DESIGNER,
		);

		return sprintf(
			'<tr><td align="right" width="40%%">%s:</td><td width="60%%">%s</td></tr>',
			htmlspecialcharsbx($field['Name']),
			$controlHtml,
		);
	}

	public static function validateProperties($testProperties = [], ?CBPWorkflowTemplateUser $user = null)
	{
		$errors = parent::validateProperties($testProperties, $user);

		$mode = $testProperties['Mode'] ?? null;
		if (!CBPHelper::isEmptyValue($mode) && !self::isMode($mode))
		{
			$errors[] = [
				'code' => 'NotInRange',
				'parameter' => 'Mode',
				'message' => Loc::getMessage('BPUON_ERROR_MODE_INVALID') ?? '',
			];
		}

		return $errors;
	}

	/** Only the literal of a mode is one: an expression, a list or another case is not. */
	private static function isMode(mixed $mode): bool
	{
		return is_string($mode) && in_array($mode, self::MODES, true);
	}

	protected function internalExecute(): ErrorCollection
	{
		$errors = new ErrorCollection();

		$mode = $this->Mode;
		if (!self::isMode($mode))
		{
			// A template saved past the validation: nothing is changed by a guess.
			$errors->setError(new Error(Loc::getMessage('BPUON_ERROR_MODE_INVALID') ?? '', self::ERROR_UNKNOWN_MODE));

			return $errors;
		}

		$codes = self::normalizeUsers($this->Users);
		if ($mode === self::MODE_REPLACE && $codes === [])
		{
			// An empty set would remove every observer: that is the job of «Удалить», never of an empty list.
			$errors->setError(new Error(Loc::getMessage('BPUON_ERROR_EMPTY_REPLACE') ?? '', self::ERROR_EMPTY_REPLACE));

			return $errors;
		}

		$result = $this->runObserversCommand($mode, (string)$this->getWorkflowInstanceId(), $codes);
		if ($result->isSuccess())
		{
			$this->log(Loc::getMessage('BPUON_TRACK_DONE', [
				'#ADDED#' => count($result->addedUserIds),
				'#REMOVED#' => count($result->removedUserIds),
			]) ?? '');

			return $errors;
		}

		if ($result->getErrorCollection()->getErrorByCode(WorkflowObserversResult::ERROR_STORAGE_FAILURE))
		{
			$this->log(Loc::getMessage('BPUON_TRACK_STORAGE_FAILURE', [
				'#ADDED#' => self::joinIds($result->addedUserIds),
				'#REMOVED#' => self::joinIds($result->removedUserIds),
				'#UNCERTAIN#' => self::joinIds($result->uncertainUserIds),
			]) ?? '');
		}
		$errors->add($result->getErrors());

		return $errors;
	}

	protected function runObserversCommand(string $mode, string $workflowId, array $codes): WorkflowObserversResult
	{
		$command = match ($mode)
		{
			self::MODE_ADD => new AddWorkflowObserversCommand($workflowId, $codes, 0, true),
			self::MODE_DELETE => new DeleteWorkflowObserversCommand($workflowId, $codes, 0, true),
			self::MODE_REPLACE => new SetWorkflowObserversCommand($workflowId, $codes, 0, true),
		};

		return $command->run();
	}

	/** @param list<int> $userIds */
	private static function joinIds(array $userIds): string
	{
		return $userIds === [] ? '-' : implode(', ', $userIds);
	}

	/**
	 * The codes the API gets: a flat list in the given order, without null and "", an int N as "user_N".
	 * Everything else goes as it is - the API decides what is a code and collapses duplicates.
	 *
	 * @return list<mixed>
	 */
	public static function normalizeUsers(mixed $value): array
	{
		$codes = [];
		foreach (is_array($value) ? $value : [$value] as $item)
		{
			if (is_array($item))
			{
				array_push($codes, ...self::normalizeUsers($item));
			}
			elseif ($item === null || $item === '')
			{
				continue;
			}
			elseif (is_int($item))
			{
				$codes[] = 'user_' . $item;
			}
			else
			{
				$codes[] = $item;
			}
		}

		return $codes;
	}

	protected function getShownFailureCodes(): array
	{
		return [
			WorkflowObserversResult::ERROR_FEATURE_DISABLED,
			WorkflowObserversResult::ERROR_INVALID_CODE,
			WorkflowObserversResult::ERROR_USER_NOT_FOUND,
			WorkflowObserversResult::ERROR_EMPTY_RESOLUTION,
			WorkflowObserversResult::ERROR_LIMIT_EXCEEDED,
			WorkflowObserversResult::ERROR_STORAGE_FAILURE,
			self::ERROR_EMPTY_REPLACE,
		];
	}

	protected function getFailureMessage(): string
	{
		return Loc::getMessage('BPUON_ERROR_FAILED') ?? '';
	}
}
