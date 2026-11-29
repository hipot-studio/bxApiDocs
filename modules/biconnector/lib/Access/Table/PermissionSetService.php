<?php

namespace Bitrix\BIConnector\Access\Table;

use Bitrix\BIConnector\Access\AccessController;
use Bitrix\BIConnector\Access\ActionDictionary;
use Bitrix\BIConnector\Access\Rls\RlsAccess;
use Bitrix\BIConnector\Configuration\Feature;
use Bitrix\BIConnector\Integration\Superset\Repository\SupersetUserRepository;
use Bitrix\BIConnector\Superset\Logger\Logger;
use Bitrix\Main\Error;

/**
 * Answers the permission set command of the public BI data endpoint.
 *
 * Owns the shape of the answer and the error codes; the decision about what is allowed belongs to the
 * access subsystem, and this service only asks it. Three consumers in three code bases read this shape,
 * so it is a contract and not an implementation detail.
 */
final class PermissionSetService
{
	public const ERROR_BAD_REQUEST = 'BAD_REQUEST';
	public const ERROR_PERMISSIONS_UNAVAILABLE = 'PERMISSIONS_UNAVAILABLE';
	public const ERROR_BAD_SIGNATURE = 'BAD_SIGNATURE';

	/**
	 * Operation of the answer -> action of the access subsystem.
	 *
	 * The keys are the contract, the values belong to the permission storage, and the correspondence is
	 * written down here on purpose instead of being derived from the dictionary:
	 * derivation breaks silently the first time an operation is added on either side.
	 */
	private const OPERATION_ACTIONS = [
		'view' => ActionDictionary::ACTION_BIC_TABLE_VIEW,
		'edit' => ActionDictionary::ACTION_BIC_TABLE_EDIT,
		'export' => ActionDictionary::ACTION_BIC_TABLE_EXPORT,
	];

	private const LOGIN_PATTERN = '/^[0-9a-f]{16}$/';

	private const LOGIN_LOG_LENGTH = 64;

	private const FAILED_FINGERPRINT = 'failed';

	private SupersetUserRepository $userRepository;

	/** @var \Closure(int): AccessController */
	private \Closure $accessControllerFactory;

	/**
	 * @param SupersetUserRepository|null $userRepository
	 * @param \Closure|null $accessControllerFactory fn(int $userId): AccessController
	 */
	public function __construct(
		?SupersetUserRepository $userRepository = null,
		?\Closure $accessControllerFactory = null,
	)
	{
		$this->userRepository = $userRepository ?? new SupersetUserRepository();
		$this->accessControllerFactory = $accessControllerFactory
			?? static fn(int $userId): AccessController => new AccessController($userId)
		;
	}

	/**
	 * Builds the answer for the permission set command.
	 *
	 * @param string|null $login Superset account login, as it arrives in the request body.
	 * @param string|null $loginSign Signature of the login, see LoginSignature.
	 * @param string $key BI key of the portal the request was let in with.
	 * @param int $rowRulesVersion Row rules capability the consumer declared, 0 when none.
	 * @return array Ready to be encoded as the endpoint answer.
	 */
	public function getResponse(?string $login, ?string $loginSign, string $key, int $rowRulesVersion = 0): array
	{
		try
		{
			// The flag goes before the login: with the axis off the answer does not depend on who asks.
			// A consumer that passes the login another way than this portal reads it must still learn that
			// the axis is off, or it gets BAD_REQUEST and closes the data the axis does not restrict.
			if (!Feature::isTablePermissionsEnabled())
			{
				// No lists at all, not empty ones. "The axis is off" and "nothing is allowed" have to stay
				// different answers: a cached empty set is ambiguous, and a consumer that cannot tell them
				// apart resolves the ambiguity by opening the data.
				return ['axis_enabled' => false];
			}

			if ($login === null || $login === '')
			{
				// Only a broken caller omits the login, so this is an error and not an empty set.
				return ['error' => self::ERROR_BAD_REQUEST];
			}

			if (!LoginSignature::isValid($key, $login, $loginSign))
			{
				// An error and not an empty set: the engine reads any error as "no answer" and closes the data
				// while the axis is on. Neither the login nor the signature reaches the journal - a forged pair
				// is what an attacker sends, and the record has to stay of a bounded and harmless shape.
				Logger::logWarning([new Error('Permission set requested with a missing or invalid login signature')]);

				return ['error' => self::ERROR_BAD_SIGNATURE];
			}

			$userId = $this->resolveUserId($login);
			if ($userId === null)
			{
				// The same answer as "known employee with no rights", on purpose - the consumer has no use
				// for the difference. The journal does: a login that does not resolve is an identity
				// incident, and merged into one record it would look like normal work.
				Logger::logWarning(
					[new Error('Permission set requested for an unknown Superset login')],
					['login' => self::loginForLog($login)],
				);

				return $this->buildSet(self::emptySet(), null, $rowRulesVersion);
			}

			return $this->buildSet($this->resolveSet($userId), $userId, $rowRulesVersion);
		}
		catch (\Throwable $exception)
		{
			// Never a fatal in the middle of the JSON, and never an empty set: the consumer has to tell a
			// failure from "nothing is allowed", or it leaves the data open when the rights are missing.
			Logger::logErrors(
				[new Error('Permission set is unavailable: ' . $exception->getMessage())],
				['login' => self::loginForLog($login)],
			);

			return ['error' => self::ERROR_PERMISSIONS_UNAVAILABLE];
		}
	}

	/**
	 * Resolves the allowed table codes per operation for the employee.
	 *
	 * The access subsystem answers in table codes: the group rights of the roles with the overrides of
	 * single tables laid over them. A code bound to no group is allowed to nobody.
	 *
	 * The rule already answers with every bound table for an administrator and on a portal without the rights
	 * feature, so no separate bypass is needed here.
	 *
	 * @param int $userId
	 * @return array<string, list<string>>
	 * @throws \RuntimeException When an operation of the axis is not served by the access rules.
	 */
	private function resolveSet(int $userId): array
	{
		$controller = ($this->accessControllerFactory)($userId);

		$set = [];
		foreach (self::OPERATION_ACTIONS as $operation => $action)
		{
			$tableCodes = $controller->getAllowedTableValue($action);
			if ($tableCodes === null)
			{
				// Not an absence of rights but an absence of the rule: the action is not served by the
				// table rule at all. An empty list here would be read as "nothing is allowed" and a broken
				// wiring would look like ordinary work for as long as nobody compares it with the matrix.
				throw new \RuntimeException("Action '{$action}' is not served by the table permission rule");
			}

			// Sorted, the answer is a function of what is allowed, and the consumer does not re-cache a set
			// that did not change.
			sort($tableCodes, SORT_STRING);
			$set[$operation] = array_values($tableCodes);
		}

		return $set;
	}

	/**
	 * @param string $login
	 * @return int|null Portal user id, or null when the login is unknown or malformed.
	 */
	private function resolveUserId(string $login): ?int
	{
		if (!preg_match(self::LOGIN_PATTERN, $login))
		{
			// A malformed login is an unknown login, not an error: it names nobody either way, and an error
			// would be read as "the rights did not arrive" and leave the data open.
			return null;
		}

		return $this->userRepository->getUserIdByLogin($login);
	}

	/**
	 * @param array<string, list<string>> $tables
	 * @param int|null $userId Null for an unknown login: it has nothing to view.
	 * @param int $rowRulesVersion
	 * @return array
	 */
	private function buildSet(array $tables, ?int $userId, int $rowRulesVersion): array
	{
		if (!Feature::isRowRulesEnabled())
		{
			return [
				'axis_enabled' => true,
				'tables' => $tables,
				'row_rules_enabled' => false,
			];
		}

		$access = $userId !== null && $tables['view'] !== []
			? ($this->accessControllerFactory)($userId)->getRlsAccess($tables['view'])
			: []
		;

		$rowFingerprint = [];
		foreach ($tables['view'] as $tableCode)
		{
			$item = $access[$tableCode] ?? null;
			// a code the answer has lost is closed like a failure, never opened
			$status = $item?->getStatus() ?? RlsAccess::FAILED;
			if ($status === RlsAccess::RESTRICTED)
			{
				$rowFingerprint[$tableCode] = (string)$item->getRowFingerprint();
			}
			// only the known open statuses go without a fingerprint: anything else is closed like a failure
			elseif ($status !== RlsAccess::UNRESTRICTED && $status !== RlsAccess::NO_ACCESS)
			{
				$rowFingerprint[$tableCode] = self::FAILED_FINGERPRINT;
			}
		}

		if ($rowRulesVersion >= RlsProtocolRequest::VERSION)
		{
			ksort($rowFingerprint, SORT_STRING);

			return [
				'axis_enabled' => true,
				'tables' => $tables,
				'row_rules_enabled' => true,
				// An object even when empty or keyed by digits: an array of such keys is encoded as a JSON list,
				// and the plugin reads a list as a broken set.
				'row_fp' => (object)$rowFingerprint,
			];
		}

		// A plugin that cannot apply a condition must not see the table at all: otherwise it reads every row.
		foreach ($tables as $operation => $tableCodes)
		{
			$tables[$operation] = array_values(array_filter(
				$tableCodes,
				static fn($tableCode): bool => !array_key_exists($tableCode, $rowFingerprint),
			));
		}

		return [
			'axis_enabled' => true,
			'tables' => $tables,
			'row_rules_enabled' => true,
		];
	}

	/**
	 * The login comes from the request body of a branch deliberately left outside the load protection,
	 * so what reaches the journal is bounded here and not at the caller.
	 *
	 * @param string|null $login
	 * @return string
	 */
	private static function loginForLog(?string $login): string
	{
		$login = (string)$login;
		if (mb_strlen($login) <= self::LOGIN_LOG_LENGTH)
		{
			return $login;
		}

		return mb_substr($login, 0, self::LOGIN_LOG_LENGTH) . '...[truncated]';
	}

	/**
	 * @return array<string, list<string>>
	 */
	private static function emptySet(): array
	{
		return array_fill_keys(array_keys(self::OPERATION_ACTIONS), []);
	}
}
