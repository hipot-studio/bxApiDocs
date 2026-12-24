<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\Rest;

use Bitrix\Rest\Engine\ScopeManager;
use CRestUtil;

final class SignedUserRestAccessPolicy
{
	private const BATCH_METHOD = 'batch';
	private const BATCH_DENY_REASON = 'Batch contains a method that is not available for signed-user proxy';
	private const USERFIELDCONFIG_LIST_METHOD = 'userfieldconfig.list';

	/** Scopes fully available to the signed-user proxy. */
	private const ALLOWED_SCOPES = [
		'crm',
		'tasks',
		'task', // legacy tasks scope: comments and elapsed time
		'disk',
		'im',
		'calendar',
		'lists',
		'mail',
		'socialnetwork',
		'sonet_group',
		'note',
		'sale',
		'catalog',
		'bizproc',
		'documentgenerator',
		'landing',
		'log',
		'timeman',
		'telephony',
		'department',
	];

	/** Allowed methods from scopes we do not open in full. */
	private const ALLOWED_GLOBAL_METHODS = [
		'user.get',
		'user.current',
		'user.search',
		'user.fields',
		'user.add',
		'user.update',
		'profile',
		'call.followup.get',
		'call.followup.list',
		'call.taskai.restart',
		'voximplant.line.get',
		'voximplant.statistic.get',
		'voximplant.tts.voices.get',
		'voximplant.infocall.startwithtext',
		'voximplant.infocall.startwithsound',
		'voximplant.callback.start',
		'vote.integration.im.send',
		'vote.attachedvote.get',
		'vote.attachedvote.getmany',
		'vote.attachedvote.getwithvoted',
		'aiassistant.scheduledtask.list',
		'aiassistant.scheduledtask.get',
		'aiassistant.scheduledtask.add',
		'aiassistant.scheduledtask.update',
		'aiassistant.scheduledtask.pause',
		'aiassistant.scheduledtask.resume',
		'aiassistant.scheduledtask.delete',
		// The only way to read a smart process's custom columns: its fields have no per-entity
		// userfield method the way crm.<entity>.userfield.list serves the stock ones. The
		// add/update/delete of the same scope rewrite a column every record of that module carries,
		// so they stay closed — the same split as user.userfield.*.
		'userfieldconfig.list',
	];

	/** Rights-granting methods denied even when their scope is open. */
	private const DENIED_METHODS = [
		'landing.site.setrights',
		'landing.role.setrights',
		'landing.role.setaccesscodes',
		'landing.role.enable',
		'im.v2.chat.setowner',
		'im.v2.chat.setmanagers',
		'im.v2.chat.addmanagers',
		'im.v2.chat.deletemanagers',
		'sonet_group.setowner',
		'sonet_group.feature.access',
	];

	private const CONTINUATION_METHODS = [
		'upload',
		'download',
	];

	public static function decide(string $method, array $query): SignedUserRestPolicyDecision
	{
		$method = self::normalizeMethod($method);
		if ($method === '')
		{
			return SignedUserRestPolicyDecision::deny('Could not resolve REST method for policy check');
		}

		if ($method === self::BATCH_METHOD)
		{
			return self::decideBatch($query['cmd'] ?? null);
		}

		if (self::isTokenCheckContinuation($method, $query))
		{
			// Continuations reuse the token-derived server scope from the second hop
			return SignedUserRestPolicyDecision::allow(scope: null);
		}

		if ($method === self::USERFIELDCONFIG_LIST_METHOD)
		{
			return self::decideUserFieldConfigList($query);
		}

		if (self::isAllowed($method))
		{
			return SignedUserRestPolicyDecision::allow(scope: self::resolveMethodScope($method));
		}

		return SignedUserRestPolicyDecision::deny("Method '{$method}' is not available for signed-user proxy");
	}

	/**
	 * Default-deny. Input is trimmed and lower-cased before matching.
	 */
	public static function isAllowed(string $method): bool
	{
		$method = self::normalizeMethod($method);
		if ($method === '')
		{
			return false;
		}

		// Rights-granting methods stay closed even when their scope is open.
		if (in_array($method, self::DENIED_METHODS, true))
		{
			return false;
		}

		if (in_array($method, self::ALLOWED_GLOBAL_METHODS, true))
		{
			return true;
		}

		$info = ScopeManager::getInstance()->getMethodInfo($method);
		$scope = (string)($info['scope'] ?? '');
		if ($scope === '')
		{
			return false;
		}

		return in_array($scope, self::ALLOWED_SCOPES, true);
	}

	/**
	 * Continuation tokens (`?token=...`) for `upload`/`download` are
	 * self-authenticating: their HMAC is verified independently and does not
	 * bind X-Signed-User-Id, so the second hop stays valid after the header
	 * is consumed.
	 */
	private static function isTokenCheckContinuation(string $method, array $query): bool
	{
		$token = $query['token'] ?? null;

		return
			in_array($method, self::CONTINUATION_METHODS, true)
			&& is_string($token)
			&& trim($token) !== '';
	}

	/**
	 * @param mixed $cmd raw batch commands as in $query['cmd']
	 */
	private static function decideBatch(mixed $cmd): SignedUserRestPolicyDecision
	{
		if (!is_array($cmd) || $cmd === [])
		{
			return SignedUserRestPolicyDecision::deny(self::BATCH_DENY_REASON);
		}

		foreach ($cmd as $command)
		{
			if (!is_string($command) || trim($command) === '')
			{
				return SignedUserRestPolicyDecision::deny(self::BATCH_DENY_REASON);
			}

			$nestedMethod = self::extractBatchMethod($command);

			// Batch is handed the full registered-scope envelope on purpose, so a method whose
			// module travels in a parameter cannot be judged here: the parameter may itself be
			// substituted from an earlier command's result.
			if ($nestedMethod === self::USERFIELDCONFIG_LIST_METHOD)
			{
				return SignedUserRestPolicyDecision::deny(self::BATCH_DENY_REASON);
			}

			// Forbid nested batch — `batch` is allowed at top level only,
			// recursion would let a caller flatten the policy walk.
			if ($nestedMethod === self::BATCH_METHOD)
			{
				return SignedUserRestPolicyDecision::deny(self::BATCH_DENY_REASON);
			}

			if (!self::isAllowed($nestedMethod))
			{
				return SignedUserRestPolicyDecision::deny(self::BATCH_DENY_REASON);
			}
		}

		return SignedUserRestPolicyDecision::allow(true);
	}

	/**
	 * `userfieldconfig.list` is checked against the module it was asked about: the controller
	 * demands that module among the request's own scopes, so the method scope alone answers
	 * nothing. Only a module this channel already opens travels with it.
	 */
	private static function decideUserFieldConfigList(array $query): SignedUserRestPolicyDecision
	{
		$modules = [];
		foreach ($query as $key => $value)
		{
			// The controller resolves its argument off the raw request, so a spelling this policy
			// skipped is a spelling that could still reach it: every one of them is judged.
			if (is_string($key) && mb_strtolower($key) === 'moduleid')
			{
				$modules[] = is_string($value) ? $value : '';
			}
		}

		if ($modules === [])
		{
			return SignedUserRestPolicyDecision::deny(
				"Method 'userfieldconfig.list' needs a moduleId available to signed-user proxy",
			);
		}

		foreach ($modules as $moduleId)
		{
			if (!in_array($moduleId, self::ALLOWED_SCOPES, true))
			{
				return SignedUserRestPolicyDecision::deny(
					"Module '{$moduleId}' is not available for signed-user proxy",
				);
			}
		}

		return SignedUserRestPolicyDecision::allow(
			scope: implode(',', array_unique([self::resolveMethodScope(self::USERFIELDCONFIG_LIST_METHOD), ...$modules])),
		);
	}

	private static function resolveMethodScope(string $method): string
	{
		$info = ScopeManager::getInstance()->getMethodInfo($method);
		$scope = (string)($info['scope'] ?? '');
		if ($scope === CRestUtil::GLOBAL_SCOPE)
		{
			return '';
		}

		return $scope;
	}

	private static function extractBatchMethod(string $command): string
	{
		$questionPos = mb_strpos($command, '?');
		if ($questionPos === false)
		{
			return self::normalizeMethod($command);
		}

		return self::normalizeMethod(mb_substr($command, 0, $questionPos));
	}

	private static function normalizeMethod(string $method): string
	{
		return mb_strtolower(trim($method));
	}
}
