<?php

if (!defined('B_PROLOG_INCLUDED') || B_PROLOG_INCLUDED !== true)
{
	die();
}

use Bitrix\Bizproc\Integration\HumanResources\Structure\StructureDirectory;
use Bitrix\Bizproc\Internal\Config\FieldsFrameworkFeature;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\Localization\Loc;

/**
 * @property $UserType
 * @property $UserParameter
 * @property $ReserveUserParameter
 * @property $MaxLevel
 * @property $GetUser
 * @property $SkipAbsent
 * @property $SkipAbsentReserve
 * @property $SkipTimeman
 * @property $SkipTimemanReserve
 */
class CBPGetUserActivity extends CBPActivity implements IBPConfigurableActivity
{
	private const USER_TYPE_RANDOM = 'random';
	private const USER_TYPE_BOSS = 'boss';
	private const USER_TYPE_LEAD = 'lead';
	private const USER_TYPE_SEQUENT = 'sequent';
	private const DEFAULT_MAX_LEVEL = 1;
	public function __construct($name)
	{
		parent::__construct($name);
		$this->arProperties = [
			'Title' => '',
			'UserType' => null,
			'UserParameter' => null,
			'ReserveUserParameter' => null,
			'MaxLevel' => null,
			'GetUser' => null,
			'SkipAbsent' => '',
			'SkipAbsentReserve' => 'Y',
			'SkipTimeman' => '',
			'SkipTimemanReserve' => 'N',
		];

		$this->setPropertiesTypes([
			'GetUser' => [
				'Type' => 'user',
				'Multiple' => true,
			],
		]);
	}

	private function GetUsersList($arUsersList, $bSkipAbsent = true, $bSkipTimeman = false)
	{
		$rootActivity = $this->getRootActivity();
		$documentId = $rootActivity->GetDocumentId();

		if ($bSkipAbsent && !CModule::IncludeModule('intranet'))
		{
			$bSkipAbsent = false;
		}
		if ($bSkipTimeman && !CModule::IncludeModule('timeman'))
		{
			$bSkipTimeman = false;
		}

		$arUsers = CBPHelper::extractUsers($arUsersList, $documentId, false);
		if ($bSkipAbsent || $bSkipTimeman)
		{
			$arKeys = array_keys($arUsers);
			foreach ($arKeys as $key)
			{
				if ($bSkipAbsent && CIntranetUtils::IsUserAbsent($arUsers[$key]))
				{
					unset($arUsers[$key]);
					continue;
				}
				if ($bSkipTimeman && !$this->isUserWorking($arUsers[$key]))
				{
					unset($arUsers[$key]);
				}
			}
		}

		return array_values($arUsers);
	}

	protected function getActiveUsers(array $users) : array
	{
		if (empty($users))
		{
			return [];
		}

		$dbUsers = \Bitrix\Main\UserTable::getList([
			'select' => ['ID'],
			'filter' => [
				'=ACTIVE' => 'Y',
				'=ID' => $users,
			],
		]);

		$activeUsers = [];
		while($user = $dbUsers->fetch())
		{
			$activeUsers[] = $user['ID'];
		}

		// unset non-active users, keep the original order
		foreach (array_diff($users, $activeUsers) as $key => $value)
		{
			unset($users[$key]);
		}

		return array_values($users);
	}

	public function execute()
	{
		if (!CModule::IncludeModule('intranet'))
		{
			$this->UserType = self::USER_TYPE_RANDOM;
			$this->SkipAbsent = 'N';
		}
		if (!CModule::IncludeModule('timeman'))
		{
			$this->SkipTimeman = 'N';
		}

		$skipAbsent = ($this->SkipAbsent != 'N');
		$skipTimeman = ($this->SkipTimeman == 'Y');

		$user = false;

		if ($this->UserType === self::USER_TYPE_BOSS)
		{
			$user = $this->getBossUser($skipAbsent, $skipTimeman);
		}
		elseif ($this->UserType === self::USER_TYPE_LEAD)
		{
			$user = $this->getLeadUser($skipAbsent, $skipTimeman);
		}
		elseif ($this->UserType === self::USER_TYPE_RANDOM)
		{
			$user = $this->getRandomUser($skipAbsent, $skipTimeman);
		}
		elseif ($this->UserType === self::USER_TYPE_SEQUENT)
		{
			$user = $this->getNextUser($skipAbsent, $skipTimeman);
		}

		$this->GetUser = null;
		if ($user !== false)
		{
			$this->GetUser = $user;

			return CBPActivityExecutionStatus::Closed;
		}

		//check reserve skipping rule
		if ($this->SkipAbsentReserve === 'N')
		{
			$skipAbsent = false;
		}

		if ($this->SkipTimemanReserve === 'N')
		{
			$skipTimeman = false;
		}

		$user = $this->getReserveUser($skipAbsent, $skipTimeman);
		$this->GetUser = ($user !== false) ? $user : null;

		return CBPActivityExecutionStatus::Closed;
	}

	private function getBossUser(bool $skipAbsent, bool $skipTimeman)
	{
		$arUsers = $this->getActiveUsers(
			$this->GetUsersList($this->UserParameter, false)
		);

		if (count($arUsers) <= 0)
		{
			return null;
		}

		$userId = (int)$arUsers[0];
		$userService = $this->workflow->getRuntime()->getUserService();
		$userDepartments = $userService->getUserDepartmentChains($userId);

		$heads = [];
		foreach ($userDepartments as $arV)
		{
			$maxLevel = $this->MaxLevel;
			foreach ($arV as $level => $deptId)
			{
				if ($maxLevel > 0 && $level + 1 > $maxLevel)
				{
					break;
				}

				$departmentHead = $userService->getDepartmentHead($deptId);

				if (
					!$departmentHead
					|| ($departmentHead === $userId)
					|| ($skipAbsent && CIntranetUtils::IsUserAbsent($departmentHead))
					|| ($skipTimeman && !$this->isUserWorking($departmentHead))
				)
				{
					$maxLevel++;
					continue;
				}
				if (!in_array($departmentHead, $heads, true))
				{
					$heads[] = $departmentHead;
				}
			}
		}

		$ar = [];
		foreach ($heads as $v)
		{
			$ar[] = 'user_' . $v;
		}

		if (count($ar) === 0)
		{
			$ar = null;
		}
		elseif (count($ar) === 1)
		{
			$ar = $ar[0];
		}

		return $ar ?: false;
	}

	/**
	 * @param bool $skipAbsent
	 * @param bool $skipTimeman
	 * @return array|false|null
	 * 		not empty array – positive result
	 * 		null – action not allowed
	 * 		false – an empty result (should apply Reserved users)
	 * @throws \Bitrix\Main\LoaderException
	 */
	private function getLeadUser(bool $skipAbsent, bool $skipTimeman): array | null | false
	{
		/*
		 * not empty array – positive result
		 * null – action not allowed
		 * false – empty result (should apply Reserved users)
		 */
		if (!static::useLeadType())
		{
			return null;
		}

		$users = $this->getActiveUsers($this->getUsersList($this->UserParameter, false));
		if (count($users) <= 0)
		{
			return null;
		}
		$userId = (int)$users[0];
		$result = $this->getUserTeamHeads($userId, $skipAbsent, $skipTimeman);

		if (!$result)
		{
			return false;
		}

		return array_map(static fn($teamHead) => "user_{$teamHead}",  $result);
	}

	/**
	 * Protected rather than private: the AI description publishes the very same choices the dialog offers, and
	 * `lead` is the one that depends on the portal. Asking this method is what keeps the two in step - a schema
	 * with its own copy of the condition would offer a type the dialog hides, or hide one it offers.
	 */
	protected static function useLeadType(): bool
	{
		return static::structureDirectory()->areTeamsAvailable();
	}

	protected static function structureDirectory(): StructureDirectory
	{
		return ServiceLocator::getInstance()->get(StructureDirectory::class);
	}

	private function getUserTeamHeads(int $userId, bool $skipAbsent, bool $skipTimeman): ?array
	{
		$heads = [];

		// a chain ends by itself at the first node without the TeamHead authority, then departments follow
		foreach (static::structureDirectory()->getTeamHeadChains($userId) as $chain)
		{
			foreach ($chain as $allTeamHeads)
			{
				if (in_array($userId, $allTeamHeads, true))
				{
					continue; // user is a team lead, go to the next team
				}

				$teamHeads = [];
				foreach ($allTeamHeads as $headId)
				{
					if (
						($skipAbsent && CIntranetUtils::isUserAbsent($headId))
						|| ($skipTimeman && !$this->isUserWorking($headId))
					)
					{
						continue;
					}
					$teamHeads[] = $headId;
				}

				if ($teamHeads)
				{
					$heads = [...$heads, ...$teamHeads];
					break; // we've found the heads, should stop this chain
				}
			}
		}

		$heads = array_values(array_unique($heads));

		return $heads ?: null;
	}

	private function getRandomUser(bool $skipAbsent, bool $skipTimeman)
	{
		$arUsers = $this->getActiveUsers(
			$this->GetUsersList($this->UserParameter, $skipAbsent, $skipTimeman)
		);

		if (count($arUsers) > 0)
		{
			$rnd = mt_rand(0, count($arUsers) - 1);

			return 'user_' . $arUsers[$rnd];
		}

		return false;
	}

	private function getReserveUser(bool $skipAbsent, bool $skipTimeman)
	{
		$arReserveUsers = $this->getActiveUsers(
			$this->GetUsersList($this->ReserveUserParameter, $skipAbsent, $skipTimeman)
		);

		if (count($arReserveUsers) > 0)
		{
			if ($this->UserType === self::USER_TYPE_RANDOM)
			{
				return 'user_' . $arReserveUsers[0];
			}

			foreach ($arReserveUsers as &$user)
			{
				$user = 'user_' . $user;
			}
			unset($user);

			return $arReserveUsers;
		}

		return false;
	}

	private function getNextUser(bool $skipAbsent, bool $skipTimeman)
	{
		$allSpecifiedUsers = $this->GetUsersList($this->UserParameter, false, false);

		$lastUserId = $this->getStorage()->getValue('lastUserId');
		if ($lastUserId !== null)
		{
			$searchKey = array_search($lastUserId, $allSpecifiedUsers);
			if ($searchKey !== false)
			{
				$allSpecifiedUsers = array_merge(
					array_slice($allSpecifiedUsers, $searchKey + 1),
					array_slice($allSpecifiedUsers, 0, $searchKey + 1),
				);
			}
		}

		$allSpecifiedUsers = array_map(
			static function($userId) {
				return 'user_' . $userId;
			},
			$allSpecifiedUsers
		);

		$availableUsers = $this->getActiveUsers(
			$this->GetUsersList($allSpecifiedUsers, $skipAbsent, $skipTimeman)
		);

		$nextUserId = $availableUsers[0] ?? null;
		if ($nextUserId !== null)
		{
			$this->getStorage()->setValue('lastUserId', $nextUserId);

			return 'user_' . $nextUserId;
		}

		return false;
	}

	private function isUserWorking(int $userId): bool
	{
		$schedule = $this->workflow->getRuntime()->getUserService()->getUserSchedule($userId);
		$status = $schedule->getWorkDayStatus();

		return ($status === 'OPENED' || $status === 'PAUSED');
	}

	public static function GetPropertiesDialog(
		$documentType,
		$activityName,
		$arWorkflowTemplate,
		$arWorkflowParameters,
		$arWorkflowVariables,
		$arCurrentValues = null,
		$formName = ''
	)
	{
		$runtime = CBPRuntime::getRuntime();

		if (!is_array($arWorkflowParameters))
		{
			$arWorkflowParameters = [];
		}
		if (!is_array($arWorkflowVariables))
		{
			$arWorkflowVariables = [];
		}

		if (!is_array($arCurrentValues))
		{
			$arCurrentValues = [
				'user_type' => '',
				'user_type_text' => '',
				'user_parameter' => '',
				'reserve_user_parameter' => '',
				'max_level' => self::DEFAULT_MAX_LEVEL,
				'skip_absent' => 'Y',
				'skip_absent_reserve' => 'Y',
				'skip_timeman' => 'N',
				'skip_timeman_reserve' => 'N',
			];

			$arCurrentActivity = &CBPWorkflowTemplateLoader::FindActivityByName($arWorkflowTemplate, $activityName);
			if (is_array($arCurrentActivity['Properties']))
			{
				$userType = $arCurrentActivity['Properties']['UserType'] ?? null;
				$skipAbsent = ($userType === self::USER_TYPE_BOSS || $userType === self::USER_TYPE_LEAD) ? 'N' : 'Y';

				$arCurrentValues['user_type_text'] = '';
				if (CBPActivity::isExpression($userType))
				{
					$arCurrentValues['user_type_text'] = $userType;
					$arCurrentValues['user_type'] = '';
				}
				else
				{
					$arCurrentValues['user_type'] = $userType;
				}
				$arCurrentValues['max_level'] = $arCurrentActivity['Properties']['MaxLevel'] ?? null;
				$arCurrentValues['user_parameter'] = CBPHelper::usersArrayToString(
					$arCurrentActivity['Properties']['UserParameter'] ?? null,
					$arWorkflowTemplate,
					$documentType
				);
				$arCurrentValues['reserve_user_parameter'] = CBPHelper::usersArrayToString(
					$arCurrentActivity['Properties']['ReserveUserParameter'] ?? null,
					$arWorkflowTemplate,
					$documentType
				);
				$arCurrentValues['skip_absent'] = (
					array_key_exists('SkipAbsent', $arCurrentActivity['Properties'])
						? $arCurrentActivity['Properties']['SkipAbsent']
						: $skipAbsent
				);
				$arCurrentValues['skip_absent_reserve'] = (
					array_key_exists('SkipAbsentReserve', $arCurrentActivity['Properties'])
						? $arCurrentActivity['Properties']['SkipAbsentReserve']
						: $arCurrentValues['skip_absent']
				);
				$arCurrentValues['skip_timeman'] =
					(array_key_exists('SkipTimeman', $arCurrentActivity['Properties']))
					? $arCurrentActivity['Properties']['SkipTimeman']
					: 'N'
				;
				$arCurrentValues['skip_timeman_reserve'] =
					(array_key_exists('SkipTimemanReserve', $arCurrentActivity['Properties']))
						? $arCurrentActivity['Properties']['SkipTimemanReserve']
						: $arCurrentValues['skip_timeman']
				;
			}
		}

		return $runtime->ExecuteResourceFile(
			__FILE__,
			'properties_dialog.php',
			[
				'arCurrentValues' => $arCurrentValues,
				'showLeadType' => static::useLeadType(),
				'formName' => $formName,
			]
		);
	}

	public static function GetPropertiesDialogValues(
		$documentType,
		$activityName,
		&$arWorkflowTemplate,
		&$arWorkflowParameters,
		&$arWorkflowVariables,
		$arCurrentValues,
		&$arErrors
	)
	{
		$arErrors = [];
		$arProperties = [];
		$dependentSettingsErrors = [];
		if (is_array($arCurrentValues) && FieldsFrameworkFeature::isEnabled())
		{
			$arCurrentValues = static::applyDependentSettings(
				static::getPropertiesMap($documentType),
				$arCurrentValues,
				$dependentSettingsErrors,
			);
		}

		$userTypeExpression = isset($arCurrentValues['user_type_text'])
			? trim((string)$arCurrentValues['user_type_text'])
			: '';
		if ($userTypeExpression !== '' && CBPActivity::isExpression($userTypeExpression))
		{
			$arProperties['UserType'] = $userTypeExpression;
		}
		else
		{
			if (
				!isset($arCurrentValues['user_type'])
				|| !in_array(
					$arCurrentValues['user_type'],
					[self::USER_TYPE_BOSS, self::USER_TYPE_RANDOM, self::USER_TYPE_SEQUENT, self::USER_TYPE_LEAD],
					true
				)
			)
			{
				$arCurrentValues['user_type'] = self::USER_TYPE_RANDOM;
			}
			$arProperties['UserType'] = $arCurrentValues['user_type'];
		}

		if (
			!isset($arCurrentValues['max_level'])
			|| $arCurrentValues['max_level'] < 1
			|| $arCurrentValues['max_level'] > 10
		)
		{
			$arCurrentValues['max_level'] = 1;
		}
		$arProperties['MaxLevel'] = $arCurrentValues['max_level'];

		$arProperties['UserParameter'] = CBPHelper::usersStringToArray(
			$arCurrentValues['user_parameter'],
			$documentType,
			$arErrors
		);
		if (count($arErrors) > 0)
		{
			return false;
		}

		$arProperties['ReserveUserParameter'] = CBPHelper::usersStringToArray(
			$arCurrentValues['reserve_user_parameter'],
			$documentType,
			$arErrors
		);
		if (count($arErrors) > 0)
		{
			return false;
		}

		if (!isset($arCurrentValues['skip_absent']) || !in_array($arCurrentValues['skip_absent'], ['Y', 'N']))
		{
			$arCurrentValues['skip_absent'] = 'Y';
		}
		$arProperties['SkipAbsent'] = $arCurrentValues['skip_absent'];
		$arProperties['SkipAbsentReserve'] = (($arCurrentValues['skip_absent_reserve'] ?? 'N') !== 'N') ? 'Y' : 'N';

		if (!isset($arCurrentValues['skip_timeman']) || !in_array($arCurrentValues['skip_timeman'], ['Y', 'N']))
		{
			$arCurrentValues['skip_timeman'] = 'N';
		}
		$arProperties['SkipTimeman'] = $arCurrentValues['skip_timeman'];
		$arProperties['SkipTimemanReserve'] = (($arCurrentValues['skip_timeman_reserve'] ?? 'N') !== 'N') ? 'Y' : 'N';

		$arErrors = self::validateProperties(
			$arProperties,
			new CBPWorkflowTemplateUser(CBPWorkflowTemplateUser::CurrentUser)
		);
		array_push($arErrors, ...$dependentSettingsErrors);
		if (count($arErrors) > 0)
		{
			return false;
		}

		$arCurrentActivity = &CBPWorkflowTemplateLoader::FindActivityByName($arWorkflowTemplate, $activityName);
		$arCurrentActivity['Properties'] = $arProperties;

		return true;
	}

	public static function validateProperties($arTestProperties = [], CBPWorkflowTemplateUser $user = null)
	{
		$arErrors = [];

		if (!array_key_exists('UserParameter', $arTestProperties))
		{
			$bUsersFieldEmpty = true;
		}
		else
		{
			if (!is_array($arTestProperties['UserParameter']))
			{
				$arTestProperties['UserParameter'] = [$arTestProperties['UserParameter']];
			}

			$bUsersFieldEmpty = true;
			foreach ($arTestProperties['UserParameter'] as $userId)
			{
				if ((!is_array($userId) && (trim($userId) !== '')) || (is_array($userId) && (count($userId) > 0)))
				{
					$bUsersFieldEmpty = false;
					break;
				}
			}
		}

		if ($bUsersFieldEmpty)
		{
			$arErrors[] = [
				'code' => 'NotExist',
				'parameter' => 'UserParameter',
				'message' => Bitrix\Main\Localization\Loc::getMessage('BPARGUA_ACT_PROP_EMPTY1'),
			];
		}

		return array_merge($arErrors, parent::validateProperties($arTestProperties, $user));
	}

	/**
	 * The fields of the old dialog in its order. The input is parsed by GetPropertiesDialogValues(), and
	 * every value is answered the way the old dialog reads it from the node, so a resave through either form
	 * writes the same properties.
	 */
	public static function getPropertiesMap(array $documentType, array $context = []): array
	{
		$userTypes = [
			self::USER_TYPE_RANDOM => Loc::getMessage('BPARGUA_ACTIVITY_MAP_USER_TYPE_RANDOM'),
			self::USER_TYPE_SEQUENT => Loc::getMessage('BPARGUA_ACTIVITY_MAP_USER_TYPE_SEQUENT'),
			self::USER_TYPE_BOSS => Loc::getMessage('BPARGUA_ACTIVITY_MAP_USER_TYPE_BOSS'),
		];
		if (static::useLeadType())
		{
			$userTypes[self::USER_TYPE_LEAD] = Loc::getMessage('BPARGUA_ACTIVITY_MAP_USER_TYPE_LEAD');
		}

		$levels = [1 => Loc::getMessage('BPARGUA_ACTIVITY_MAP_MAX_LEVEL_1')];
		for ($level = 2; $level <= 10; $level++)
		{
			$levels[$level] = (string)$level;
		}

		$yes = Loc::getMessage('BPARGUA_ACTIVITY_MAP_YES');
		$no = Loc::getMessage('BPARGUA_ACTIVITY_MAP_NO');
		$template = $context['Template'] ?? [];
		$withoutEmptyValue = ['ShowEmptyValue' => false];
		$nameForBoss = Loc::getMessage('BPARGUA_ACTIVITY_MAP_USERS_FOR_BOSS');
		// A type left without a value - an expression cleared or never typed - is saved as random,
		// see GetPropertiesDialogValues().
		$userTypeInput = [
			'UserType' => [
				'Kind' => 'enum',
				'FieldName' => 'user_type',
				'Default' => self::USER_TYPE_RANDOM,
				'Allowed' => array_keys($userTypes),
			],
		];
		$forBoss = ['Property' => 'UserType', 'Op' => 'eq', 'Value' => self::USER_TYPE_BOSS];

		$map = [
			'UserType' => [
				'Name' => Loc::getMessage('BPARGUA_ACTIVITY_MAP_USER_TYPE'),
				'FieldName' => 'user_type',
				'Type' => 'select',
				'Options' => $userTypes,
				'AllowSelection' => true,
				'Settings' => $withoutEmptyValue,
				'Getter' => self::userTypeGetter(array_keys($userTypes)),
			],
			'UserParameter' => [
				'Name' => Loc::getMessage('BPARGUA_ACTIVITY_MAP_USERS'),
				'FieldName' => 'user_parameter',
				'Type' => 'user',
				'Multiple' => true,
				'Required' => true,
				'AllowSelection' => true,
				'Settings' => ['NameForBoss' => $nameForBoss],
				'Depends' => [
					'Inputs' => $userTypeInput,
					'When' => $forBoss,
					'Name' => $nameForBoss,
				],
				'Getter' => self::usersGetter('UserParameter', $template, $documentType),
			],
			'MaxLevel' => [
				'Name' => Loc::getMessage('BPARGUA_ACTIVITY_MAP_MAX_LEVEL'),
				'FieldName' => 'max_level',
				'Type' => 'select',
				'Options' => $levels,
				'AllowSelection' => false,
				'Settings' => $withoutEmptyValue,
				'Visibility' => [
					'Inputs' => $userTypeInput,
					'When' => $forBoss,
					'History' => false,
				],
				'ClearedValue' => self::DEFAULT_MAX_LEVEL,
				'Getter' => self::levelGetter(),
			],
			'ReserveUserParameter' => [
				'Name' => Loc::getMessage('BPARGUA_ACTIVITY_MAP_RESERVE_USERS'),
				'FieldName' => 'reserve_user_parameter',
				'Type' => 'user',
				'Multiple' => true,
				'AllowSelection' => true,
				'Getter' => self::usersGetter('ReserveUserParameter', $template, $documentType),
			],
			'SkipAbsent' => [
				'Name' => Loc::getMessage('BPARGUA_ACTIVITY_MAP_SKIP_ABSENT'),
				'FieldName' => 'skip_absent',
				'Type' => 'select',
				'Options' => ['Y' => $yes, 'N' => $no],
				'AllowSelection' => false,
				'Settings' => $withoutEmptyValue,
				'Getter' => self::flagGetter('SkipAbsent'),
			],
			'SkipAbsentReserve' => [
				'Name' => Loc::getMessage('BPARGUA_ACTIVITY_MAP_APPLY_TO_RESERVE'),
				'FieldName' => 'skip_absent_reserve',
				'Type' => 'select',
				'Options' => ['Y' => $yes, 'N' => $no],
				'AllowSelection' => false,
				'Settings' => $withoutEmptyValue,
				'Getter' => self::flagGetter('SkipAbsentReserve'),
			],
			'SkipTimeman' => [
				'Name' => Loc::getMessage('BPARGUA_ACTIVITY_MAP_SKIP_TIMEMAN'),
				'FieldName' => 'skip_timeman',
				'Type' => 'select',
				'Options' => ['N' => $no, 'Y' => $yes],
				'AllowSelection' => false,
				'Settings' => $withoutEmptyValue,
				'Getter' => self::flagGetter('SkipTimeman'),
			],
			'SkipTimemanReserve' => [
				'Name' => Loc::getMessage('BPARGUA_ACTIVITY_MAP_APPLY_TO_RESERVE'),
				'FieldName' => 'skip_timeman_reserve',
				'Type' => 'select',
				'Options' => ['Y' => $yes, 'N' => $no],
				'AllowSelection' => false,
				'Settings' => $withoutEmptyValue,
				'Getter' => self::flagGetter('SkipTimemanReserve'),
			],
		];
		foreach (array_keys($map) as $name)
		{
			$map[$name]['Setter'] = static fn($value): array => [$name => $value];
		}

		return $map;
	}

	/** A type outside the offered list is answered as the first option, the one the old dialog shows for it. */
	private static function userTypeGetter(array $offeredTypes): Closure
	{
		return static function ($dialog, $property, $activity) use ($offeredTypes) {
			$userType = self::savedProperties($activity)['UserType'] ?? null;

			return (CBPActivity::isExpression($userType) || in_array($userType, $offeredTypes, true))
				? $userType
				: self::USER_TYPE_RANDOM
			;
		};
	}

	private static function usersGetter(string $propertyName, array $template, array $documentType): Closure
	{
		return static fn($dialog, $property, $activity) => CBPHelper::usersArrayToString(
			self::savedProperties($activity)[$propertyName] ?? null,
			$template,
			$documentType,
		);
	}

	/** The old dialog selects the option loosely equal to the saved level, and the first one when none is. */
	private static function levelGetter(): Closure
	{
		return static function ($dialog, $property, $activity) {
			$savedLevel = self::savedProperties($activity)['MaxLevel'] ?? null;
			$level = '1';
			for ($option = 1; $option <= 10; $option++)
			{
				if ($savedLevel == $option)
				{
					$level = (string)$option;
				}
			}

			return $level;
		};
	}

	private static function flagGetter(string $propertyName): Closure
	{
		return static fn($dialog, $property, $activity) => self::readFlags(
			self::savedProperties($activity),
		)[$propertyName];
	}

	/**
	 * A flag without its key takes the default of the old dialog, which depends on the type, and a reserve mark
	 * without its key takes the raw main flag. The work day flag is set only by `Y`, the others are cleared only
	 * by `N`.
	 */
	private static function readFlags(array $properties): array
	{
		$userType = $properties['UserType'] ?? null;
		$defaultSkipAbsent = ($userType === self::USER_TYPE_BOSS || $userType === self::USER_TYPE_LEAD) ? 'N' : 'Y';

		$skipAbsent = array_key_exists('SkipAbsent', $properties) ? $properties['SkipAbsent'] : $defaultSkipAbsent;
		$skipAbsentReserve = array_key_exists('SkipAbsentReserve', $properties)
			? $properties['SkipAbsentReserve']
			: $skipAbsent
		;
		$skipTimeman = array_key_exists('SkipTimeman', $properties) ? $properties['SkipTimeman'] : 'N';
		$skipTimemanReserve = array_key_exists('SkipTimemanReserve', $properties)
			? $properties['SkipTimemanReserve']
			: $skipTimeman
		;

		return [
			'SkipAbsent' => $skipAbsent === 'N' ? 'N' : 'Y',
			'SkipAbsentReserve' => $skipAbsentReserve === 'N' ? 'N' : 'Y',
			'SkipTimeman' => $skipTimeman === 'Y' ? 'Y' : 'N',
			'SkipTimemanReserve' => $skipTimemanReserve === 'N' ? 'N' : 'Y',
		];
	}

	private static function savedProperties($activity): array
	{
		$properties = $activity['Properties'] ?? null;

		return is_array($properties) ? $properties : [];
	}

	public static function getAiPassthroughSettingNames(array $documentType): array
	{
		// The schema of every setting is written by hand in .ai.php: the passthrough keeps it whole, since the
		// described path drops the names listed here from the fields of getPropertiesMap().
		return [
			'UserType',
			'MaxLevel',
			'UserParameter',
			'ReserveUserParameter',
			'SkipAbsent',
			'SkipAbsentReserve',
			'SkipTimeman',
			'SkipTimemanReserve',
		];
	}
}
