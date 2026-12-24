<?php

if (!defined("B_PROLOG_INCLUDED") || B_PROLOG_INCLUDED !== true)
{
	die();
}

use Bitrix\Bizproc\Activity\PropertiesDialog;
use Bitrix\Bizproc\FieldType;
use Bitrix\Bizproc\Internal\Entity\Workflow\ExecutionPayload;
use Bitrix\Bizproc\Public\Activity\Structure\FlowListenerTrait;
use Bitrix\Bizproc\Public\Activity\Interface\HistorySettingTitlesProvider;
use Bitrix\Main\Localization\Loc;

/** @property-read array Permission */
/** @property-read int PermissionMode */
/** @property-read int PermissionScope */
class CBPStateNode extends CBPActivity implements
	IBPActivityEventListener,
	HistorySettingTitlesProvider,
	IBPConfigurableActivity
{
	use FlowListenerTrait;

	public const FIELD_PREFIX = 'permission_';

	private const IN_PORT_INIT = 0;
	private const IN_PORT_FIN = 1;
	private const IN_PORT_WAIT = 2;

	private const OUT_PORT_INIT = 0;
	private const OUT_PORT_FIN = 1;
	private const OUT_PORT_WAIT = 2;

	public function __construct($name)
	{
		parent::__construct($name);
		$this->arProperties = [
			"Title" => "",
			"Permission" => [],
			"PermissionMode" => null,
			"PermissionScope" => null,
		];
	}

	public static function getHistorySettingTitles(): array
	{
		Loc::loadMessages(__DIR__ . '/properties_dialog.php');

		return [
			'PermissionMode' => Loc::getMessage('BPSA_PD_PERM_CURRENT_LABEL') ?? '',
			'PermissionScope' => Loc::getMessage('BPSA_PD_PERM_SCOPE_LABEL') ?? '',
		];
	}

	public function executeWithPayload(ExecutionPayload $payload)
	{
		$stateService = $this->workflow->getStateService();
		$stateService->setState(
			$this->getWorkflowInstanceId(),
			[
				"STATE" => $this->getName(),
				"TITLE" => $this->getTitle(),
				"PARAMETERS" => [],
			],
			$this->getPermissions()
		);

		$port = $payload->getInputPort();

		if ($port === self::IN_PORT_INIT)
		{
			$this->outputPortId = self::OUT_PORT_INIT;

			return CBPActivityExecutionStatus::Closed;
		}

		if ($port === self::IN_PORT_FIN)
		{
			$this->outputPortId = self::OUT_PORT_FIN;

			return CBPActivityExecutionStatus::Closed;
		}

		$this->outputPortId = self::OUT_PORT_WAIT;

		return $this->executeState();
	}

	private function getPermissions(): array
	{
		$permissions = $this->Permission;
		$permissionMode = $this->PermissionMode;
		$permissionScope = $this->PermissionScope;

		if (is_array($permissions))
		{
			foreach ($permissions as $k1 => $v1)
			{
				$v2 = [];
				foreach ($v1 as $v3)
				{
					$v2[] = (mb_strpos($v3, "{=") === 0 ? $v3 : "{=user:" . $v3 . "}");
				}
				if (count($v2) > 0)
				{
					$permissionText[] = $k1 . ": " . implode(", ", $v2);
				}
			}
		}

		if (!empty($permissionMode))
		{
			$permissions['__mode'] = $permissionMode;
		}
		if (!empty($permissionScope))
		{
			$permissions['__scope'] = $permissionScope;
		}

		if ($permissionText)
		{
			$this->WriteToTrackingService(
				GetMessage("BPSA_TRACK_1", ['#VAL#' => implode(";", $permissionText)])
			);
		}

		return $permissions;
	}

	private function executeState()
	{
		$this->subscribeOutputFlow(self::OUT_PORT_WAIT);

		return CBPActivityExecutionStatus::Closed;
	}

	public function onEvent(CBPActivity $sender, $arEventParameters = [])
	{
		$this->onFlowEvent($sender, self::OUT_PORT_WAIT);
	}

	/**
	 * The fields of the old dialog under their own names, so the save stays with GetPropertiesDialogValues():
	 * a user field per operation of the document, then the mode and the scope of the rights when the document
	 * supports them. The getters read a node the way the dialog does, the setters write a field into the nested
	 * Permission without wiping the other operations.
	 */
	protected static function getPropertiesMap(array $documentType, array $context = []): array
	{
		if (count($documentType) !== 3 || in_array('', array_map('strval', $documentType), true))
		{
			return [];
		}

		Loc::loadMessages(__DIR__ . '/properties_dialog.php');

		$documentService = CBPRuntime::getRuntime()->getDocumentService();
		$operations = $documentService->getAllowableOperations($documentType);
		$operations = is_array($operations) ? $operations : [];
		$allowableOps = array_map('strval', array_keys($operations));

		$map = [];
		foreach ($operations as $op => $title)
		{
			$op = (string)$op;
			$map[self::FIELD_PREFIX . $op] = [
				'Name' => str_replace('#OP#', (string)$title, (string)Loc::getMessage('BPSA_PD_PERM')),
				'FieldName' => self::FIELD_PREFIX . $op,
				'Type' => FieldType::USER,
				'Multiple' => true,
				'AllowSelection' => true,
				'Getter' => self::getPermissionGetter($documentType, $op),
				'Setter' => self::getPermissionSetter($documentType, $op, $allowableOps),
			];
		}

		if ($documentService->isExtendedPermsSupported($documentType))
		{
			$map['PermissionMode'] = [
				'Name' => Loc::getMessage('BPSA_PD_PERM_CURRENT_LABEL'),
				'FieldName' => 'perm_mode',
				'Type' => FieldType::SELECT,
				'Options' => [
					CBPSetPermissionsMode::Hold => Loc::getMessage('BPSA_PD_PERM_HOLD'),
					CBPSetPermissionsMode::Rewrite => Loc::getMessage('BPSA_PD_PERM_REWRITE'),
					CBPSetPermissionsMode::Clear => Loc::getMessage('BPSA_PD_PERM_CLEAR'),
				],
				'Settings' => ['ShowEmptyValue' => false],
				'AllowSelection' => false,
				'Getter' => self::getEnumGetter('PermissionMode', CBPSetPermissionsMode::Clear),
				'Setter' => self::getEnumSetter('PermissionMode'),
			];
			$map['PermissionScope'] = [
				'Name' => Loc::getMessage('BPSA_PD_PERM_SCOPE_LABEL'),
				'FieldName' => 'perm_scope',
				'Type' => FieldType::SELECT,
				'Options' => [
					CBPSetPermissionsMode::ScopeWorkflow => Loc::getMessage('BPSA_PD_PERM_SCOPE_WORFLOW'),
					CBPSetPermissionsMode::ScopeDocument => Loc::getMessage('BPSA_PD_PERM_SCOPE_DOCUMENT'),
				],
				'Settings' => ['ShowEmptyValue' => false],
				'AllowSelection' => false,
				'Getter' => self::getEnumGetter('PermissionScope', CBPSetPermissionsMode::ScopeWorkflow),
				'Setter' => self::getEnumSetter('PermissionScope'),
			];
		}

		return $map;
	}

	/** The codes of the users of the operation as saved, read through the external operations like the dialog. */
	private static function getPermissionGetter(array $documentType, string $op): Closure
	{
		return static function (
			PropertiesDialog $dialog,
			array $property,
			array $activity,
			bool $compatible = false,
		) use ($documentType, $op): mixed {
			$permission = self::getExternalPermission($documentType, $activity['Properties']['Permission'] ?? null);
			$users = $permission[$op] ?? [];

			return is_array($users) ? array_values($users) : [];
		};
	}

	/**
	 * Writes the operation into the external Permission written so far, narrowed to the operations the document
	 * allows. A string is parsed as the dialog parses it; a value the parsing refuses keeps the previous users of
	 * the operation, as a setter cannot refuse the save.
	 */
	private static function getPermissionSetter(array $documentType, string $op, array $allowableOps): Closure
	{
		return static function (mixed $value, array $properties = []) use ($documentType, $op, $allowableOps): array {
			$saved = self::getExternalPermission($documentType, $properties['Permission'] ?? null);

			$users = self::parseUsers($value, $documentType);
			if ($users === null)
			{
				$users = $saved[$op] ?? null;
			}

			$permission = [];
			foreach ($allowableOps as $allowableOp)
			{
				if ($allowableOp === $op)
				{
					if ($users !== null)
					{
						$permission[$op] = $users;
					}
				}
				elseif (array_key_exists($allowableOp, $saved))
				{
					$permission[$allowableOp] = $saved[$allowableOp];
				}
			}

			return ['Permission' => $permission];
		};
	}

	private static function getEnumGetter(string $property, int $default): Closure
	{
		return static function (
			PropertiesDialog $dialog,
			array $field,
			array $activity,
			bool $compatible = false,
		) use ($property, $default): mixed {
			$value = $activity['Properties'][$property] ?? null;

			return empty($value) ? $default : (int)$value;
		};
	}

	private static function getEnumSetter(string $property): Closure
	{
		return static fn(mixed $value, array $properties = []): array => [$property => $value];
	}

	private static function getExternalPermission(array $documentType, mixed $permission): array
	{
		if (!is_array($permission))
		{
			return [];
		}

		$external = CBPRuntime::getRuntime()->getDocumentService()->toExternalOperations($documentType, $permission);
		if (!is_array($external))
		{
			return [];
		}

		$result = [];
		foreach ($external as $op => $users)
		{
			$result[(string)$op] = $users;
		}

		return $result;
	}

	/** The list of user codes of the value, or null when the parsing refuses it. */
	private static function parseUsers(mixed $value, array $documentType): ?array
	{
		$users = [];
		foreach (CBPHelper::makeArrayFlat(is_array($value) ? $value : [$value]) as $item)
		{
			if ($item === null || !is_scalar($item))
			{
				continue;
			}

			$errors = [];
			$parsed = CBPHelper::usersStringToArray((string)$item, $documentType, $errors);
			if ($errors)
			{
				return null;
			}

			array_push($users, ...$parsed);
		}

		return $users;
	}

	public static function getPropertiesDialog()
	{
		CBPRuntime::getRuntime()->includeActivityFile('StateActivity');

		return CBPStateActivity::getPropertiesDialog(...func_get_args());
	}

	public static function getPropertiesDialogValues(
		$documentType,
		$activityName,
		&$arWorkflowTemplate,
		&$arWorkflowParameters,
		&$arWorkflowVariables,
		$arCurrentValues,
		&$errors
	)
	{
		CBPRuntime::getRuntime()->includeActivityFile('StateActivity');
		$arCurrentValues = self::joinSubmittedPermissions($arCurrentValues);

		return CBPStateActivity::getPropertiesDialogValues(
			$documentType,
			$activityName,
			$arWorkflowTemplate,
			$arWorkflowParameters,
			$arWorkflowVariables,
			$arCurrentValues,
			$errors
		);
	}

	/**
	 * A field of an operation is multiple, so a form may submit it as an array, while the parsing of the dialog
	 * reads the string the old dialog submits. An array is joined into that string; elements that are not user
	 * codes (pairs of a document field, nulls) are dropped, as the setter of the map drops them.
	 */
	private static function joinSubmittedPermissions(mixed $currentValues): mixed
	{
		if (!is_array($currentValues))
		{
			return $currentValues;
		}

		foreach ($currentValues as $key => $value)
		{
			if (!is_array($value) || !str_starts_with((string)$key, self::FIELD_PREFIX))
			{
				continue;
			}

			$codes = array_filter(
				CBPHelper::makeArrayFlat($value),
				static fn(mixed $item): bool => $item !== null && is_scalar($item),
			);
			$currentValues[$key] = implode(', ', array_map('strval', $codes));
		}

		return $currentValues;
	}
}
